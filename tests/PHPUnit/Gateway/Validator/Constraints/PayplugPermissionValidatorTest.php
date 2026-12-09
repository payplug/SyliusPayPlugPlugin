<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Gateway\Validator\Constraints;

use Payplug\Exception\UnauthorizedException;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Const\Permission;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\PayplugPermission;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\PayplugPermissionValidator;
use PHPUnit\Framework\MockObject\MockObject;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * An authentication failure raises no permission violation here: `PaymentMethodValidator` always
 * validates `IsCanSavePaymentMethod` in the same constraint list, and that constraint reports it.
 */
final class PayplugPermissionValidatorTest extends ConstraintValidatorTestCase
{
    private PayPlugApiClientFactoryInterface&MockObject $apiClientFactory;

    protected function createValidator(): PayplugPermissionValidator
    {
        $this->apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);

        return new PayplugPermissionValidator($this->apiClientFactory);
    }

    /**
     * @dataProvider authenticationFailureProvider
     */
    public function testValidate_whenAuthenticationFails_raisesNoPermissionViolation(\Throwable $failure): void
    {
        $this->apiClientFactory->method('createForPaymentMethod')->willThrowException($failure);

        $this->validator->validate($this->buildPaymentMethod(), new PayplugPermission(Permission::CAN_SAVE_CARD));

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function authenticationFailureProvider(): iterable
    {
        yield 'unauthorized' => [new UnauthorizedException('Unauthorized', '', 401)];
        yield 'logic' => [new \LogicException('No gateway config')];
        yield 'no credentials' => [new GatewayConfigurationException('No client credentials')];
    }

    public function testValidate_permissionNotGranted_raisesViolation(): void
    {
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($this->apiClientWithPermissions([Permission::CAN_SAVE_CARD => false]));

        $constraint = new PayplugPermission(Permission::CAN_SAVE_CARD);
        $this->validator->validate($this->buildPaymentMethod(), $constraint);

        $this->buildViolation($constraint->message)->assertRaised();
    }

    public function testValidate_permissionGranted_noViolation(): void
    {
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($this->apiClientWithPermissions([Permission::CAN_SAVE_CARD => true]));

        $this->validator->validate($this->buildPaymentMethod(), new PayplugPermission(Permission::CAN_SAVE_CARD));

        $this->assertNoViolation();
    }

    public function testValidate_disabledMethod_neverCallsTheApi(): void
    {
        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->validator->validate($this->buildPaymentMethod(false), new PayplugPermission(Permission::CAN_SAVE_CARD));

        $this->assertNoViolation();
    }

    /**
     * @param array<string, bool> $permissions
     */
    private function apiClientWithPermissions(array $permissions): PayPlugApiClientInterface&MockObject
    {
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->method('getPermissions')->willReturn($permissions);

        return $apiClient;
    }

    private function buildPaymentMethod(bool $enabled = true): PaymentMethodInterface&MockObject
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('isEnabled')->willReturn($enabled);

        return $paymentMethod;
    }
}
