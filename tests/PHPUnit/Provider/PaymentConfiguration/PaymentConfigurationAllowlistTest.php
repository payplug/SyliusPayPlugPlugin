<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Provider\PaymentConfiguration;

use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PaymentConfigurationKeys;
use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PayplugPaymentConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolver;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;

/**
 * Runs the provider against the real account resolver with secrets planted in every gateway config
 * key and extra account fields, so that only the documented keys, and none of the secrets, reach
 * the Shop API response.
 */
final class PaymentConfigurationAllowlistTest extends TestCase
{
    private const SENTINELS = [
        'SENTINEL_CLIENT_SECRET',
        'SENTINEL_CLIENT_ID',
        'SENTINEL_TEST_SECRET',
        'SENTINEL_HF_IDENTIFIER',
        'SENTINEL_SUBMERCHANT',
        'SENTINEL_TOKEN',
        'SENTINEL_ACCOUNT_EMAIL',
        'SENTINEL_ACCOUNT_ID',
        'SENTINEL_PERMISSION',
    ];

    /**
     * @dataProvider factoriesAndModesProvider
     *
     * @param array<string, mixed> $displayModeConfig
     * @param list<string>         $expectedKeys
     */
    public function testOnlyAllowlistedKeysAndNoSecretReachTheResponse(
        string $factoryName,
        array $displayModeConfig,
        array $expectedKeys,
    ): void
    {
        $configuration = $this->provide($factoryName, $displayModeConfig);

        self::assertSame([], array_diff(array_keys($configuration), PaymentConfigurationKeys::ALLOWED));
        self::assertSame($expectedKeys, array_keys($configuration));

        $json = json_encode($configuration, \JSON_THROW_ON_ERROR);
        foreach (self::SENTINELS as $sentinel) {
            self::assertStringNotContainsString($sentinel, $json);
        }
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function factoriesAndModesProvider(): iterable
    {
        yield 'payplug redirected' => ['payplug', [], ['gatewayType', 'testMode', 'hostedFieldsMode']];
        yield 'payplug hosted fields' => [
            'payplug',
            [PayPlugGatewayFactory::HOSTED_FIELDS => true],
            ['gatewayType', 'testMode', 'hostedFieldsMode', 'companyId', 'sdkUrl'],
        ];
        yield 'payplug integrated payment' => [
            'payplug',
            [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true],
            ['gatewayType', 'testMode', 'hostedFieldsMode', 'sdkUrl', 'securedDomain'],
        ];
        yield 'oney' => ['payplug_oney', [], ['gatewayType', 'testMode', 'oneyLimits']];
        foreach (['payplug_bancontact', 'payplug_apple_pay', 'payplug_american_express', 'payplug_wero'] as $factoryName) {
            yield $factoryName => [$factoryName, [], ['gatewayType', 'testMode']];
        }
    }

    /**
     * @param array<string, mixed> $displayModeConfig
     *
     * @return array<string, mixed>
     */
    private function provide(string $factoryName, array $displayModeConfig): array
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn($displayModeConfig + [
            'live_client' => ['client_id' => 'SENTINEL_CLIENT_ID', 'client_secret' => 'SENTINEL_CLIENT_SECRET'],
            'test_client' => ['client_id' => 'SENTINEL_CLIENT_ID', 'client_secret' => 'SENTINEL_TEST_SECRET'],
            'client_secret' => 'SENTINEL_CLIENT_SECRET',
            'access_token' => 'SENTINEL_TOKEN',
            'secretKey' => 'SENTINEL_TOKEN',
            PayPlugGatewayFactory::HF_IDENTIFIER => 'SENTINEL_HF_IDENTIFIER',
            'hfSubMerchantId' => 'SENTINEL_SUBMERCHANT',
            PayPlugGatewayFactory::ONE_CLICK => true,
            PayPlugGatewayFactory::DEFERRED_CAPTURE => true,
            'live' => true,
        ]);
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getCode')->willReturn('method_code');

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($paymentMethod);
        $payment->method('getCurrencyCode')->willReturn('EUR');

        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::once())->method('getAccount')->willReturn([
            'id' => 'SENTINEL_ACCOUNT_ID',
            'email' => 'SENTINEL_ACCOUNT_EMAIL',
            'is_live' => false,
            'company_ref' => 'cmp_abc123',
            'permissions' => ['SENTINEL_PERMISSION' => true],
            'configuration' => [
                'oney' => [
                    'min_amounts' => ['EUR' => 10000],
                    'max_amounts' => ['EUR' => 300000],
                    'allowed_countries' => ['FR'],
                ],
            ],
        ]);
        $apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $apiClientFactory->expects(self::once())->method('createForPaymentMethod')->willReturn($apiClient);

        $provider = new PayplugPaymentConfigurationProvider(
            new GatewayAccountResolver($apiClientFactory),
            'https://sdk.example.test/hosted-fields.min.js',
            'https://sdk.example.test/integrated-payment.js',
            'https://secure.example.test',
            new NullLogger(),
        );

        return $provider->provideConfiguration($payment);
    }
}
