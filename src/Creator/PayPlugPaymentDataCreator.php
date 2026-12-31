<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Creator;

use ArrayObject;
use DateInterval;
use DateTime;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat as PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil as PhoneNumberUtil;
use PayPlug\SyliusPayPlugPlugin\Checker\CanSaveCardCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\AmericanExpressGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayload;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Upc\CustomerTitleResolver;
use PayPlug\SyliusPayPlugPlugin\Upc\PhoneRegionResolver;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Model\Shipment;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class PayPlugPaymentDataCreator
{
    private const DELIVERY_TYPE_BILLING = 'BILLING';

    private const DELIVERY_TYPE_NEW = 'NEW';

    private const ONEY_DEFAULT_CHOICE = 'oney_x3_with_fees';

    public function __construct(
        private CanSaveCardCheckerInterface $canSaveCardChecker,
        private SavedCardAccessChecker $savedCardAccessChecker,
        private CheckoutSessionReader $checkoutSession,
        private PayplugFeatureChecker $payplugFeatureChecker,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * The shopper's choices come from $payload when given (payment requests), or else from the
     * checkout session (Twig).
     *
     * @throws InvalidPaymentRequestPayloadException when a choice is missing or cannot be used
     */
    public function create(
        PaymentInterface $payment,
        array $context = [],
        ?PaymentRequestPayload $payload = null,
    ): ArrayObject {
        /** @var OrderInterface $order */
        $order = $payment->getOrder();

        /** @var CustomerInterface $customer */
        $customer = $order->getCustomer();

        /** @var ArrayObject<array-key, mixed> $details */
        $details = new ArrayObject();
        $details['amount'] = $payment->getAmount();
        $details['currency'] = $payment->getCurrencyCode();

        $details['metadata'] = [
            'customer_id' => $customer->getId(),
            'order_number' => $order->getNumber() ?? $order->getTokenValue() ?? $order->getId(),
        ];

        if ([] !== $context) {
            $details['payment_context'] = $context;
        }

        // DSP2 fields
        /** @var AddressInterface $shipping */
        $shipping = $order->getShippingAddress();
        /** @var AddressInterface $billing */
        $billing = $order->getBillingAddress();

        $deliveryType = $shipping->getId() === $billing->getId(
        ) ? self::DELIVERY_TYPE_BILLING : self::DELIVERY_TYPE_NEW;

        $this->addBillingInfo($billing, $customer, $order, $details);
        $this->addShippingInfo($shipping, $customer, $order, $deliveryType, $details);

        $paymentMethod = $payment->getMethod();
        $gatewayFactoryName = $paymentMethod?->getGatewayConfig()?->getFactoryName();

        $notificationUrl = $this->urlGenerator->generate('sylius_payment_method_notify', ['code' => $payment->getMethod()?->getCode()], UrlGeneratorInterface::ABSOLUTE_URL);
        $details['notification_url'] = $notificationUrl;

        if (
            PayPlugGatewayFactory::FACTORY_NAME === $gatewayFactoryName &&
            $paymentMethod instanceof PaymentMethodInterface
        ) {
            $details['allow_save_card'] = false;
            $details = $this->alterPayPlugDetailsForOneClick($paymentMethod, $order, $details, $payload?->payplugCardChoice);
            $details = $this->alterPayPlugDetailsForDeferredCapture($paymentMethod, $details);
        }

        if (OneyGatewayFactory::FACTORY_NAME === $gatewayFactoryName) {
            $details = $this->alterOneyDetails($details, $payload?->oneyPaymentChoice);
            $details->offsetSet('payment_context', $this->getCartContext($order));
        }

        if (ScalapayGatewayFactory::FACTORY_NAME === $gatewayFactoryName) {
            $details->offsetSet('payment_context', $this->getCartContext($order));
        }

        $this->addPaymentMethodFieldToDetails($details, $gatewayFactoryName ?? '');

        return $details;
    }

    /**
     * The number is read in each region of PhoneRegionResolver::resolve() in turn, the first one
     * in which it is valid wins.
     */
    public function formatNumber(string $phoneNumber, ?string $isoCode): array
    {
        $phoneNumberUtil = PhoneNumberUtil::getInstance();
        $regions = null !== $isoCode ? PhoneRegionResolver::resolve($isoCode) : [null];

        foreach ($regions as $region) {
            try {
                $parsed = $phoneNumberUtil->parse($phoneNumber, $region);
            } catch (NumberParseException) {
                continue;
            }

            if (!$phoneNumberUtil->isValidNumber($parsed)) {
                continue;
            }

            return [
                'phone' => $phoneNumberUtil->format($parsed, PhoneNumberFormat::E164),
                'is_mobile' => PhoneNumberType::MOBILE === $phoneNumberUtil->getNumberType($parsed),
            ];
        }

        return [
            'phone' => null,
            'is_mobile' => null,
        ];
    }

    private function formatTitle(CustomerInterface $customer): ?string
    {
        $title = CustomerTitleResolver::resolve($customer->getGender());

        return null !== $title ? strtolower($title) : null;
    }

    private function formatLanguageCode(?string $languageCode): ?string
    {
        if (null === $languageCode) {
            return null;
        }

        $parse = explode('_', $languageCode);

        return strtolower($parse[0]);
    }

    private function loadPhoneNumbers(
        ?array $phoneData,
        ?string &$mobilePhone = null,
        ?string &$landingPhone = null,
    ): void {
        if (null === $phoneData) {
            return;
        }
        if (!isset($phoneData['phone'], $phoneData['is_mobile'])) {
            return;
        }
        if (true === $phoneData['is_mobile']) {
            $mobilePhone = $phoneData['phone'];
        }
        if (true !== $phoneData['is_mobile']) {
            $landingPhone = $phoneData['phone'];
        }
    }

    private function addBillingInfo(
        AddressInterface $billing,
        CustomerInterface $customer,
        OrderInterface $order,
        ArrayObject &$details,
    ): void {
        //Sylius does not require any phone number so we have to considere it null
        $billingPhone = null !== $billing->getPhoneNumber() ? $this->formatNumber(
            $billing->getPhoneNumber(),
            $billing->getCountryCode(),
        ) : null;
        $this->loadPhoneNumbers($billingPhone, $billingMobilePhone, $billingLandingPhone);

        $details['billing'] = [
            'title' => $this->formatTitle($customer),
            'first_name' => $billing->getFirstName(),
            'last_name' => $billing->getLastName(),
            'company_name' => $billing->getCompany(),
            'email' => $customer->getEmail(),
            'mobile_phone_number' => $billingMobilePhone,
            'landline_phone_number' => $billingLandingPhone,
            'address1' => $billing->getStreet(),
            'address2' => null,
            'postcode' => $billing->getPostcode(),
            'city' => $billing->getCity(),
            'state' => $billing->getProvinceName(),
            'country' => $billing->getCountryCode(),
            'language' => $this->formatLanguageCode($order->getLocaleCode()),
        ];
    }

    private function addShippingInfo(
        AddressInterface $shipping,
        CustomerInterface $customer,
        OrderInterface $order,
        string $deliveryType,
        ArrayObject &$details,
    ): void {
        $shippingPhone = null !== $shipping->getPhoneNumber() ? $this->formatNumber(
            $shipping->getPhoneNumber(),
            $shipping->getCountryCode(),
        ) : null;
        $this->loadPhoneNumbers($shippingPhone, $shippingMobilePhone, $shippingLandingPhone);

        $details['shipping'] = [
            'title' => $this->formatTitle($customer),
            'first_name' => $shipping->getFirstName(),
            'last_name' => $shipping->getLastName(),
            'company_name' => $shipping->getCompany(),
            'email' => $customer->getEmail(),
            'mobile_phone_number' => $shippingMobilePhone,
            'landline_phone_number' => $shippingLandingPhone,
            'address1' => $shipping->getStreet(),
            'address2' => null,
            'postcode' => $shipping->getPostcode(),
            'city' => $shipping->getCity(),
            'state' => $shipping->getProvinceName(),
            'country' => $shipping->getCountryCode(),
            'language' => $this->formatLanguageCode($order->getLocaleCode()),
            'delivery_type' => $deliveryType,
        ];
    }

    private function alterPayPlugDetailsForOneClick(
        PaymentMethodInterface $paymentMethod,
        OrderInterface $order,
        ArrayObject $details,
        ?string $payloadCardId,
    ): ArrayObject {
        // No customer context here (a worker may handle the payment request): the payload card is
        // checked against the order's customer.
        if (null !== $payloadCardId && PayPlugGatewayFactory::CARD_CHOICE_OTHER !== $payloadCardId) {
            $card = $this->savedCardAccessChecker->getUsableCard($payloadCardId, SavedCardAccessChecker::payingCustomer($order), $paymentMethod);
            $details['payment_method'] = $card->getExternalId();
            $details['initiator'] = 'PAYER';

            return $details;
        }

        if (!$this->canSaveCardChecker->isAllowed($paymentMethod)) {
            return $details;
        }

        return $this->alterPayPlugDetailsForCardChoice(
            $paymentMethod,
            $order,
            $details,
            $payloadCardId ?? $this->checkoutSession->get('payplug_payment_method'),
        );
    }

    private function alterPayPlugDetailsForCardChoice(
        PaymentMethodInterface $paymentMethod,
        OrderInterface $order,
        ArrayObject $details,
        mixed $cardId,
    ): ArrayObject {
        if (null === $cardId || PayPlugGatewayFactory::CARD_CHOICE_OTHER === $cardId) {
            $details['allow_save_card'] = true;

            return $details;
        }

        $card = $this->savedCardAccessChecker->findCard($cardId);

        if (!$card instanceof Card) {
            return $details;
        }

        $this->savedCardAccessChecker->assertUsable($card, SavedCardAccessChecker::payingCustomer($order), $paymentMethod);

        $details['payment_method'] = $card->getExternalId();
        $details['initiator'] = 'PAYER';

        return $details;
    }

    private function alterPayPlugDetailsForDeferredCapture(
        PaymentMethodInterface $paymentMethod,
        ArrayObject $details,
    ): ArrayObject {
        if (!$this->payplugFeatureChecker->isDeferredCaptureEnabled($paymentMethod)) {
            return $details;
        }

        $details['authorized_amount'] = $details['amount'];
        unset($details['amount']);

        return $details;
    }

    private function alterOneyDetails(ArrayObject $details, ?string $payloadChoice): ArrayObject
    {
        $details['payment_method'] = $payloadChoice ?? $this->getSessionOneyChoice();
        $details['auto_capture'] = true;
        $details['authorized_amount'] = $details['amount'];
        unset($details['amount']);

        $billing = $details['billing'];
        if (null === $billing['company_name']) {
            $billing['company_name'] = sprintf('%s %s', $billing['first_name'], $billing['last_name']);
        }
        $details['billing'] = $billing;

        $shipping = $details['shipping'];
        if (null === $shipping['company_name']) {
            $shipping['company_name'] = sprintf('%s %s', $shipping['first_name'], $shipping['last_name']);
        }
        $details['shipping'] = $shipping;

        return $details;
    }

    /**
     * The x3 default only applies to a Twig checkout whose session holds no choice: without a
     * session (Shop API, worker) nothing tells which installments the shopper wants.
     */
    private function getSessionOneyChoice(): mixed
    {
        if (!$this->checkoutSession->isAvailable()) {
            throw InvalidPaymentRequestPayloadException::single(
                InvalidPaymentRequestPayloadException::ONEY_CHOICE_REQUIRED,
                'payload.' . PaymentRequestPayloadReader::ONEY_CHOICE_KEY,
            );
        }

        return $this->checkoutSession->get('oney_payment_method', self::ONEY_DEFAULT_CHOICE);
    }

    private function getCartContext(OrderInterface $order): array
    {
        /** @var Shipment $shipment */
        $shipment = $order->getShipments()->current();

        $expectedDeliveryDate = (new DateTime())->add(new DateInterval('P7D'))->format('Y-m-d');
        $deliveryType = $this->retrieveDeliveryType();
        $data = [];

        foreach ($order->getItems() as $orderItem) {
            $data[] = [
                'delivery_label' => (null !== $shipment->getMethod()) ? $shipment->getMethod()->getName() : 'none',
                'delivery_type' => $deliveryType,
                'expected_delivery_date' => $expectedDeliveryDate,
                'merchant_item_id' => (null !== $orderItem->getVariant()) ? $orderItem->getVariant()->getCode(
                ) : 'none',
                'brand' => $orderItem->getProductName(),
                'name' => $orderItem->getProductName() . ' ' . $orderItem->getVariantName(),
                'total_amount' => $orderItem->getTotal(),
                'price' => $orderItem->getUnitPrice(),
                'quantity' => $orderItem->getQuantity(),
            ];
        }

        return ['cart' => $data];
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    private function retrieveDeliveryType(): string
    {
        // Possible delivery type : [storepickup, networkpickup, travelpickup, carrier, edelivery]
        return 'storepickup';
    }

    private function addPaymentMethodFieldToDetails(ArrayObject $details, string $gatewayFactoryName): ArrayObject
    {
        $paymentMethods = [
            BancontactGatewayFactory::FACTORY_NAME => BancontactGatewayFactory::PAYMENT_METHOD_BANCONTACT,
            ApplePayGatewayFactory::FACTORY_NAME => ApplePayGatewayFactory::PAYMENT_METHOD_APPLE_PAY,
            AmericanExpressGatewayFactory::FACTORY_NAME => AmericanExpressGatewayFactory::PAYMENT_METHOD_AMERICAN_EXPRESS,
            ScalapayGatewayFactory::FACTORY_NAME => ScalapayGatewayFactory::PAYMENT_METHOD_SCALAPAY,
            WeroGatewayFactory::FACTORY_NAME => WeroGatewayFactory::PAYMENT_METHOD_WERO,
        ];
        // match function is only supported by php 8. so can not use it here.
        foreach ($paymentMethods as $name => $method) {
            if ($gatewayFactoryName !== $name) {
                continue;
            }
            $details['payment_method'] = $method;
        }

        return $details;
    }
}
