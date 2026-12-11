<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Validator;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Gateway\AmericanExpressGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\HasNoGatewayChannelConflict;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\IsCanSavePaymentMethod;
use PayPlug\SyliusPayPlugPlugin\Gateway\Validator\Constraints\PayplugPermission;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Validator\PaymentMethodValidator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PaymentMethodValidatorTest extends TestCase
{
    private RequestStack&MockObject $requestStack;

    private ValidatorInterface&MockObject $validator;

    private EntityManagerInterface&MockObject $entityManager;

    private PaymentMethodValidator $paymentMethodValidator;

    protected function setUp(): void
    {
        $this->requestStack = $this->createMock(RequestStack::class);
        $this->validator = $this->createMock(ValidatorInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $this->paymentMethodValidator = new PaymentMethodValidator(
            $this->requestStack,
            $this->validator,
            $this->entityManager,
        );
    }

    // -------------------------------------------------------------------------
    // process() — null gateway config → early return, no flush
    // -------------------------------------------------------------------------

    /**
     * getGatewayConfig() returns null (payment method not yet fully configured).
     * Verifies process() exits immediately: validator and EntityManager are never called.
     */
    public function testProcess_nullGatewayConfig_returnsEarlyWithoutFlush(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn(null);

        $this->entityManager->expects(self::never())->method('flush');
        $this->validator->expects(self::never())->method('validate');

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — unsupported factory name → InvalidArgumentException
    // -------------------------------------------------------------------------

    /**
     * The gateway config declares a factory name not handled by the validator's match statement.
     * Verifies process() throws an InvalidArgumentException.
     */
    public function testProcess_unsupportedFactory_throwsInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $paymentMethod = $this->buildPaymentMethod('unsupported_factory', []);

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — 0 violations → no flash, method stays enabled, flush called
    // -------------------------------------------------------------------------

    /**
     * Validation returns an empty ConstraintViolationList (all API permissions are satisfied).
     * Verifies the method is not disabled, no flash is added, and flush() is called once.
     */
    public function testProcess_noViolations_doesNotDisableOrFlashError(): void
    {
        $paymentMethod = $this->buildPaymentMethod(BancontactGatewayFactory::FACTORY_NAME, []);

        $this->validator->method('validate')->willReturn(new ConstraintViolationList());

        $paymentMethod->expects(self::never())->method('disable');

        $flashBag = $this->createMock(FlashBagInterface::class);
        $flashBag->expects(self::never())->method('add');
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $this->entityManager->expects(self::once())->method('flush');

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — violations → flash each + disabled message, method disabled, flush called
    // -------------------------------------------------------------------------

    /**
     * Validation returns one violation (e.g. Oney feature not enabled on the account).
     * Verifies disable() is called, two flash messages are added (violation + disabled notice), and flush() runs.
     */
    public function testProcess_withViolations_disablesMethodAndFlashesErrors(): void
    {
        $paymentMethod = $this->buildPaymentMethod(OneyGatewayFactory::FACTORY_NAME, []);

        $violation = $this->createMock(\Symfony\Component\Validator\ConstraintViolationInterface::class);
        $violation->method('getMessage')->willReturn('Oney not enabled');

        $violationList = new ConstraintViolationList([$violation]);
        $this->validator->method('validate')->willReturn($violationList);

        $flashBag = $this->createMock(FlashBagInterface::class);
        // Should be called twice: once for the violation message, once for "payment_method_disabled"
        $flashBag->expects(self::exactly(2))->method('add')->with('payplug_error', self::anything());
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $paymentMethod->expects(self::once())->method('disable');
        $this->entityManager->expects(self::once())->method('flush');

        $this->paymentMethodValidator->process($paymentMethod);
    }

    /**
     * The validator is mocked: whichever violation it reports, process() disables the method of every PayPlug factory.
     *
     * @dataProvider payplugFactories
     */
    public function testProcess_whenAnyViolationIsReported_disablesTheMethodForEveryFactory(
        string $factoryName,
    ): void
    {
        $paymentMethod = $this->buildPaymentMethod($factoryName, []);

        $this->validator->method('validate')->willReturn(new ConstraintViolationList([
            new ConstraintViolation('payplug_sylius_payplug_plugin.' . $factoryName . '.can_not_save_method_no_access', null, [], null, '', null),
        ]));

        $flashes = [];
        $flashBag = $this->createMock(FlashBagInterface::class);
        $flashBag->method('add')->willReturnCallback(static function (string $type, string $message) use (&$flashes): void {
            $flashes[] = [$type, $message];
        });
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $paymentMethod->expects(self::once())->method('disable');
        $this->entityManager->expects(self::once())->method('flush');

        $this->paymentMethodValidator->process($paymentMethod);

        self::assertSame([
            ['payplug_error', 'payplug_sylius_payplug_plugin.' . $factoryName . '.can_not_save_method_no_access'],
            ['payplug_error', 'payplug_sylius_payplug_plugin.admin.payment_method_disabled'],
        ], $flashes);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function payplugFactories(): iterable
    {
        foreach ([
            PayPlugGatewayFactory::FACTORY_NAME,
            OneyGatewayFactory::FACTORY_NAME,
            BancontactGatewayFactory::FACTORY_NAME,
            ApplePayGatewayFactory::FACTORY_NAME,
            AmericanExpressGatewayFactory::FACTORY_NAME,
            ScalapayGatewayFactory::FACTORY_NAME,
            WeroGatewayFactory::FACTORY_NAME,
        ] as $factoryName) {
            yield $factoryName => [$factoryName];
        }
    }

    // -------------------------------------------------------------------------
    // process() — PayPlug factory, no special flags → base constraints only
    // -------------------------------------------------------------------------

    /**
     * PayPlug gateway with ONE_CLICK, DEFERRED_CAPTURE and INTEGRATED_PAYMENT all false.
     * Verifies only the always-present constraint (1 total) is passed to the validator:
     * IsCanSavePaymentMethod.
     */
    public function testProcess_payplugFactory_noFlags_validatesWithBaseConstraintOnly(): void
    {
        $config = [
            PayPlugGatewayFactory::ONE_CLICK => false,
            PayPlugGatewayFactory::DEFERRED_CAPTURE => false,
            PayPlugGatewayFactory::INTEGRATED_PAYMENT => false,
        ];
        $paymentMethod = $this->buildPaymentMethod(PayPlugGatewayFactory::FACTORY_NAME, $config);

        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturnCallback(function ($subject, array $constraints) {
                self::assertCount(2, $constraints);
                self::assertInstanceOf(HasNoGatewayChannelConflict::class, $constraints[1]);

                return new ConstraintViolationList();
            })
        ;

        $flashBag = $this->createMock(FlashBagInterface::class);
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — PayPlug factory, all permission flags enabled → 4 constraints (1 base + 3 permissions)
    // -------------------------------------------------------------------------

    /**
     * PayPlug gateway with ONE_CLICK, DEFERRED_CAPTURE and INTEGRATED_PAYMENT all true.
     * Verifies 4 constraints are passed to the validator: the always-present
     * IsCanSavePaymentMethod plus one per enabled feature flag.
     */
    public function testProcess_payplugFactory_allFlagsEnabled_validatesWithAllConstraints(): void
    {
        $config = [
            PayPlugGatewayFactory::ONE_CLICK => true,
            PayPlugGatewayFactory::DEFERRED_CAPTURE => true,
            PayPlugGatewayFactory::INTEGRATED_PAYMENT => true,
        ];
        $paymentMethod = $this->buildPaymentMethod(PayPlugGatewayFactory::FACTORY_NAME, $config);

        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturnCallback(function ($subject, array $constraints) {
                // Base + CAN_SAVE_CARD + CAN_CREATE_DEFERRED_PAYMENT + CAN_USE_INTEGRATED_PAYMENTS
                self::assertCount(5, $constraints);
                self::assertInstanceOf(HasNoGatewayChannelConflict::class, $constraints[4]);

                return new ConstraintViolationList();
            })
        ;

        $flashBag = $this->createMock(FlashBagInterface::class);
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — PayPlug factory, hostedFields true, oneClick false → base constraint only
    // -------------------------------------------------------------------------

    /**
     * PayPlug gateway in hosted_fields mode with oneClick absent/false. Verifies
     * processPayplug() validates with the base IsCanSavePaymentMethod constraint only (1 total) —
     * hosted_fields adds no permission constraint of its own, matching the redirected mode.
     */
    public function testProcess_payplugFactory_hostedFieldsTrueOneClickFalse_validatesWithBaseConstraintOnly(): void
    {
        $config = [
            PayPlugGatewayFactory::HOSTED_FIELDS => true,
            PayPlugGatewayFactory::ONE_CLICK => false,
        ];
        $paymentMethod = $this->buildPaymentMethod(PayPlugGatewayFactory::FACTORY_NAME, $config);

        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturnCallback(function ($subject, array $constraints) {
                self::assertCount(2, $constraints);
                self::assertInstanceOf(HasNoGatewayChannelConflict::class, $constraints[1]);
                self::assertInstanceOf(IsCanSavePaymentMethod::class, $constraints[0]);

                return new ConstraintViolationList();
            })
        ;

        $flashBag = $this->createMock(FlashBagInterface::class);
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — PayPlug factory, hostedFields true, oneClick true → base + CAN_SAVE_CARD
    // -------------------------------------------------------------------------

    /**
     * PayPlug gateway in hosted_fields mode with oneClick=true. Verifies processPayplug() adds a
     * PayplugPermission (CAN_SAVE_CARD) constraint alongside the base one (2 total) — the same
     * behavior as oneClick in redirected/integrated_payment mode.
     */
    public function testProcess_payplugFactory_hostedFieldsTrueOneClickTrue_validatesWithPermissionConstraint(): void
    {
        $config = [
            PayPlugGatewayFactory::HOSTED_FIELDS => true,
            PayPlugGatewayFactory::ONE_CLICK => true,
        ];
        $paymentMethod = $this->buildPaymentMethod(PayPlugGatewayFactory::FACTORY_NAME, $config);

        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturnCallback(function ($subject, array $constraints) {
                self::assertCount(3, $constraints);
                self::assertInstanceOf(HasNoGatewayChannelConflict::class, $constraints[2]);
                self::assertInstanceOf(IsCanSavePaymentMethod::class, $constraints[0]);
                self::assertInstanceOf(PayplugPermission::class, $constraints[1]);

                return new ConstraintViolationList();
            })
        ;

        $flashBag = $this->createMock(FlashBagInterface::class);
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $this->paymentMethodValidator->process($paymentMethod);
    }

    // -------------------------------------------------------------------------
    // process() — PPRO factories → base constraints only
    // -------------------------------------------------------------------------

    /**
     * The PPRO amount and country settings are refused by the form before the save, so no PPRO
     * gateway runs an amount constraint after it.
     *
     * @dataProvider pproFactories
     */
    public function testProcess_pproFactory_validatesWithTheDefaultConstraints(string $factoryName): void
    {
        $paymentMethod = $this->buildPaymentMethod($factoryName, []);

        $this->validator
            ->expects(self::once())
            ->method('validate')
            ->willReturnCallback(function ($subject, array $constraints) {
                self::assertCount(2, $constraints);
                self::assertInstanceOf(IsCanSavePaymentMethod::class, $constraints[0]);
                self::assertInstanceOf(HasNoGatewayChannelConflict::class, $constraints[1]);

                return new ConstraintViolationList();
            })
        ;

        $flashBag = $this->createMock(FlashBagInterface::class);
        $session = $this->createMock(Session::class);
        $session->method('getFlashBag')->willReturn($flashBag);
        $this->requestStack->method('getSession')->willReturn($session);

        $this->paymentMethodValidator->process($paymentMethod);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function pproFactories(): iterable
    {
        yield 'bancontact' => [BancontactGatewayFactory::FACTORY_NAME];
        yield 'scalapay' => [ScalapayGatewayFactory::FACTORY_NAME];
        yield 'wero' => [WeroGatewayFactory::FACTORY_NAME];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function buildPaymentMethod(string $factoryName, array $config): PaymentMethodInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn($config);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        return $paymentMethod;
    }
}
