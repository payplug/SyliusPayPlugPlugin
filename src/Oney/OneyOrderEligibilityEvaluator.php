<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Oney;

use PayPlug\SyliusPayPlugPlugin\Checker\OneyCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use PayPlug\SyliusPayPlugPlugin\Validator\OneyInvalidDataRetriever;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;

/**
 * Applies the rules that remove Oney from the payment methods of an order (enabled, amount, item
 * count, countries) and the contact rule checked when Oney is submitted (email, mobile phones),
 * reading the account of the Oney payment method of the order's channel.
 */
final class OneyOrderEligibilityEvaluator implements OneyOrderEligibilityEvaluatorInterface
{
    private const CONTACT_REASONS = [
        'email' => OneyIneligibilityReason::EMAIL_INVALID,
        'shipping_phone' => OneyIneligibilityReason::SHIPPING_PHONE_INVALID,
        'billing_phone' => OneyIneligibilityReason::BILLING_PHONE_INVALID,
    ];

    public function __construct(
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private GatewayAccountResolverInterface $gatewayAccountResolver,
        private OneyCheckerInterface $oneyChecker,
        private OneyInvalidDataRetriever $invalidDataRetriever,
    ) {
    }

    public function evaluate(OrderInterface $order): OneyEligibility
    {
        $paymentMethod = $this->oneyPaymentMethod($order);
        if (null === $paymentMethod || !$this->gatewayAccountResolver->oneyPermission($paymentMethod)) {
            return new OneyEligibility([OneyIneligibilityReason::NOT_ENABLED->toArray()], null);
        }

        $currencyCode = $order->getCurrencyCode();
        $limits = null === $currencyCode ? null : $this->gatewayAccountResolver->oneyLimits($paymentMethod, $currencyCode);

        return new OneyEligibility([
            ...$this->amountReasons($order->getTotal(), $limits),
            ...$this->itemReasons($order),
            ...$this->addressReasons($order, $paymentMethod),
        ], $limits);
    }

    private function oneyPaymentMethod(OrderInterface $order): ?PaymentMethodInterface
    {
        $channel = $order->getChannel();

        return $channel instanceof ChannelInterface
            ? $this->paymentMethodRepository->findOneEnabledByGatewayNameAndChannel(OneyGatewayFactory::FACTORY_NAME, $channel)
            : null;
    }

    /**
     * @param array{currency: string, minAmount: int, maxAmount: int}|null $limits
     *
     * @return list<array<string, mixed>>
     */
    private function amountReasons(int $total, ?array $limits): array
    {
        if (null === $limits) {
            return [OneyIneligibilityReason::CURRENCY_NOT_SUPPORTED->toArray()];
        }

        if ($total < $limits['minAmount']) {
            return [OneyIneligibilityReason::AMOUNT_BELOW_MINIMUM->toArray(['minAmount' => $limits['minAmount'], 'currency' => $limits['currency']])];
        }

        return $total > $limits['maxAmount']
            ? [OneyIneligibilityReason::AMOUNT_ABOVE_MAXIMUM->toArray(['maxAmount' => $limits['maxAmount'], 'currency' => $limits['currency']])]
            : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function itemReasons(OrderInterface $order): array
    {
        return $this->oneyChecker->isNumberOfProductEligible($order->getItemUnits()->count())
            ? []
            : [OneyIneligibilityReason::TOO_MANY_ITEMS->toArray(['maxItems' => OneyGatewayFactory::MAX_ITEMS])];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function addressReasons(OrderInterface $order, PaymentMethodInterface $paymentMethod): array
    {
        $shippingAddress = $order->getShippingAddress();
        $billingAddress = $order->getBillingAddress();
        if (null === $shippingAddress || null === $billingAddress) {
            return [OneyIneligibilityReason::ADDRESS_MISSING->toArray()];
        }

        return [
            ...$this->countryReasons($shippingAddress, $billingAddress, $paymentMethod),
            ...$this->contactReasons($order),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function countryReasons(
        AddressInterface $shippingAddress,
        AddressInterface $billingAddress,
        PaymentMethodInterface $paymentMethod,
    ): array {
        $allowedCountries = $this->gatewayAccountResolver->oneyAllowedCountries($paymentMethod) ?? [];
        $countryCode = $shippingAddress->getCountryCode();

        $eligible = null !== $countryCode &&
            $countryCode === $billingAddress->getCountryCode() &&
            \in_array($countryCode, $allowedCountries, true);

        return $eligible ? [] : [OneyIneligibilityReason::COUNTRY_NOT_ELIGIBLE->toArray(['allowedCountries' => $allowedCountries])];
    }

    /**
     * Only called once both addresses are known, as {@see OneyInvalidDataRetriever} requires.
     *
     * @return list<array<string, mixed>>
     */
    private function contactReasons(OrderInterface $order): array
    {
        if (null === $order->getCustomer()) {
            return [OneyIneligibilityReason::EMAIL_INVALID->toArray()];
        }

        $reasons = [];
        foreach (array_keys($this->invalidDataRetriever->getForOrder($order)) as $field) {
            $reason = self::CONTACT_REASONS[$field] ?? null;
            if (null !== $reason) {
                $reasons[] = $reason->toArray();
            }
        }

        return $reasons;
    }
}
