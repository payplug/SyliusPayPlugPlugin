<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Gateway\Validator\Constraints;

use Payplug\Exception\UnauthorizedException;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\IsOneyEnabled;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\IsOneyEnabledValidator;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class IsOneyEnabledValidatorTest extends ConstraintValidatorTestCase
{
    private PayPlugApiClientFactoryInterface&MockObject $apiClientFactory;

    protected function createValidator(): IsOneyEnabledValidator
    {
        $this->apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);

        return new IsOneyEnabledValidator($this->apiClientFactory);
    }

    /**
     * @dataProvider authenticationFailureProvider
     */
    public function testValidate_whenAuthenticationFails_raisesTheOneyViolation(\Throwable $failure): void
    {
        $this->apiClientFactory->method('createForPaymentMethod')->willThrowException($failure);

        $constraint = new IsOneyEnabled();
        $this->validator->validate($this->buildPaymentMethod(OneyGatewayFactory::FACTORY_NAME), $constraint);

        $this->buildViolation($constraint->message)->assertRaised();
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function authenticationFailureProvider(): iterable
    {
        yield 'unauthorized' => [new UnauthorizedException('Unauthorized', '', 401)];
        yield 'no credentials' => [new GatewayConfigurationException('No client credentials')];
    }

    public function testValidate_disabledMethod_neverCallsTheApi(): void
    {
        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->validator->validate($this->buildPaymentMethod(OneyGatewayFactory::FACTORY_NAME, false), new IsOneyEnabled());

        $this->assertNoViolation();
    }

    public function testValidate_otherFactory_neverCallsTheApi(): void
    {
        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->validator->validate($this->buildPaymentMethod(WeroGatewayFactory::FACTORY_NAME), new IsOneyEnabled());

        $this->assertNoViolation();
    }

    private function buildPaymentMethod(string $factoryName, bool $enabled = true): PaymentMethodInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('isEnabled')->willReturn($enabled);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        return $paymentMethod;
    }
}
