<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Creator;

use Doctrine\Common\Collections\ArrayCollection;
use PayPlug\SyliusPayPlugPlugin\Checker\CanSaveCardCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayload;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemInterface;
use Sylius\Component\Core\Model\OrderItemUnitInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Model\ShippingMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PayPlugPaymentDataCreatorTest extends TestCase
{
    private CanSaveCardCheckerInterface&MockObject $canSaveCardChecker;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private RequestStack $requestStack;

    private SessionInterface $session;

    private PayplugFeatureChecker&MockObject $payplugFeatureChecker;

    private UrlGeneratorInterface&MockObject $urlGenerator;

    private PayPlugPaymentDataCreator $creator;

    protected function setUp(): void
    {
        $this->canSaveCardChecker = $this->createMock(CanSaveCardCheckerInterface::class);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);
        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);
        $this->payplugFeatureChecker = $this->createMock(PayplugFeatureChecker::class);
        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);

        $this->creator = new PayPlugPaymentDataCreator(
            $this->canSaveCardChecker,
            new SavedCardAccessChecker($this->payplugCardRepository, $this->payplugFeatureChecker),
            new CheckoutSessionReader($this->requestStack),
            $this->payplugFeatureChecker,
            $this->urlGenerator,
        );
    }

    // -------------------------------------------------------------------------
    // formatNumber() tests
    // -------------------------------------------------------------------------

    /**
     * Parses a valid French mobile number (06…) via libphonenumber.
     * Expects E.164 format and is_mobile=true.
     */
    public function testFormatNumber_validMobileNumberFR_returnsMobileFlag(): void
    {
        $result = $this->creator->formatNumber('0615151515', 'FR');

        self::assertSame('+33615151515', $result['phone']);
        self::assertTrue($result['is_mobile']);
    }

    /**
     * Parses a valid French landline number (01…) via libphonenumber.
     * Expects E.164 format and is_mobile=false.
     */
    public function testFormatNumber_validLandlineNumberFR_returnsNonMobileFlag(): void
    {
        $result = $this->creator->formatNumber('0123456789', 'FR');

        self::assertStringStartsWith('+33', $result['phone']);
        self::assertFalse($result['is_mobile']);
    }

    /**
     * Passes a too-short number that fails libphonenumber validation (not parseable as valid).
     * Expects both phone and is_mobile to be null.
     */
    public function testFormatNumber_invalidNumber_returnsNullValues(): void
    {
        $result = $this->creator->formatNumber('123', 'FR');

        self::assertNull($result['phone']);
        self::assertNull($result['is_mobile']);
    }

    /**
     * Passes a non-numeric string that libphonenumber cannot parse at all.
     * Expects both phone and is_mobile to be null (exception caught internally).
     */
    public function testFormatNumber_unparseable_returnsNullValues(): void
    {
        // A string that libphonenumber cannot parse at all
        $result = $this->creator->formatNumber('not-a-phone', 'FR');

        self::assertNull($result['phone']);
        self::assertNull($result['is_mobile']);
    }

    /**
     * Parses a valid Belgian landline number with the BE region hint.
     * Verifies the country-code prefix (+32) is correctly applied in E.164 format.
     */
    public function testFormatNumber_validBelgianNumber_returnsFormattedE164(): void
    {
        $result = $this->creator->formatNumber('023456789', 'BE');

        self::assertSame('+3223456789', $result['phone']);
        self::assertFalse($result['is_mobile']);
    }

    /**
     * @dataProvider phoneRegionProvider
     */
    public function testFormatNumber_readsTheNumberInTheAddressRegionsAndAcceptsForeignNumbers(
        string $phoneNumber,
        ?string $isoCode,
        ?string $expectedPhone,
        ?bool $expectedIsMobile,
    ): void {
        $result = $this->creator->formatNumber($phoneNumber, $isoCode);

        self::assertSame(['phone' => $expectedPhone, 'is_mobile' => $expectedIsMobile], $result);
    }

    /**
     * @return iterable<string, array{string, string|null, string|null, bool|null}>
     */
    public static function phoneRegionProvider(): iterable
    {
        yield 'metropolitan mobile on a MQ address' => ['07 81 23 45 67', 'MQ', '+33781234567', true];
        yield 'metropolitan mobile on a lowercase mq address' => ['07 81 23 45 67', 'mq', '+33781234567', true];
        yield 'MQ mobile stays in MQ' => ['0696 12 34 56', 'MQ', '+596696123456', true];
        yield 'YT landline also valid in FR stays in YT' => ['02 69 61 23 45', 'YT', '+262269612345', false];
        yield 'shared +590 mobile on a BL address' => ['0690 12 34 56', 'BL', '+590690123456', true];
        yield 'shared +590 mobile on a MF address' => ['0690123456', 'MF', '+590690123456', true];
        yield 'shared +590 landline on a MF address' => ['0590871234', 'MF', '+590590871234', false];
        yield 'FR mobile on a DE address' => ['+33612345678', 'DE', '+33612345678', true];
        yield 'FR landline on a DE address' => ['+33142345678', 'DE', '+33142345678', false];
        yield 'FR mobile with 00 prefix on a BE address' => ['0033609860479', 'BE', '+33609860479', true];
        yield 'BE mobile with 00 prefix on a FR address' => ['0032 470 12 34 56', 'FR', '+32470123456', true];
        yield 'FR mobile on a FR address' => ['06 12 34 56 78', 'FR', '+33612345678', true];
        yield 'national number read in DE, not retried as FR' => ['0612345678', 'DE', '+49612345678', false];
        yield 'national number invalid in BE, not retried as FR' => ['0612345678', 'BE', null, null];
        yield 'invalid number on a MQ address' => ['0612 34', 'MQ', null, null];
        yield 'national number without country' => ['0612345678', null, null, null];
        yield 'international number without country' => ['+33612345678', null, '+33612345678', true];
    }

    /**
     * @dataProvider frenchNumberingTerritoryProvider
     */
    public function testFormatNumber_withAMetropolitanMobileOnAnOverseasTerritory_returnsItAsFrench(
        string $isoCode,
    ): void {
        $result = $this->creator->formatNumber('0612345678', $isoCode);

        self::assertSame(['phone' => '+33612345678', 'is_mobile' => true], $result);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frenchNumberingTerritoryProvider(): iterable
    {
        foreach (['GP', 'MQ', 'RE', 'GF', 'YT', 'PM', 'BL', 'MF', 'NC', 'PF', 'WF'] as $isoCode) {
            yield $isoCode => [$isoCode];
        }
    }

    // -------------------------------------------------------------------------
    // create() — basic fields
    // -------------------------------------------------------------------------

    /**
     * Calls create() with a minimal payment (no gateway, no phone).
     * Verifies amount, currency, customer_id and order_number are all set in the output.
     */
    public function testCreate_basicPayment_populatesAmountCurrencyMetadata(): void
    {
        $payment = $this->buildMinimalPayment(1500, 'EUR', 42, 'ORDER-001');

        $details = $this->creator->create($payment);

        self::assertSame(1500, $details['amount']);
        self::assertSame('EUR', $details['currency']);
        self::assertSame(42, $details['metadata']['customer_id']);
        self::assertSame('ORDER-001', $details['metadata']['order_number']);
    }

    /**
     * Calls create() with an explicit $context array passed as second argument.
     * Verifies the array is forwarded verbatim as payment_context in the output.
     */
    public function testCreate_withContext_addsPaymentContextField(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1');
        $context = ['some' => 'context'];

        $details = $this->creator->create($payment, $context);

        self::assertSame($context, $details['payment_context']);
    }

    /**
     * Calls create() without passing a $context argument (default null).
     * Verifies payment_context is absent from the output array.
     */
    public function testCreate_withoutContext_doesNotAddPaymentContextField(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1');

        $details = $this->creator->create($payment);

        self::assertArrayNotHasKey('payment_context', $details->getArrayCopy());
    }

    // -------------------------------------------------------------------------
    // create() — billing address title (gender mapping)
    // -------------------------------------------------------------------------

    /**
     * Builds a payment with a customer whose gender is 'm'.
     * Verifies formatTitle() maps it to the PayPlug salutation 'mr'.
     */
    public function testCreate_maleCustomer_billingTitleIsMr(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm');

        $details = $this->creator->create($payment);

        self::assertSame('mr', $details['billing']['title']);
    }

    /**
     * Builds a payment with a customer whose gender is 'f'.
     * Verifies formatTitle() maps it to the PayPlug salutation 'mrs'.
     */
    public function testCreate_femaleCustomer_billingTitleIsMrs(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'f');

        $details = $this->creator->create($payment);

        self::assertSame('mrs', $details['billing']['title']);
    }

    /**
     * Builds a payment with a customer whose gender is an unrecognised value ('u').
     * Verifies formatTitle() returns null (no match in the gender→salutation map).
     */
    public function testCreate_unknownGenderCustomer_billingTitleIsNull(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'u');

        $details = $this->creator->create($payment);

        self::assertNull($details['billing']['title']);
    }

    // -------------------------------------------------------------------------
    // create() — locale / language code
    // -------------------------------------------------------------------------

    /**
     * Sets the order locale to 'fr_FR' (full Sylius locale with region).
     * Verifies formatLanguageCode() truncates it to just 'fr' in billing.language.
     */
    public function testCreate_frFrLocale_billingLanguageIsFr(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'fr_FR');

        $details = $this->creator->create($payment);

        self::assertSame('fr', $details['billing']['language']);
    }

    /**
     * Sets the order locale to 'en_US'.
     * Verifies formatLanguageCode() truncates it to 'en'.
     */
    public function testCreate_enUsLocale_billingLanguageIsEn(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'en_US');

        $details = $this->creator->create($payment);

        self::assertSame('en', $details['billing']['language']);
    }

    // -------------------------------------------------------------------------
    // create() — delivery type (billing vs new)
    // -------------------------------------------------------------------------

    /**
     * Uses identical address IDs for billing and shipping.
     * Verifies the delivery_type field is set to 'BILLING' (ship-to-billing shortcut).
     */
    public function testCreate_sameShippingAndBillingId_deliveryTypeIsBilling(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'fr_FR', sameAddress: true);

        $details = $this->creator->create($payment);

        self::assertSame('BILLING', $details['shipping']['delivery_type']);
    }

    /**
     * Uses distinct address IDs for billing and shipping.
     * Verifies the delivery_type field is set to 'NEW'.
     */
    public function testCreate_differentShippingAndBillingId_deliveryTypeIsNew(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'fr_FR', sameAddress: false);

        $details = $this->creator->create($payment);

        self::assertSame('NEW', $details['shipping']['delivery_type']);
    }

    // -------------------------------------------------------------------------
    // create() — PayPlug gateway one-click / deferred capture
    // -------------------------------------------------------------------------

    /**
     * Uses the PayPlug gateway with CanSaveCardChecker returning false and deferred capture disabled.
     * Verifies allow_save_card is false (one-click feature off).
     */
    public function testCreate_payplugGateway_setsAllowSaveCardFalseByDefault(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(false);
        $this->payplugFeatureChecker->method('isDeferredCaptureEnabled')->willReturn(false);

        $details = $this->creator->create($payment);

        self::assertFalse($details['allow_save_card']);
    }

    /**
     * One-click is allowed but the session holds no 'payplug_payment_method' key (new customer).
     * Verifies allow_save_card is true so the card-saving checkbox appears at checkout.
     */
    public function testCreate_payplugGatewayWithOneClickAllowed_sessionNull_setsAllowSaveCardTrue(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->payplugFeatureChecker->method('isDeferredCaptureEnabled')->willReturn(false);

        $details = $this->creator->create($payment);

        self::assertTrue($details['allow_save_card']);
    }

    /**
     * One-click is allowed and the session holds 'other' (not a numeric card ID).
     * Verifies allow_save_card is still true and no payment_method/initiator fields are injected.
     */
    public function testCreate_payplugGatewayWithOneClickAllowed_sessionOther_setsAllowSaveCardTrue(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->payplugFeatureChecker->method('isDeferredCaptureEnabled')->willReturn(false);

        $this->session->set('payplug_payment_method', 'other');

        $details = $this->creator->create($payment);

        self::assertTrue($details['allow_save_card']);
    }

    /**
     * Session holds a numeric card ID that resolves to a saved Card entity in the repository.
     * Verifies the card's external ID is set as payment_method and initiator is set to 'PAYER'.
     */
    public function testCreate_payplugGatewayWithValidCardId_setsPaymentMethodFromCard(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $this->payplugFeatureChecker->method('isDeferredCaptureEnabled')->willReturn(false);

        $this->session->set('payplug_payment_method', '42');

        $card = $this->ownedCard($payment, 'card_ext_id_xyz');
        $this->payplugCardRepository->method('find')->with(42)->willReturn($card);

        $details = $this->creator->create($payment);

        self::assertSame('card_ext_id_xyz', $details['payment_method']);
        self::assertSame('PAYER', $details['initiator']);
    }

    /**
     * Session holds a numeric card ID that returns null from the repository (card not found).
     * Verifies payment_method and initiator are absent from the output (one-click skipped).
     */
    public function testCreate_payplugGatewayWithInvalidCardId_skipsPaymentMethod(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->payplugFeatureChecker->method('isDeferredCaptureEnabled')->willReturn(false);

        $this->session->set('payplug_payment_method', '99');

        $this->payplugCardRepository->method('find')->with(99)->willReturn(null);

        $details = $this->creator->create($payment);

        self::assertArrayNotHasKey('payment_method', $details->getArrayCopy());
        self::assertArrayNotHasKey('initiator', $details->getArrayCopy());
    }

    /**
     * Shop API: the saved card chosen in the payload is sent as the payment method, with the payer
     * as initiator, without any customer context (as in a messenger worker).
     */
    public function testCreate_payplugGatewayWithPayloadCard_paysWithTheSavedCard(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->makeTheRequestStateless();
        $this->canSaveCardChecker->method('isAllowed')->willReturn(false);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $this->payplugCardRepository->method('find')->with(5)->willReturn($this->ownedCard($payment, 'card_alias_5'));

        $details = $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: '5'));

        self::assertSame('card_alias_5', $details['payment_method']);
        self::assertSame('PAYER', $details['initiator']);
        self::assertFalse($details['allow_save_card']);
    }

    public function testCreate_payplugGatewayWithPayloadCardOfAnotherCustomer_isRefused(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $card = $this->ownedCard($payment, 'card_alias_5')->setCustomer($this->createMock(CustomerInterface::class));
        $this->payplugCardRepository->method('find')->willReturn($card);

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: '5'));
    }

    public function testCreate_payplugGatewayWithPayloadCardOfAnotherMethod_isRefused(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $card = $this->ownedCard($payment, 'card_alias_5')->setPaymentMethod($this->createMock(PaymentMethodInterface::class));
        $this->payplugCardRepository->method('find')->willReturn($card);

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: '5'));
    }

    public function testCreate_payplugGatewayWithUnknownPayloadCard_isRefused(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $this->payplugCardRepository->method('find')->willReturn(null);

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: '5'));
    }

    public function testCreate_payplugGatewayWithPayloadCardOnAGuestOrder_requiresACustomer(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME, createdByGuest: true);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $this->payplugCardRepository->expects(self::never())->method('find');

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER);

        $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: '5'));
    }

    public function testCreate_payplugGatewayWithPayloadCardWhileOneClickIsDisabled_isRefused(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(false);
        $this->payplugCardRepository->expects(self::never())->method('find');

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: '5'));
    }

    public function testCreate_payplugGatewayWithPayloadOther_isANewCardEvenWhenTheSessionHoldsOne(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->session->set('payplug_payment_method', '42');
        $this->payplugCardRepository->expects(self::never())->method('find');

        $details = $this->creator->create($payment, [], new PaymentRequestPayload(payplugCardChoice: 'other'));

        self::assertTrue($details['allow_save_card']);
        self::assertArrayNotHasKey('initiator', $details->getArrayCopy());
    }

    public function testCreate_payplugGatewayOnTheShopApiWithoutPayload_readsNoSessionAndOffersToSaveTheCard(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->makeTheRequestStateless();
        $this->session->set('payplug_payment_method', '42');
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->payplugCardRepository->expects(self::never())->method('find');

        $details = $this->creator->create($payment, [], PaymentRequestPayload::empty());

        self::assertTrue($details['allow_save_card']);
        self::assertArrayNotHasKey('initiator', $details->getArrayCopy());
    }

    /**
     * Twig checkout: the session card id comes from a free text field, so it is checked against
     * the paying customer too.
     */
    public function testCreate_payplugGatewayWithSessionCardOfAnotherCustomer_isRefused(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(true);
        $this->payplugFeatureChecker->method('isOneClickEnabled')->willReturn(true);
        $this->session->set('payplug_payment_method', '42');
        $card = $this->ownedCard($payment, 'card_alias_42')->setCustomer($this->createMock(CustomerInterface::class));
        $this->payplugCardRepository->method('find')->with(42)->willReturn($card);

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->creator->create($payment);
    }

    /**
     * Enables deferred capture via PayplugFeatureChecker.
     * Verifies amount is replaced by authorized_amount and the amount key is absent from the payload.
     */
    public function testCreate_payplugGatewayWithDeferredCapture_convertsAmountToAuthorizedAmount(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(PayPlugGatewayFactory::FACTORY_NAME);
        $this->canSaveCardChecker->method('isAllowed')->willReturn(false);
        $this->payplugFeatureChecker->method('isDeferredCaptureEnabled')->willReturn(true);

        $details = $this->creator->create($payment);

        self::assertArrayNotHasKey('amount', $details->getArrayCopy());
        self::assertSame(1000, $details['authorized_amount']);
    }

    // -------------------------------------------------------------------------
    // create() — Oney gateway
    // -------------------------------------------------------------------------

    /**
     * Uses the Oney gateway factory with a session value selecting 'oney_x3_with_fees'.
     * Verifies payment_method, auto_capture, authorized_amount and payment_context are all set.
     */
    public function testCreate_oneyGateway_setsOneySpecificFields(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(OneyGatewayFactory::FACTORY_NAME);

        $this->session->set('oney_payment_method', 'oney_x3_with_fees');

        $details = $this->creator->create($payment);

        self::assertSame('oney_x3_with_fees', $details['payment_method']);
        self::assertTrue($details['auto_capture']);
        self::assertArrayNotHasKey('amount', $details->getArrayCopy());
        self::assertSame(1000, $details['authorized_amount']);
        self::assertArrayHasKey('payment_context', $details->getArrayCopy());
    }

    /**
     * The shopper chose x4 in the payment request payload: PayPlug receives x4, even when the
     * session holds another choice.
     */
    public function testCreate_oneyGatewayWithPayloadChoice_sendsThePayloadChoice(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(OneyGatewayFactory::FACTORY_NAME);
        $this->session->set('oney_payment_method', 'oney_x3_with_fees');

        $details = $this->creator->create($payment, [], new PaymentRequestPayload(oneyPaymentChoice: 'oney_x4_with_fees'));

        self::assertSame('oney_x4_with_fees', $details['payment_method']);
    }

    public function testCreate_oneyGatewayWithPayloadChoiceOnTheShopApi_sendsItWithoutTouchingTheSession(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(OneyGatewayFactory::FACTORY_NAME);
        $this->makeTheRequestStateless();

        $details = $this->creator->create($payment, [], new PaymentRequestPayload(oneyPaymentChoice: 'oney_x4_with_fees'));

        self::assertSame('oney_x4_with_fees', $details['payment_method']);
        self::assertFalse($this->session->isStarted());
    }

    public function testCreate_oneyGatewayWithoutChoiceOnTheShopApi_isRefusedInsteadOfDefaultingToX3(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(OneyGatewayFactory::FACTORY_NAME);
        $this->makeTheRequestStateless();

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::ONEY_CHOICE_REQUIRED);

        $this->creator->create($payment, [], PaymentRequestPayload::empty());
    }

    public function testCreate_oneyGatewayWithoutChoiceInAWorker_isRefused(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(OneyGatewayFactory::FACTORY_NAME);
        $this->requestStack->pop();

        $this->expectPayloadViolation(InvalidPaymentRequestPayloadException::ONEY_CHOICE_REQUIRED);

        $this->creator->create($payment);
    }

    /**
     * Twig checkout with a session that holds no Oney choice keeps the x3 default.
     */
    public function testCreate_oneyGatewayWithAnEmptySession_keepsTheX3Default(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(OneyGatewayFactory::FACTORY_NAME);

        $details = $this->creator->create($payment);

        self::assertSame('oney_x3_with_fees', $details['payment_method']);
    }

    // -------------------------------------------------------------------------
    // create() — Bancontact gateway (PPRO payment_method field)
    // -------------------------------------------------------------------------

    /**
     * Uses the Bancontact gateway factory (a PPRO method routed through PayPlug).
     * Verifies the payment_method field is set to the literal string 'bancontact'.
     */
    public function testCreate_bancontactGateway_setsBancontactPaymentMethod(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(BancontactGatewayFactory::FACTORY_NAME);

        $details = $this->creator->create($payment);

        self::assertSame('bancontact', $details['payment_method']);
    }

    // -------------------------------------------------------------------------
    // create() — Wero gateway (PPRO payment_method field)
    // -------------------------------------------------------------------------

    /**
     * Uses the Wero gateway factory (a PPRO method routed through PayPlug).
     * Verifies the payment_method field is set to the literal string 'wero'.
     */
    public function testCreate_weroGateway_setsWeroPaymentMethod(): void
    {
        $payment = $this->buildMinimalPaymentWithGateway(WeroGatewayFactory::FACTORY_NAME);

        $details = $this->creator->create($payment);

        self::assertSame('wero', $details['payment_method']);
    }

    // -------------------------------------------------------------------------
    // create() — phone number in billing / shipping address
    // -------------------------------------------------------------------------

    /**
     * Sets a French mobile number on the billing address.
     * Verifies mobile_phone_number is populated and landline_phone_number is null.
     */
    public function testCreate_withMobilePhoneInBillingAddress_populatesMobilePhone(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'fr_FR', false, '0615151515');

        $details = $this->creator->create($payment);

        self::assertSame('+33615151515', $details['billing']['mobile_phone_number']);
        self::assertNull($details['billing']['landline_phone_number']);
    }

    /**
     * Sets a French landline number on the billing address.
     * Verifies landline_phone_number is populated and mobile_phone_number is null.
     */
    public function testCreate_withLandlinePhoneInBillingAddress_populatesLandlinePhone(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'fr_FR', false, '0123456789');

        $details = $this->creator->create($payment);

        self::assertNull($details['billing']['mobile_phone_number']);
        self::assertStringStartsWith('+33', $details['billing']['landline_phone_number']);
    }

    /**
     * Sets getPhoneNumber() to null on the billing address.
     * Verifies both mobile_phone_number and landline_phone_number are null in the output.
     */
    public function testCreate_withNullPhone_doesNotPopulatePhoneFields(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', 'm', 'fr_FR', false, null);

        $details = $this->creator->create($payment);

        self::assertNull($details['billing']['mobile_phone_number']);
        self::assertNull($details['billing']['landline_phone_number']);
    }

    public function testCreate_withAMetropolitanMobileOnAnOverseasAddress_sendsItAsFrenchInBillingAndShipping(): void
    {
        $payment = $this->buildMinimalPayment(1000, 'EUR', 1, 'ORD-1', phone: '07 81 23 45 67', countryCode: 'MQ');

        $details = $this->creator->create($payment);

        self::assertSame('+33781234567', $details['billing']['mobile_phone_number']);
        self::assertNull($details['billing']['landline_phone_number']);
        self::assertSame('+33781234567', $details['shipping']['mobile_phone_number']);
        self::assertNull($details['shipping']['landline_phone_number']);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function buildMinimalPayment(
        int $amount,
        string $currency,
        int $customerId,
        string $orderNumber,
        string $gender = 'm',
        string $locale = 'fr_FR',
        bool $sameAddress = false,
        ?string $phone = null,
        string $countryCode = 'FR',
    ): PaymentInterface {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn($customerId);
        $customer->method('getGender')->willReturn($gender);
        $customer->method('getEmail')->willReturn('test@example.com');

        $billingAddress = $this->buildAddress(1, $countryCode, $phone);
        $shippingAddress = $this->buildAddress($sameAddress ? 1 : 2, $countryCode, $phone);

        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($customer);
        $order->method('getNumber')->willReturn($orderNumber);
        $order->method('getLocaleCode')->willReturn($locale);
        $order->method('getBillingAddress')->willReturn($billingAddress);
        $order->method('getShippingAddress')->willReturn($shippingAddress);
        $order->method('getItems')->willReturn(new ArrayCollection([]));
        $order->method('getShipments')->willReturn(new ArrayCollection([]));

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getAmount')->willReturn($amount);
        $payment->method('getCurrencyCode')->willReturn($currency);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethod')->willReturn(null);

        return $payment;
    }

    private function buildMinimalPaymentWithGateway(string $factoryName, bool $createdByGuest = false): PaymentInterface
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(1);
        $customer->method('getGender')->willReturn('m');
        $customer->method('getEmail')->willReturn('test@example.com');

        $billingAddress = $this->buildAddress(1, 'FR', null);
        $shippingAddress = $this->buildAddress(2, 'FR', null);

        $variant = $this->createMock(ProductVariantInterface::class);
        $variant->method('getCode')->willReturn('PROD-001');

        $unit = $this->createMock(OrderItemUnitInterface::class);
        $unit->method('getId')->willReturn(10);

        $orderItem = $this->createMock(OrderItemInterface::class);
        $orderItem->method('getUnits')->willReturn(new ArrayCollection([$unit]));
        $orderItem->method('getVariant')->willReturn($variant);
        $orderItem->method('getProductName')->willReturn('Product A');
        $orderItem->method('getVariantName')->willReturn('Size M');
        $orderItem->method('getTotal')->willReturn(1000);
        $orderItem->method('getUnitPrice')->willReturn(1000);
        $orderItem->method('getQuantity')->willReturn(1);

        $shippingMethod = $this->createMock(ShippingMethodInterface::class);
        $shippingMethod->method('getName')->willReturn('DHL');

        $shipment = $this->createMock(ShipmentInterface::class);
        $shipment->method('getMethod')->willReturn($shippingMethod);

        $itemUnitsCollection = $this->createMock(\Doctrine\Common\Collections\Collection::class);
        $itemUnitsCollection->method('count')->willReturn(1);

        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($customer);
        $order->method('getNumber')->willReturn('ORD-001');
        $order->method('getLocaleCode')->willReturn('fr_FR');
        $order->method('getBillingAddress')->willReturn($billingAddress);
        $order->method('getShippingAddress')->willReturn($shippingAddress);
        $order->method('getItems')->willReturn(new ArrayCollection([$orderItem]));
        $order->method('getShipments')->willReturn(new ArrayCollection([$shipment]));
        $order->method('getItemUnits')->willReturn($itemUnitsCollection);
        $order->method('isCreatedByGuest')->willReturn($createdByGuest);

        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getAmount')->willReturn(1000);
        $payment->method('getCurrencyCode')->willReturn('EUR');
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethod')->willReturn($paymentMethod);

        return $payment;
    }

    private function ownedCard(PaymentInterface $payment, string $externalId): Card
    {
        $customer = $payment->getOrder()?->getCustomer();
        $method = $payment->getMethod();
        self::assertInstanceOf(CustomerInterface::class, $customer);
        self::assertInstanceOf(PaymentMethodInterface::class, $method);

        return (new Card())->setExternalId($externalId)->setCustomer($customer)->setPaymentMethod($method);
    }

    private function makeTheRequestStateless(): void
    {
        $this->requestStack->getCurrentRequest()?->attributes->set('_stateless', true);
    }

    private function expectPayloadViolation(string $code): void
    {
        $this->expectException(InvalidPaymentRequestPayloadException::class);
        $this->expectExceptionMessage($code);
    }

    private function buildAddress(int $id, string $countryCode, ?string $phone): AddressInterface
    {
        $address = $this->createMock(AddressInterface::class);
        $address->method('getId')->willReturn($id);
        $address->method('getCountryCode')->willReturn($countryCode);
        $address->method('getPhoneNumber')->willReturn($phone);
        $address->method('getFirstName')->willReturn('John');
        $address->method('getLastName')->willReturn('Doe');
        $address->method('getCompany')->willReturn(null);
        $address->method('getStreet')->willReturn('1 Rue de la Paix');
        $address->method('getPostcode')->willReturn('75001');
        $address->method('getCity')->willReturn('Paris');
        $address->method('getProvinceName')->willReturn(null);

        return $address;
    }
}
