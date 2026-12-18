<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Scalapay;

use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfig;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproEligibilityChecker;
use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PaymentConfigurationKeys;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;

/**
 * What a headless front needs to render the Scalapay widget, read from the stored configuration of
 * a Scalapay payment method only: the public merchant token, the Scalapay environment, the widget
 * language, the per-page settings and the amount range. Amounts are EUR cents.
 */
final class ScalapayShopConfigurationProvider
{
    private const CURRENCY = PproConfig::CURRENCY;

    public function __construct(
        private PproEligibilityChecker $eligibilityChecker,
        private ScalapayWidgetEnvironment $environment,
    ) {
    }

    /**
     * @return array<string, mixed> the settings and the verdict for $order
     */
    public function forOrder(OrderInterface $order, PaymentMethodInterface $paymentMethod): array
    {
        $configuration = $this->settings($paymentMethod, (string) $order->getLocaleCode());
        $stored = $this->eligibilityChecker->storedConfig($paymentMethod);
        $reasons = $this->reasons($order, $paymentMethod, $stored, isset($configuration[PaymentConfigurationKeys::MERCHANT_TOKEN]));

        $configuration[PaymentConfigurationKeys::ELIGIBILITY] = ['eligible' => [] === $reasons, 'reasons' => $reasons] +
            $this->bounds($stored);

        return $configuration;
    }

    /**
     * Without an order there is no amount the plugin can trust: the front compares its own amount
     * to the bounds.
     *
     * @return array<string, mixed>
     */
    public function forChannel(PaymentMethodInterface $paymentMethod, string $localeCode): array
    {
        $configuration = $this->settings($paymentMethod, $localeCode);
        $configuration[PaymentConfigurationKeys::ELIGIBILITY] = $this->bounds($this->eligibilityChecker->storedConfig($paymentMethod));

        return $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(PaymentMethodInterface $paymentMethod, string $localeCode): array
    {
        $config = $paymentMethod->getGatewayConfig()?->getConfig() ?? [];
        $merchantToken = ScalapayMerchantTokenReader::read($config);

        return (null === $merchantToken ? [] : [PaymentConfigurationKeys::MERCHANT_TOKEN => $merchantToken]) + [
            PaymentConfigurationKeys::ENVIRONMENT => $this->environment->name(),
            PaymentConfigurationKeys::LANGUAGE => ScalapayWidgetLanguage::fromLocaleCode($localeCode),
            PaymentConfigurationKeys::WIDGET => self::widget($config),
        ];
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<string, array{enabled: bool, amountSelector: string|null}>
     */
    private static function widget(array $config): array
    {
        $widget = [];
        foreach (ScalapayWidgetSettings::PAGES as $page) {
            $widget[$page] = [
                'enabled' => ScalapayWidgetSettings::isEnabled($config, $page),
                'amountSelector' => ScalapayWidgetSettings::amountSelector($config, $page),
            ];
        }

        return $widget;
    }

    /**
     * @return array{currency: string, minAmount: int|null, maxAmount: int|null}
     */
    private function bounds(?PproConfig $stored): array
    {
        return ['currency' => self::CURRENCY, 'minAmount' => $stored?->effectiveMin(), 'maxAmount' => $stored?->effectiveMax()];
    }

    /**
     * Empty exactly when {@see PproEligibilityChecker::isEligible()} accepts the order and the widget
     * can be rendered.
     *
     * @return list<array<string, mixed>>
     */
    private function reasons(
        OrderInterface $order,
        PaymentMethodInterface $paymentMethod,
        ?PproConfig $stored,
        bool $hasMerchantToken,
    ): array {
        $verdict = $this->verdict($order, $paymentMethod);
        $blocking = self::blockingReason($order, $paymentMethod, $verdict, $stored, $hasMerchantToken);

        if (null !== $blocking || true === $verdict || null === $stored) {
            return null === $blocking ? [] : [$blocking->toArray()];
        }

        $reasons = $this->limitReasons($stored, $order);

        return [] === $reasons ? [ScalapayIneligibilityReason::METHOD_NOT_ENABLED->toArray()] : $reasons;
    }

    private function verdict(OrderInterface $order, PaymentMethodInterface $paymentMethod): ?bool
    {
        $currencyCode = (string) $order->getCurrencyCode();

        return $paymentMethod->isEnabled() && self::CURRENCY === $currencyCode
            ? $this->eligibilityChecker->isEligible($paymentMethod, $order->getTotal(), $currencyCode, $order->getBillingAddress()?->getCountryCode())
            : false;
    }

    private static function blockingReason(
        OrderInterface $order,
        PaymentMethodInterface $paymentMethod,
        ?bool $verdict,
        ?PproConfig $stored,
        bool $hasMerchantToken,
    ): ?ScalapayIneligibilityReason {
        return match (true) {
            !$paymentMethod->isEnabled() => ScalapayIneligibilityReason::METHOD_NOT_ENABLED,
            self::CURRENCY !== $order->getCurrencyCode() => ScalapayIneligibilityReason::CURRENCY_NOT_SUPPORTED,
            null === $verdict || null === $stored || !$hasMerchantToken => ScalapayIneligibilityReason::WIDGET_UNAVAILABLE,
            default => null,
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function limitReasons(PproConfig $stored, OrderInterface $order): array
    {
        return [
            ...$this->amountReasons($stored, $order->getTotal()),
            ...$this->countryReasons($stored, $order->getBillingAddress()?->getCountryCode()),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function amountReasons(PproConfig $stored, int $amount): array
    {
        $min = $stored->effectiveMin();
        $max = $stored->effectiveMax();
        $reasons = [];

        if (null !== $min && $amount < $min) {
            $reasons[] = ScalapayIneligibilityReason::AMOUNT_BELOW_MINIMUM->toArray(['minAmount' => $min, 'currency' => self::CURRENCY]);
        }

        if (null !== $max && $amount > $max) {
            $reasons[] = ScalapayIneligibilityReason::AMOUNT_ABOVE_MAXIMUM->toArray(['maxAmount' => $max, 'currency' => self::CURRENCY]);
        }

        return $reasons;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function countryReasons(PproConfig $stored, ?string $billingCountryCode): array
    {
        $eligible = [] !== $stored->configuredCountries &&
            (null === $billingCountryCode || $stored->isCountryEligible($billingCountryCode));

        return $eligible ? [] : [ScalapayIneligibilityReason::COUNTRY_NOT_ELIGIBLE->toArray()];
    }
}
