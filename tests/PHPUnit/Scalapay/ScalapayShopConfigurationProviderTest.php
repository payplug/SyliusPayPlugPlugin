<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Scalapay;

use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproEligibilityChecker;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetEnvironment;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetSettings;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Symfony\Component\Clock\MockClock;

final class ScalapayShopConfigurationProviderTest extends TestCase
{
    private const NOW = '2026-11-19T09:00:00+00:00';

    private const QA_PLATFORM = 'https://api-qa.payplug.com';

    private PproEligibilityChecker $eligibilityChecker;

    private ScalapayShopConfigurationProvider $provider;

    protected function setUp(): void
    {
        $this->eligibilityChecker = new PproEligibilityChecker(new NullLogger(), new MockClock(self::NOW));
        $this->provider = new ScalapayShopConfigurationProvider($this->eligibilityChecker, new ScalapayWidgetEnvironment(self::QA_PLATFORM));
    }

    public function testAnEligibleOrderGetsEveryValue(): void
    {
        self::assertSame(
            [
                'merchantToken' => 'TESTTOKEN1',
                'environment' => 'integration',
                'language' => 'fr',
                'widget' => [
                    'product' => ['enabled' => false, 'amountSelector' => null],
                    'cart' => ['enabled' => false, 'amountSelector' => null],
                    'checkout' => ['enabled' => true, 'amountSelector' => '#sylius-shop-checkout-summary-order-total'],
                ],
                'eligibility' => ['eligible' => true, 'reasons' => [], 'currency' => 'EUR', 'minAmount' => 500, 'maxAmount' => 200000],
            ],
            $this->provider->forOrder($this->order(10000, 'FR'), self::paymentMethod(self::config())),
        );
    }

    public function testTheEnvironmentIsExplicitOnProduction(): void
    {
        $provider = new ScalapayShopConfigurationProvider($this->eligibilityChecker, new ScalapayWidgetEnvironment('https://api.payplug.com'));

        self::assertSame('production', $provider->forOrder($this->order(10000), self::paymentMethod(self::config()))['environment']);
    }

    public function testEveryPageIsDisabledUntilTheMerchantTurnsItOn(): void
    {
        $config = self::config();
        unset($config[ScalapayWidgetSettings::CONFIG_KEY]);

        self::assertSame(
            [
                'product' => ['enabled' => false, 'amountSelector' => null],
                'cart' => ['enabled' => false, 'amountSelector' => null],
                'checkout' => ['enabled' => false, 'amountSelector' => null],
            ],
            $this->provider->forOrder($this->order(10000), self::paymentMethod($config))['widget'],
        );
    }

    public function testAnInvalidSelectorIsNotExposed(): void
    {
        $config = self::config([ScalapayWidgetSettings::CONFIG_KEY => ['cart' => ['enabled' => true, 'amount_selector' => '"><script>']]]);

        self::assertSame(
            ['enabled' => true, 'amountSelector' => null],
            $this->provider->forOrder($this->order(10000), self::paymentMethod($config))['widget']['cart'],
        );
    }

