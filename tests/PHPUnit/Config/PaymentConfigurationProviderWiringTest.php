<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Ppro\PproEligibilityChecker;
use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PayplugPaymentConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetEnvironment;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Bundle\ApiBundle\Provider\CompositePaymentConfigurationProvider;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\Clock\MockClock;

final class PaymentConfigurationProviderWiringTest extends TestCase
{
    public function testCompositeReturnsEmptyArrayForANonPayplugMethod(): void
    {
        $accountResolver = $this->createMock(GatewayAccountResolverInterface::class);
        $accountResolver->expects(self::never())->method('isTestMode');

        self::assertSame([], $this->composite($accountResolver)->provide($this->payment('offline')));
    }

    public function testCompositeReturnsEmptyArrayForAPaymentMethodWithoutGateway(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn(null);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($paymentMethod);

        self::assertSame([], $this->composite($this->createMock(GatewayAccountResolverInterface::class))->provide($payment));
    }

    public function testCompositeDelegatesScalapayToTheProvider(): void
    {
        $accountResolver = $this->createMock(GatewayAccountResolverInterface::class);
        $accountResolver->method('isTestMode')->willReturn(true);

        self::assertSame(
            ['gatewayType' => 'payplug_scalapay', 'testMode' => true],
            $this->composite($accountResolver)->provide($this->payment('payplug_scalapay')),
        );
    }

    public function testCompositeDelegatesToTheProviderForAPayplugMethod(): void
    {
        $accountResolver = $this->createMock(GatewayAccountResolverInterface::class);
        $accountResolver->method('isTestMode')->willReturn(true);

        self::assertSame(
            ['gatewayType' => 'payplug_bancontact', 'testMode' => true],
            $this->composite($accountResolver)->provide($this->payment('payplug_bancontact')),
        );
    }

    private function composite(GatewayAccountResolverInterface $accountResolver): CompositePaymentConfigurationProvider
    {
        return new CompositePaymentConfigurationProvider([
            new PayplugPaymentConfigurationProvider(
                $accountResolver,
                'https://hf.example.test',
                'https://ip.example.test',
                '',
                new NullLogger(),
                new ScalapayShopConfigurationProvider(
                    new PproEligibilityChecker(new NullLogger(), new MockClock()),
                    new ScalapayWidgetEnvironment('https://api.payplug.com'),
                ),
            ),
        ]);
    }

    private function payment(string $factoryName): PaymentInterface
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn([]);
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($paymentMethod);
        $payment->method('getCurrencyCode')->willReturn('EUR');

        return $payment;
    }
}
