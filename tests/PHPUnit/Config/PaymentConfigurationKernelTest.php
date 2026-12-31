<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PayplugPaymentConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolver;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use PayPlug\SyliusPayPlugPlugin\Twig\PayPlugExtension;
use Sylius\Bundle\ApiBundle\Provider\CompositePaymentConfigurationProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface as BasePaymentMethodInterface;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Boots tests/TestApplication: no database access, the PayPlug account lookup is replaced by an
 * in-memory resolver.
 */
final class PaymentConfigurationKernelTest extends KernelTestCase
{
    private const ENV_VARS = ['PAYPLUG_INTEGRATED_PAYMENT_SDK_URL', 'PAYPLUG_INTEGRATED_PAYMENT_DOMAIN'];

    /** @var array<string, array{server: mixed, env: mixed, getenv: string|false, inServer: bool, inEnv: bool}> */
    private array $savedEnvVars = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ENV_VARS as $name) {
            $this->savedEnvVars[$name] = [
                'server' => $_SERVER[$name] ?? null,
                'env' => $_ENV[$name] ?? null,
                'getenv' => getenv($name),
                'inServer' => \array_key_exists($name, $_SERVER),
                'inEnv' => \array_key_exists($name, $_ENV),
            ];
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->savedEnvVars as $name => $saved) {
            unset($_SERVER[$name], $_ENV[$name]);
            if ($saved['inServer']) {
                $_SERVER[$name] = $saved['server'];
            }
            if ($saved['inEnv']) {
                $_ENV[$name] = $saved['env'];
            }
            putenv(false === $saved['getenv'] ? $name : $name . '=' . $saved['getenv']);
        }
    }

    public function testTheCompiledProviderIsTaggedAsAnApiPaymentMethodHandlerWithThePayplugLogger(): void
    {
        self::bootKernel(['debug' => true]);

        $dumpFile = self::getContainer()->getParameter('debug.container.dump');
        self::assertIsString($dumpFile);
        $dump = simplexml_load_file($dumpFile);
        self::assertNotFalse($dump);
        $dump->registerXPathNamespace('c', 'http://symfony.com/schema/dic/services');

        $services = $dump->xpath(sprintf('//c:services/c:service[@id="%s"]', PayplugPaymentConfigurationProvider::class));
        self::assertIsArray($services);
        self::assertCount(1, $services);
        $service = $services[0];
        $service->registerXPathNamespace('c', 'http://symfony.com/schema/dic/services');

        self::assertCount(1, $service->xpath('c:tag[@name="sylius.api.payment_method_handler"]') ?: []);
        self::assertCount(1, $service->xpath('c:argument[@type="service"][@id="monolog.logger.payplug"]') ?: []);
    }

    public function testTheNativeCompositeReturnsTheIntegratedPaymentConfigurationWithProductionDefaults(): void
    {
        self::bootKernel();
        $this->replaceAccountResolver(isLive: false, companyId: '');

        self::assertSame(
            [
                'gatewayType' => 'payplug',
                'testMode' => true,
                'hostedFieldsMode' => 'integrated_payment',
                'sdkUrl' => 'https://cdn.payplug.com/js/integrated-payment/v1/index.js',
            ],
            $this->composite()->provide($this->payment('payplug', [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true])),
        );
        self::assertSame('https://cdn.payplug.com/js/integrated-payment/v1/index.js', $this->twigExtension()->integratedPaymentSdkUrl());
    }

    public function testTheIntegratedPaymentLibraryAndDomainFollowTheEnvironment(): void
    {
        $_SERVER['PAYPLUG_INTEGRATED_PAYMENT_SDK_URL'] = 'https://cdn.staging.example.test/integrated-payment.js';
        $_SERVER['PAYPLUG_INTEGRATED_PAYMENT_DOMAIN'] = 'secure.staging.example.test';
        self::bootKernel();
        $this->replaceAccountResolver(isLive: true, companyId: '');

        self::assertSame(
            [
                'gatewayType' => 'payplug',
                'testMode' => false,
                'hostedFieldsMode' => 'integrated_payment',
                'sdkUrl' => 'https://cdn.staging.example.test/integrated-payment.js',
                'securedDomain' => 'secure.staging.example.test',
            ],
            $this->composite()->provide($this->payment('payplug', [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true])),
        );
        self::assertSame('https://cdn.staging.example.test/integrated-payment.js', $this->twigExtension()->integratedPaymentSdkUrl());
    }

    public function testTheNativeCompositeReturnsTheHostedFieldsConfiguration(): void
    {
        self::bootKernel();
        $this->replaceAccountResolver(isLive: false, companyId: 'cmp_abc123');

        self::assertSame(
            [
                'gatewayType' => 'payplug',
                'testMode' => true,
                'hostedFieldsMode' => 'hosted_fields',
                'companyId' => 'cmp_abc123',
                'sdkUrl' => 'https://js.dalenys.com/hosted-fields/v2.2.0/hosted-fields.min.js',
            ],
            $this->composite()->provide($this->payment('payplug', [
                PayPlugGatewayFactory::HOSTED_FIELDS => true,
                PayPlugGatewayFactory::HF_IDENTIFIER => 'SENTINEL_HF_IDENTIFIER',
            ])),
        );
    }

    public function testTheNativeCompositeReturnsNothingForANonPayplugMethod(): void
    {
        self::bootKernel();
        $this->replaceAccountResolver(isLive: false, companyId: '');

        self::assertSame([], $this->composite()->provide($this->payment('offline', [])));
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    private function replaceAccountResolver(bool $isLive, string $companyId): void
    {
        self::getContainer()->set(GatewayAccountResolver::class, new class($isLive, $companyId) implements GatewayAccountResolverInterface, ResetInterface {
            public function __construct(
                private bool $isLive,
                private string $companyId,
            ) {
            }

            public function isTestMode(BasePaymentMethodInterface $paymentMethod): bool
            {
                return !$this->isLive;
            }

            public function companyId(BasePaymentMethodInterface $paymentMethod): string
            {
                return $this->companyId;
            }

            public function oneyLimits(BasePaymentMethodInterface $paymentMethod, string $currencyCode): ?array
            {
                return null;
            }

            public function oneyPermission(BasePaymentMethodInterface $paymentMethod): bool
            {
                return false;
            }

            public function oneyAllowedCountries(BasePaymentMethodInterface $paymentMethod): ?array
            {
                return null;
            }

            public function reset(): void
            {
            }
        });
    }

    private function composite(): CompositePaymentConfigurationProviderInterface
    {
        $composite = self::getContainer()->get('sylius_api.provider.payment_configuration');
        self::assertInstanceOf(CompositePaymentConfigurationProviderInterface::class, $composite);

        return $composite;
    }

    private function twigExtension(): PayPlugExtension
    {
        $extension = self::getContainer()->get(PayPlugExtension::class);
        self::assertInstanceOf(PayPlugExtension::class, $extension);

        return $extension;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function payment(string $factoryName, array $config): PaymentInterface
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn($config);
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getCode')->willReturn($factoryName);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($paymentMethod);
        $payment->method('getCurrencyCode')->willReturn('EUR');

        return $payment;
    }
}
