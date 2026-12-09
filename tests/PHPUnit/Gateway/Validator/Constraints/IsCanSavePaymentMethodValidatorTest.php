<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Gateway\Validator\Constraints;

use Doctrine\Common\Collections\ArrayCollection;
use Payplug\Exception\UnauthorizedException;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Gateway\AmericanExpressGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\IsCanSavePaymentMethod;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\IsCanSavePaymentMethodValidator;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PHPUnit\Framework\MockObject\MockObject;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * `payplug` and `payplug_oney` are skip-listed: they process card payments
 * directly (or, for Oney, have their own dedicated constraint) and are not alternative payment
 * methods requiring their own per-account enablement flag from the real PayPlug account. Every
 * other factory goes through the real `getAccount()`-backed enablement/live-mode check.
 */
final class IsCanSavePaymentMethodValidatorTest extends ConstraintValidatorTestCase
{
    private PayPlugApiClientFactoryInterface&MockObject $apiClientFactory;

    protected function createValidator(): IsCanSavePaymentMethodValidator
    {
        $this->apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);

        return new IsCanSavePaymentMethodValidator($this->apiClientFactory);
    }

    /**
     * @dataProvider skipListedFactoryProvider
     */
    public function testValidate_skipListedFactory_noViolationAndAccountNeverInspected(string $factoryName): void
    {
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::never())->method('getAccount');

        $this->apiClientFactory
            ->expects(self::once())
            ->method('createForPaymentMethod')
            ->willReturn($apiClient)
        ;

        $this->validator->validate($this->buildPaymentMethod($factoryName), new IsCanSavePaymentMethod());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function skipListedFactoryProvider(): iterable
    {
        yield 'payplug' => [PayPlugGatewayFactory::FACTORY_NAME];
        yield 'payplug_oney' => [OneyGatewayFactory::FACTORY_NAME];
    }

    public function testValidate_nonSkipListedFactory_notEnabledOnAccount_raisesNoAccessViolation(): void
    {
        $apiClient = $this->mockApiClientWithAccount([
            'is_live' => true,
            'payment_methods' => [
                'scalapay' => ['enabled' => false],
            ],
        ]);
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $constraint = new IsCanSavePaymentMethod();
        $this->validator->validate($this->buildPaymentMethod(ScalapayGatewayFactory::FACTORY_NAME), $constraint);

        $this->buildViolation(sprintf($constraint->noAccessMessage, ScalapayGatewayFactory::FACTORY_NAME))
            ->assertRaised()
        ;
    }

    public function testValidate_nonSkipListedFactory_enabledButNotLive_raisesNoTestKeyViolation(): void
    {
        $apiClient = $this->mockApiClientWithAccount([
            'is_live' => false,
            'payment_methods' => [
                'scalapay' => ['enabled' => true],
            ],
        ]);
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $constraint = new IsCanSavePaymentMethod();
        $this->validator->validate($this->buildPaymentMethod(ScalapayGatewayFactory::FACTORY_NAME), $constraint);

        $this->buildViolation(sprintf($constraint->noTestKeyMessage, ScalapayGatewayFactory::FACTORY_NAME))
            ->assertRaised()
        ;
    }

    public function testValidate_nonSkipListedFactory_enabledAndLive_noViolation(): void
    {
        $apiClient = $this->mockApiClientWithAccount([
            'is_live' => true,
            'payment_methods' => [
                'scalapay' => ['enabled' => true],
            ],
        ]);
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $this->validator->validate($this->buildPaymentMethod(ScalapayGatewayFactory::FACTORY_NAME), new IsCanSavePaymentMethod());

        $this->assertNoViolation();
    }

    /**
     * The API client is built before the skip list is read, so a failed authentication is
     * reported for every factory, the card one included.
     *
     * @dataProvider authenticationFailureProvider
     */
    public function testValidate_whenAuthenticationFails_raisesNoAccessViolation(
        string $factoryName,
        \Throwable $failure,
    ): void
    {
        $this->apiClientFactory->method('createForPaymentMethod')->willThrowException($failure);

        $constraint = new IsCanSavePaymentMethod();
        $this->validator->validate($this->buildPaymentMethod($factoryName), $constraint);

        $this->buildViolation(sprintf($constraint->noAccessMessage, $factoryName))
            ->assertRaised()
        ;
    }

    /**
     * @return iterable<string, array{string, \Throwable}>
     */
    public static function authenticationFailureProvider(): iterable
    {
        foreach ([
            PayPlugGatewayFactory::FACTORY_NAME,
            BancontactGatewayFactory::FACTORY_NAME,
            ApplePayGatewayFactory::FACTORY_NAME,
            AmericanExpressGatewayFactory::FACTORY_NAME,
            ScalapayGatewayFactory::FACTORY_NAME,
            WeroGatewayFactory::FACTORY_NAME,
        ] as $factoryName) {
            yield $factoryName . ' unauthorized' => [$factoryName, new UnauthorizedException('Unauthorized', '', 401)];
            yield $factoryName . ' no credentials' => [$factoryName, new GatewayConfigurationException('No client credentials')];
        }
    }

    public function testValidate_whenTheGatewayConfigIsMissing_noViolation(): void
    {
        $this->apiClientFactory->method('createForPaymentMethod')->willThrowException(new \LogicException('No gateway config'));

        $this->validator->validate($this->buildPaymentMethod(WeroGatewayFactory::FACTORY_NAME), new IsCanSavePaymentMethod());

        $this->assertNoViolation();
    }

    public function testValidate_disabledMethod_neverCallsTheApi(): void
    {
        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->validator->validate($this->buildPaymentMethod(WeroGatewayFactory::FACTORY_NAME, false), new IsCanSavePaymentMethod());

        $this->assertNoViolation();
    }

    private function mockApiClientWithAccount(array $account): PayPlugApiClientInterface&MockObject
    {
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->method('getAccount')->willReturn($account);

        return $apiClient;
    }

    private function buildPaymentMethod(string $factoryName, bool $enabled = true): PaymentMethodInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('isEnabled')->willReturn($enabled);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getChannels')->willReturn(new ArrayCollection());

        return $paymentMethod;
    }
}