    /**
     * @dataProvider unusableTokensProvider
     *
     * @param array<string, mixed> $config
     */
    public function testWithoutAUsableTokenTheWidgetIsUnavailable(array $config): void
    {
        $configuration = $this->provider->forOrder($this->order(10000), self::paymentMethod($config));

        self::assertArrayNotHasKey('merchantToken', $configuration);
        self::assertFalse($configuration['eligibility']['eligible']);
        self::assertSame([['code' => 'scalapay_widget_unavailable']], $configuration['eligibility']['reasons']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unusableTokensProvider(): iterable
    {
        yield 'token fetched in LIVE, gateway in TEST' => [self::config(['live' => false], ['live' => true])];
        yield 'empty token' => [self::config([], ['merchant_token' => ''])];
        yield 'no PayPlug limits stored' => [['live' => false]];
    }

    /**
     * @dataProvider modesProvider
     */
    public function testTheTokenOfTheCurrentModeIsExposed(bool $live): void
    {
        $configuration = $this->provider->forOrder($this->order(10000), self::paymentMethod(self::config(['live' => $live], ['merchant_token' => $live ? 'LIVETOKEN' : 'TESTTOKEN'])));

        self::assertSame($live ? 'LIVETOKEN' : 'TESTTOKEN', $configuration['merchantToken']);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function modesProvider(): iterable
    {
        yield 'TEST' => [false];
        yield 'LIVE' => [true];
    }

    public function testADisabledMethodIsNotEnabled(): void
    {
        $paymentMethod = self::paymentMethod(self::config());
        $paymentMethod->setEnabled(false);

        self::assertSame(
            [['code' => 'scalapay_method_not_enabled']],
            $this->provider->forOrder($this->order(10000), $paymentMethod)['eligibility']['reasons'],
        );
    }

    public function testAMethodPayplugReportsDisabledIsNotEnabled(): void
    {
        self::assertSame(
            [['code' => 'scalapay_method_not_enabled']],
            $this->provider->forOrder($this->order(10000), self::paymentMethod(self::config([], ['enabled' => false])))['eligibility']['reasons'],
        );
    }

    public function testANonEuroOrderIsNotSupported(): void
    {
        self::assertSame(
            [['code' => 'scalapay_currency_not_supported']],
            $this->provider->forOrder($this->order(10000, null, 'USD'), self::paymentMethod(self::config()))['eligibility']['reasons'],
        );
    }

    /**
     * @dataProvider amountsProvider
     *
     * @param list<array<string, mixed>> $reasons
     */
    public function testTheTotalIsComparedToTheEffectiveRange(int $total, array $reasons): void
    {
        $config = self::config([], ['configured_amount' => ['min' => 1000, 'max' => 150000]]);

        $eligibility = $this->provider->forOrder($this->order($total), self::paymentMethod($config))['eligibility'];

        self::assertSame($reasons, $eligibility['reasons']);
        self::assertSame(1000, $eligibility['minAmount']);
        self::assertSame(150000, $eligibility['maxAmount']);
    }

    /**
     * @return iterable<string, array{int, list<array<string, mixed>>}>
     */
    public static function amountsProvider(): iterable
    {
        yield 'one cent below the minimum' => [999, [['code' => 'scalapay_amount_below_minimum', 'minAmount' => 1000, 'currency' => 'EUR']]];
        yield 'exactly the minimum' => [1000, []];
        yield 'exactly the maximum' => [150000, []];
        yield 'one cent above the maximum' => [150001, [['code' => 'scalapay_amount_above_maximum', 'maxAmount' => 150000, 'currency' => 'EUR']]];
    }

    public function testABillingCountryOutsideTheAllowedListIsNotEligible(): void
    {
        self::assertSame(
            [['code' => 'scalapay_country_not_eligible']],
            $this->provider->forOrder($this->order(10000, 'BE'), self::paymentMethod(self::config()))['eligibility']['reasons'],
        );
    }

    public function testNoConfiguredCountryMeansNoCountryIsEligible(): void
    {
        self::assertSame(
            [['code' => 'scalapay_country_not_eligible']],
            $this->provider->forOrder($this->order(10000), self::paymentMethod(self::config([], ['configured_countries' => []])))['eligibility']['reasons'],
        );
    }

    /**
     * @dataProvider parityProvider
     *
     * @param array<string, mixed> $blockOverrides
     */
    public function testTheVerdictMatchesTheEligibilityChecker(
        int $total,
        ?string $billingCountry,
        array $blockOverrides,
    ): void {
        $paymentMethod = self::paymentMethod(self::config([], $blockOverrides));

        self::assertSame(
            true === $this->eligibilityChecker->isEligible($paymentMethod, $total, 'EUR', $billingCountry),
            $this->provider->forOrder($this->order($total, $billingCountry), $paymentMethod)['eligibility']['eligible'],
        );
    }

    /**
     * @return iterable<string, array{int, string|null, array<string, mixed>}>
     */
    public static function parityProvider(): iterable
    {
        yield 'eligible' => [10000, 'FR', []];
        yield 'no billing address yet' => [10000, null, []];
        yield 'below the PayPlug minimum' => [499, 'FR', []];
        yield 'above the PayPlug maximum' => [200001, 'FR', []];
        yield 'above the merchant maximum' => [100001, 'FR', ['configured_amount' => ['min' => null, 'max' => 100000]]];
        yield 'empty range' => [10000, 'FR', ['configured_amount' => ['min' => 150000, 'max' => 2000]]];
        yield 'country not allowed' => [10000, 'BE', []];
        yield 'country not configured' => [10000, 'IT', ['configured_countries' => ['FR']]];
        yield 'no configured country' => [10000, 'FR', ['configured_countries' => []]];
        yield 'disabled at PayPlug' => [10000, 'FR', ['enabled' => false]];
        yield 'disabled at PayPlug, stale flag' => [10000, 'FR', ['enabled' => false, 'refreshed_at' => '2026-11-17T09:00:00+00:00']];
        yield 'disabled and out of range' => [100, 'FR', ['enabled' => false]];
    }

    public function testTheChannelConfigurationCarriesTheBoundsWithoutAVerdict(): void
    {
        self::assertSame(
            [
                'merchantToken' => 'TESTTOKEN1',
                'environment' => 'integration',
                'language' => 'it',
                'widget' => [
                    'product' => ['enabled' => false, 'amountSelector' => null],
                    'cart' => ['enabled' => false, 'amountSelector' => null],
                    'checkout' => ['enabled' => true, 'amountSelector' => '#sylius-shop-checkout-summary-order-total'],
                ],
                'eligibility' => ['currency' => 'EUR', 'minAmount' => 500, 'maxAmount' => 200000],
            ],
            $this->provider->forChannel(self::paymentMethod(self::config()), 'it_IT'),
        );
    }

    public function testTheChannelConfigurationWithoutStoredLimitsHasNoBounds(): void
    {
        $configuration = $this->provider->forChannel(self::paymentMethod(['live' => false]), 'fr_FR');

        self::assertArrayNotHasKey('merchantToken', $configuration);
        self::assertSame(['currency' => 'EUR', 'minAmount' => null, 'maxAmount' => null], $configuration['eligibility']);
    }

    public function testLimitsWithoutCaptureDateAreNotUsed(): void
    {
        $paymentMethod = self::paymentMethod(self::config([], ['refreshed_at' => null]));

        $orderConfiguration = $this->provider->forOrder($this->order(10000), $paymentMethod);

        self::assertSame([['code' => 'scalapay_widget_unavailable']], $orderConfiguration['eligibility']['reasons']);
        self::assertNull($orderConfiguration['eligibility']['minAmount']);
        self::assertSame(
            ['currency' => 'EUR', 'minAmount' => null, 'maxAmount' => null],
            $this->provider->forChannel($paymentMethod, 'fr_FR')['eligibility'],
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function paymentMethod(array $config): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(ScalapayGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setGatewayName(ScalapayGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setConfig($config);

        $paymentMethod = new PaymentMethod();
        $paymentMethod->setCode('scalapay');
        $paymentMethod->setGatewayConfig($gatewayConfig);

        return $paymentMethod;
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $blockOverrides
     *
     * @return array<string, mixed>
     */
    private static function config(array $overrides = [], array $blockOverrides = []): array
    {
        $live = (bool) ($overrides['live'] ?? false);

        return array_merge([
            'live' => $live,
            'payment_method' => array_merge([
                'name' => 'scalapay',
                'enabled' => true,
                'allowed_countries' => ['FR', 'IT'],
                'default_amount' => ['min' => 500, 'max' => 200000],
                'configured_amount' => ['min' => null, 'max' => null],
                'configured_countries' => null,
                'live' => $live,
                'refreshed_at' => self::NOW,
                'merchant_token' => 'TESTTOKEN1',
            ], $blockOverrides),
            ScalapayWidgetSettings::CONFIG_KEY => [
                'checkout' => ['enabled' => true, 'amount_selector' => ScalapayWidgetSettings::DEFAULT_AMOUNT_SELECTORS['checkout']],
            ],
        ], $overrides);
    }

    private function order(
        int $total,
        ?string $billingCountry = null,
        string $currencyCode = 'EUR',
    ): OrderInterface&MockObject {
        $address = null;
        if (null !== $billingCountry) {
            $address = new Address();
            $address->setCountryCode($billingCountry);
        }

        $order = $this->createMock(OrderInterface::class);
        $order->method('getTotal')->willReturn($total);
        $order->method('getCurrencyCode')->willReturn($currencyCode);
        $order->method('getLocaleCode')->willReturn('fr_FR');
        $order->method('getBillingAddress')->willReturn($address);

        return $order;
    }
}
