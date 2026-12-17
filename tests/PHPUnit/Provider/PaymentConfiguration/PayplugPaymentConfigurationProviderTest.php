<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Provider\PaymentConfiguration;

use Payplug\Exception\ConnectionException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproEligibilityChecker;
use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PayplugPaymentConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetEnvironment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class PayplugPaymentConfigurationProviderTest extends TestCase
{
    private const HOSTED_FIELDS_SDK_URL = 'https://sdk.example.test/hosted-fields.min.js';

    private const INTEGRATED_PAYMENT_SDK_URL = 'https://sdk.example.test/integrated-payment.js';

    private const INTEGRATED_PAYMENT_DOMAIN = 'https://secure.example.test';

    private GatewayAccountResolverInterface&MockObject $accountResolver;

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->accountResolver = $this->createMock(GatewayAccountResolverInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    // -------------------------------------------------------------------------
    // supports()
    // -------------------------------------------------------------------------

    /**
     * @dataProvider supportedFactoriesProvider
     */
    public function testSupports_trueForEachPayplugFactory(string $factoryName): void
    {
        self::assertTrue($this->provider()->supports($this->paymentMethod($factoryName)));
    }

    /**
     * @dataProvider nonPayplugFactoriesProvider
     */
    public function testSupports_falseForANonPayplugFactory(string $factoryName): void
    {
        self::assertFalse($this->provider()->supports($this->paymentMethod($factoryName)));
    }

    public function testSupports_falseWhenThePaymentMethodHasNoGatewayConfig(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn(null);

        self::assertFalse($this->provider()->supports($paymentMethod));
    }

    // -------------------------------------------------------------------------
    // provideConfiguration(): payplug factory, 3 display modes
    // -------------------------------------------------------------------------

    public function testProvide_redirectedMode(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->expects(self::never())->method('companyId');

        self::assertSame(
            ['gatewayType' => 'payplug', 'testMode' => true, 'hostedFieldsMode' => 'redirected'],
            $this->provider()->provideConfiguration($this->payment('payplug', [])),
        );
    }

    public function testProvide_hostedFieldsMode(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->method('companyId')->willReturn('cmp_abc123');

        self::assertSame(
            [
                'gatewayType' => 'payplug',
                'testMode' => true,
                'hostedFieldsMode' => 'hosted_fields',
                'companyId' => 'cmp_abc123',
                'sdkUrl' => self::HOSTED_FIELDS_SDK_URL,
            ],
            $this->provider()->provideConfiguration($this->payment('payplug', [
                PayPlugGatewayFactory::HOSTED_FIELDS => true,
                PayPlugGatewayFactory::HF_IDENTIFIER => 'SENTINEL_HF_IDENTIFIER',
            ])),
        );
    }

    public function testProvide_hostedFieldsMode_neverExposesTheAccountIdentifier(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->method('companyId')->willReturn('cmp_abc123');

        $configuration = $this->provider()->provideConfiguration($this->payment('payplug', [
            PayPlugGatewayFactory::HOSTED_FIELDS => true,
            PayPlugGatewayFactory::HF_IDENTIFIER => 'SENTINEL_HF_IDENTIFIER',
        ]));

        self::assertStringNotContainsString('SENTINEL_HF_IDENTIFIER', json_encode($configuration, \JSON_THROW_ON_ERROR));
    }

    public function testProvide_integratedPaymentMode_withoutSecuredDomain(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(false);
        $this->accountResolver->expects(self::never())->method('companyId');

        self::assertSame(
            [
                'gatewayType' => 'payplug',
                'testMode' => false,
                'hostedFieldsMode' => 'integrated_payment',
                'sdkUrl' => self::INTEGRATED_PAYMENT_SDK_URL,
            ],
            $this->provider()->provideConfiguration($this->payment('payplug', [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true])),
        );
    }

    public function testProvide_integratedPaymentMode_withSecuredDomain(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(false);

        self::assertSame(
            [
                'gatewayType' => 'payplug',
                'testMode' => false,
                'hostedFieldsMode' => 'integrated_payment',
                'sdkUrl' => self::INTEGRATED_PAYMENT_SDK_URL,
                'securedDomain' => self::INTEGRATED_PAYMENT_DOMAIN,
            ],
            $this->provider(self::INTEGRATED_PAYMENT_DOMAIN)->provideConfiguration(
                $this->payment('payplug', [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]),
            ),
        );
    }

    public function testProvide_securedDomainIsNeverSentOutsideIntegratedPayment(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(false);
        $this->accountResolver->method('companyId')->willReturn('cmp_abc123');
        $provider = $this->provider(self::INTEGRATED_PAYMENT_DOMAIN);

        self::assertArrayNotHasKey('securedDomain', $provider->provideConfiguration($this->payment('payplug', [])));
        self::assertArrayNotHasKey('securedDomain', $provider->provideConfiguration(
            $this->payment('payplug', [PayPlugGatewayFactory::HOSTED_FIELDS => true, PayPlugGatewayFactory::HF_IDENTIFIER => 'hf']),
        ));
    }

    public function testProvide_testModeFalseWhenLive(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(false);

        self::assertFalse($this->provider()->provideConfiguration($this->payment('payplug', []))['testMode']);
    }

    // -------------------------------------------------------------------------
    // provideConfiguration(): Oney and the other factories
    // -------------------------------------------------------------------------

    public function testProvide_oneyIncludesLimitsForThePaymentCurrency(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->expects(self::once())->method('oneyLimits')
            ->with(self::isInstanceOf(PaymentMethodInterface::class), 'EUR')
            ->willReturn(['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000]);

        self::assertSame(
            [
                'gatewayType' => 'payplug_oney',
                'testMode' => true,
                'oneyLimits' => ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000],
            ],
            $this->provider()->provideConfiguration($this->payment('payplug_oney', [], 'EUR')),
        );
    }

    public function testProvide_oneyOmitsLimitsWhenCurrencyHasNone(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->method('oneyLimits')->willReturn(null);

        self::assertSame(
            ['gatewayType' => 'payplug_oney', 'testMode' => true],
            $this->provider()->provideConfiguration($this->payment('payplug_oney', [], 'USD')),
        );
    }

    public function testProvide_oneyOmitsLimitsWhenThePaymentHasNoCurrency(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->expects(self::never())->method('oneyLimits');

        self::assertSame(
            ['gatewayType' => 'payplug_oney', 'testMode' => true],
            $this->provider()->provideConfiguration($this->payment('payplug_oney', [], null)),
        );
    }

    /**
     * @dataProvider otherFactoriesProvider
     */
    public function testProvide_otherFactoriesReturnOnlyTypeAndTestMode(string $factoryName): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(false);
        $this->accountResolver->expects(self::never())->method('companyId');
        $this->accountResolver->expects(self::never())->method('oneyLimits');

        self::assertSame(
            ['gatewayType' => $factoryName, 'testMode' => false],
            $this->provider()->provideConfiguration($this->payment($factoryName, [
                PayPlugGatewayFactory::HOSTED_FIELDS => true,
                PayPlugGatewayFactory::INTEGRATED_PAYMENT => true,
            ])),
        );
    }

    public function testProvide_emptyForAPaymentWithoutMethod(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn(null);
        $this->accountResolver->expects(self::never())->method('isTestMode');

        self::assertSame([], $this->provider()->provideConfiguration($payment));
    }

    public function testProvide_emptyForAnUnsupportedFactory(): void
    {
        $this->accountResolver->expects(self::never())->method('isTestMode');

        self::assertSame([], $this->provider()->provideConfiguration($this->payment('payplug_unknown', [])));
    }

    // -------------------------------------------------------------------------
    // provideConfiguration(): Scalapay
    // -------------------------------------------------------------------------

    public function testProvide_scalapayReturnsTheWidgetConfigurationOfTheOrder(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->expects(self::never())->method('companyId');
        $this->accountResolver->expects(self::never())->method('oneyLimits');
        $order = $this->createMock(OrderInterface::class);
        $order->method('getTotal')->willReturn(10000);
        $order->method('getCurrencyCode')->willReturn('EUR');
        $order->method('getLocaleCode')->willReturn('it_IT');
        $payment = $this->payment('payplug_scalapay', [
            'live' => false,
            'payment_method' => [
                'enabled' => true,
                'default_amount' => ['min' => 500, 'max' => 200000],
                'live' => false,
                'refreshed_at' => '2026-11-19T09:00:00+00:00',
                'merchant_token' => 'TESTTOKEN1',
            ],
        ]);
        $payment->method('getOrder')->willReturn($order);

        self::assertSame(
            [
                'gatewayType' => 'payplug_scalapay',
                'testMode' => true,
                'merchantToken' => 'TESTTOKEN1',
                'environment' => 'integration',
                'language' => 'it',
                'widget' => [
                    'product' => ['enabled' => false, 'amountSelector' => null],
                    'cart' => ['enabled' => false, 'amountSelector' => null],
                    'checkout' => ['enabled' => false, 'amountSelector' => null],
                ],
                'eligibility' => ['eligible' => true, 'reasons' => [], 'currency' => 'EUR', 'minAmount' => 500, 'maxAmount' => 200000],
            ],
            $this->provider()->provideConfiguration($payment),
        );
    }

    public function testProvide_scalapayWithoutOrderReturnsOnlyTypeAndTestMode(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(false);

        self::assertSame(
            ['gatewayType' => 'payplug_scalapay', 'testMode' => false],
            $this->provider()->provideConfiguration($this->payment('payplug_scalapay', [])),
        );
    }

    // -------------------------------------------------------------------------
    // provideConfiguration(): account failures
    // -------------------------------------------------------------------------

    /**
     * @dataProvider accountFailuresProvider
     */
    public function testProvide_throwsServiceUnavailableWhenTheAccountCannotBeRead(\Throwable $failure): void
    {
        $this->accountResolver->method('isTestMode')->willThrowException($failure);

        try {
            $this->provider()->provideConfiguration($this->payment('payplug', []));
            self::fail('A ServiceUnavailableHttpException was expected.');
        } catch (ServiceUnavailableHttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertSame($failure, $exception->getPrevious());
            self::assertStringNotContainsString('client_secret', $exception->getMessage());
        }
    }

    public function testProvide_throwsServiceUnavailableWhenCompanyIdIsEmptyInHostedFieldsMode(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->method('companyId')->willReturn('');
        $this->logger->expects(self::once())->method('warning');

        $this->expectException(ServiceUnavailableHttpException::class);

        $this->provider()->provideConfiguration($this->payment('payplug', [
            PayPlugGatewayFactory::HOSTED_FIELDS => true,
            PayPlugGatewayFactory::HF_IDENTIFIER => 'hf-account-42',
        ]));
    }

    public function testProvide_throwsServiceUnavailableWhenOneyLimitsCannotBeRead(): void
    {
        $this->accountResolver->method('isTestMode')->willReturn(true);
        $this->accountResolver->method('oneyLimits')->willThrowException(new GatewayAccountUnavailableException('empty account'));

        $this->expectException(ServiceUnavailableHttpException::class);

        $this->provider()->provideConfiguration($this->payment('payplug_oney', [], 'EUR'));
    }

    public function testProvide_logsAWarningWithoutSecrets(): void
    {
        $this->accountResolver->method('isTestMode')->willThrowException(
            new GatewayConfigurationException('Unable to connect to PayPlug API. Please check your credentials in the PayPlug plugin configuration.'),
        );
        $loggedContext = null;
        $loggedMessage = null;
        $this->logger->expects(self::once())->method('warning')
            ->willReturnCallback(static function (string $message, array $context) use (&$loggedMessage, &$loggedContext): void {
                $loggedMessage = $message;
                $loggedContext = $context;
            });

        try {
            $this->provider()->provideConfiguration($this->payment('payplug', [
                'test_client' => ['client_id' => 'client-id-value', 'client_secret' => 'secret-value'],
                'live_client' => ['client_id' => 'client-id-value', 'client_secret' => 'secret-value'],
            ], 'EUR', 'payplug_card'));
        } catch (ServiceUnavailableHttpException) {
        }

        self::assertSame('PayPlug payment configuration unavailable', $loggedMessage);
        self::assertSame(
            ['factory' => 'payplug', 'payment_method' => 'payplug_card', 'reason' => GatewayConfigurationException::class],
            $loggedContext,
        );
        $logged = json_encode([$loggedMessage, $loggedContext], \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret-value', $logged);
        self::assertStringNotContainsString('client-id-value', $logged);
    }

    public function testProvide_doesNotCatchUnrelatedExceptions(): void
    {
        $this->accountResolver->method('isTestMode')->willThrowException(new \LogicException('unrelated'));
        $this->logger->expects(self::never())->method('warning');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('unrelated');

        $this->provider()->provideConfiguration($this->payment('payplug', []));
    }

    // -------------------------------------------------------------------------
    // Data providers and helpers
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function supportedFactoriesProvider(): iterable
    {
        foreach (['payplug', 'payplug_oney', 'payplug_bancontact', 'payplug_apple_pay', 'payplug_american_express', 'payplug_wero', 'payplug_scalapay'] as $factoryName) {
            yield $factoryName => [$factoryName];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPayplugFactoriesProvider(): iterable
    {
        yield 'offline' => ['offline'];
        yield 'stripe_checkout' => ['stripe_checkout'];
        yield 'payplug prefix only' => ['payplug_unknown'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherFactoriesProvider(): iterable
    {
        foreach (['payplug_bancontact', 'payplug_apple_pay', 'payplug_american_express', 'payplug_wero'] as $factoryName) {
            yield $factoryName => [$factoryName];
        }
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function accountFailuresProvider(): iterable
    {
        yield 'gateway not connected' => [new GatewayConfigurationException('No client config found for payplug.')];
        yield 'empty account' => [new GatewayAccountUnavailableException('PayPlug returned an empty account.')];
        yield 'PayPlug API unreachable' => [new ConnectionException('Connection timed out')];
    }

    private function provider(string $integratedPaymentDomain = ''): PayplugPaymentConfigurationProvider
    {
        return new PayplugPaymentConfigurationProvider(
            $this->accountResolver,
            self::HOSTED_FIELDS_SDK_URL,
            self::INTEGRATED_PAYMENT_SDK_URL,
            $integratedPaymentDomain,
            $this->logger,
            new ScalapayShopConfigurationProvider(
                new PproEligibilityChecker(new NullLogger(), new MockClock('2026-11-19T09:00:00+00:00')),
                new ScalapayWidgetEnvironment('https://api-qa.payplug.com'),
            ),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function paymentMethod(
        string $factoryName,
        array $config = [],
        string $code = 'method_code',
    ): PaymentMethodInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn($config);
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getCode')->willReturn($code);
        $paymentMethod->method('isEnabled')->willReturn(true);

        return $paymentMethod;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function payment(
        string $factoryName,
        array $config,
        ?string $currencyCode = 'EUR',
        string $methodCode = 'method_code',
    ): PaymentInterface&MockObject
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($this->paymentMethod($factoryName, $config, $methodCode));
        $payment->method('getCurrencyCode')->willReturn($currencyCode);

        return $payment;
    }
}
