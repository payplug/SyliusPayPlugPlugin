<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Payplug\Exception\ConnectionException;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\StatusPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Command\StatusPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Handler\PaymentNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\PaymentTransitionApplier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\PaymentRequestTransitions;

final class StatusPaymentRequestHandlerTest extends TestCase
{
    private PayPlugApiClientInterface&MockObject $client;

    private PaymentNotificationHandler&MockObject $notificationHandler;

    private PaymentTransitionApplier&MockObject $transitionApplier;

    private StateMachineInterface&MockObject $stateMachine;

    private EntityManagerInterface&MockObject $entityManager;

    private Payment $payment;

    private PaymentRequest $paymentRequest;

    private StatusPaymentRequestHandler $handler;

    protected function setUp(): void
    {
        $this->payment = new Payment();
        $this->payment->setMethod(new PaymentMethod());
        $this->payment->setOrder(new Order());
        $this->payment->setDetails(['payment_id' => 'pay_test_123', 'status' => PayPlugApiClientInterface::STATUS_CREATED]);

        $paymentRequestProvider = $this->createMock(PaymentRequestProviderInterface::class);
        $this->paymentRequest = new PaymentRequest($this->payment, new PaymentMethod());
        $paymentRequestProvider->method('provide')->willReturn($this->paymentRequest);
        $this->client = $this->createMock(PayPlugApiClientInterface::class);
        $clientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $clientFactory->method('createForPaymentMethod')->willReturn($this->client);
        $this->notificationHandler = $this->createMock(PaymentNotificationHandler::class);
        $this->transitionApplier = $this->createMock(PaymentTransitionApplier::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);

        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $this->handler = new StatusPaymentRequestHandler(
            $paymentRequestProvider,
            $this->stateMachine,
            $clientFactory,
            $this->notificationHandler,
            $this->transitionApplier,
            $this->createMock(LoggerInterface::class),
            new OrderPaymentLocker($this->entityManager),
        );
    }

    public function testACanceledStatusWithoutPayplugPaymentCancelsWithoutCallingPayplug(): void
    {
        $this->payment->setDetails(['status' => PayPlugApiClientInterface::STATUS_CREATED]);
        $this->client->expects(self::never())->method('retrieve');
        $this->notificationHandler->expects(self::never())->method('treat');
        $this->expectTransitionAppliedWithStatus(PayPlugApiClientInterface::STATUS_CANCELED);
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', PayPlugApiClientInterface::STATUS_CANCELED));

        self::assertSame(PayPlugApiClientInterface::STATUS_CANCELED, $this->payment->getDetails()['status']);
    }

    public function testACanceledStatusCancelsWhenPayplugReportsThePaymentNeitherPaidNorAuthorized(): void
    {
        $this->client->expects(self::once())->method('retrieve')->with('pay_test_123')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_test_123', 'is_paid' => false]));
        $this->notificationHandlerSetsStatus(PayPlugApiClientInterface::FAILED);
        $this->expectTransitionAppliedWithStatus(PayPlugApiClientInterface::STATUS_CANCELED);
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', PayPlugApiClientInterface::STATUS_CANCELED));

        self::assertSame(PayPlugApiClientInterface::STATUS_CANCELED, $this->payment->getDetails()['status']);
        self::assertSame('pay_test_123', $this->payment->getDetails()['payment_id']);
    }

    /**
     * Anyone can open the cancel URL: a payment PayPlug reports paid or authorized follows its
     * PayPlug outcome, so the notification that confirms it later can still apply.
     *
     * @dataProvider payplugOutcomesOverridingACancel
     */
    public function testACanceledStatusIsOverriddenByAPaymentPayplugReportsPaidOrAuthorized(string $payplugStatus): void
    {
        $payplugPayment = PayplugPayment::fromAttributes(['id' => 'pay_test_123', 'is_paid' => PayPlugApiClientInterface::STATUS_CAPTURED === $payplugStatus]);
        $this->client->expects(self::once())->method('retrieve')->with('pay_test_123')->willReturn($payplugPayment);
        $this->notificationHandlerSetsStatus($payplugStatus);
        $this->expectTransitionAppliedWithStatus($payplugStatus);
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', PayPlugApiClientInterface::STATUS_CANCELED));

        self::assertSame($payplugStatus, $this->payment->getDetails()['status']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function payplugOutcomesOverridingACancel(): iterable
    {
        yield 'paid' => [PayPlugApiClientInterface::STATUS_CAPTURED];
        yield 'authorized' => [PayPlugApiClientInterface::STATUS_AUTHORIZED];
    }

    public function testACanceledStatusOnAnAlreadyCompletedPaymentIsNotApplied(): void
    {
        $this->payment->setState(PaymentInterface::STATE_COMPLETED);
        $this->client->method('retrieve')->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_test_123', 'is_paid' => true]));
        $this->notificationHandlerSetsStatus(PayPlugApiClientInterface::STATUS_CAPTURED);
        $this->transitionApplier->expects(self::never())->method('apply');
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', PayPlugApiClientInterface::STATUS_CANCELED));
    }

    /**
     * Same as without a forced status: a PayPlug failure is not turned into a cancel, the payment
     * stays as it is until the notification arrives.
     */
    public function testACanceledStatusIsNotAppliedWhenPayplugCannotBeReached(): void
    {
        $this->client->method('retrieve')->willThrowException(new ConnectionException('timeout'));
        $this->notificationHandler->expects(self::never())->method('treat');
        $this->transitionApplier->expects(self::never())->method('apply');
        $this->stateMachine->expects(self::never())->method('apply');

        try {
            ($this->handler)(new StatusPaymentRequest('hash', PayPlugApiClientInterface::STATUS_CANCELED));
            self::fail('The PayPlug failure must not be swallowed.');
        } catch (ConnectionException) {
        }

        self::assertSame(PayPlugApiClientInterface::STATUS_CREATED, $this->payment->getDetails()['status']);
    }

    /**
     * The `status` query parameter of a return URL is set by whoever opens it: only a cancel is
     * taken from it, any other outcome comes from PayPlug.
     *
     * @dataProvider untrustedStatuses
     */
    public function testAnyOtherStatusFromTheReturnUrlIsIgnoredAndPayplugIsAsked(string $forcedStatus): void
    {
        $this->client->expects(self::once())->method('retrieve')->with('pay_test_123')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_test_123', 'is_paid' => false]));
        $this->notificationHandler->expects(self::once())->method('treat');
        $this->transitionApplier->expects(self::once())->method('apply')
            ->with(self::callback(static fn (PaymentInterface $payment): bool => $forcedStatus !== $payment->getDetails()['status']));
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', $forcedStatus));

        self::assertSame(PayPlugApiClientInterface::STATUS_CREATED, $this->payment->getDetails()['status']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function untrustedStatuses(): iterable
    {
        yield 'captured' => [PayPlugApiClientInterface::STATUS_CAPTURED];
        yield 'authorized' => [PayPlugApiClientInterface::STATUS_AUTHORIZED];
        yield 'failed' => [PayPlugApiClientInterface::FAILED];
        yield 'refunded' => [PayPlugApiClientInterface::REFUNDED];
        yield 'arbitrary string' => ['paid'];
        yield 'case variant of canceled' => ['CANCELED'];
    }

    public function testWithoutForcedStatusPayplugIsAsked(): void
    {
        $this->client->expects(self::once())->method('retrieve')->with('pay_test_123')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_test_123']));
        $this->notificationHandler->expects(self::once())->method('treat');
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash'));
    }

    public function testThePaymentIsLockedAndReadAgainBeforePayplugIsAsked(): void
    {
        $this->entityManager->expects(self::once())->method('refresh')->with($this->payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(function (): void {
                $this->payment->setDetails(['payment_id' => 'pay_new', 'status' => PayPlugApiClientInterface::STATUS_CREATED]);
            });
        $this->client->expects(self::once())->method('retrieve')->with('pay_new')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_new', 'is_paid' => true]));
        $this->notificationHandlerSetsStatus(PayPlugApiClientInterface::STATUS_CAPTURED);

        ($this->handler)(new StatusPaymentRequest('hash'));

        self::assertSame('pay_new', $this->payment->getDetails()['payment_id']);
    }

    /**
     * On MySQL and MariaDB, the plain read of treat() can bring back the payment as it was before another
     * request completed it, although the lock showed it completed.
     *
     * @dataProvider provideStatusesAskedForACompletedPayment
     */
    public function testThePaymentReadUnderTheLockWinsOverALaterPlainRead(string $forcedStatus, bool $isPaid): void
    {
        $locked = ['payment_id' => 'pay_test_123', 'status' => PayPlugApiClientInterface::STATUS_CAPTURED, 'written_meanwhile' => true];
        $this->entityManager->method('refresh')->willReturnCallback(function () use ($locked): void {
            $this->payment->setState(PaymentInterface::STATE_COMPLETED);
            $this->payment->setDetails($locked);
        });
        $this->client->method('retrieve')->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_test_123', 'is_paid' => $isPaid]));
        $this->notificationHandler->expects(self::once())->method('treat')->willReturnCallback(
            static function (PaymentInterface $payment, PayplugPayment $payplugPayment, \ArrayObject $details) use ($isPaid): void {
                $payment->setState(PaymentInterface::STATE_NEW);
                $payment->setDetails(['payment_id' => 'pay_test_123', 'status' => PayPlugApiClientInterface::STATUS_CREATED]);
                $details['status'] = $isPaid ? PayPlugApiClientInterface::STATUS_CAPTURED : PayPlugApiClientInterface::FAILED;
            },
        );
        $this->transitionApplier->method('apply')->willReturnCallback(static function (PaymentInterface $payment): bool {
            self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());

            return false;
        });
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', $forcedStatus));

        self::assertSame(PaymentInterface::STATE_COMPLETED, $this->payment->getState());
        self::assertSame($locked, $this->payment->getDetails());
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function provideStatusesAskedForACompletedPayment(): iterable
    {
        yield 'status' => ['', true];
        yield 'cancel, paid at PayPlug' => [PayPlugApiClientInterface::STATUS_CANCELED, true];
        yield 'cancel, not paid at PayPlug' => [PayPlugApiClientInterface::STATUS_CANCELED, false];
    }

    /** The front pays the id the server stored: whatever the payload carries is not read. */
    public function testAnIntegratedPaymentCreatedThroughTheApiIsConfirmedWithTheStoredPayplugPayment(): void
    {
        $this->payment->setDetails([
            'payment_id' => 'pay_test_123',
            'is_live' => false,
            'status' => PayPlugApiClientInterface::STATUS_CREATED,
            'factory_name' => 'payplug',
            'integration' => PayPlugApiClientInterface::INTEGRATED_PAYMENT_INTEGRATION,
        ]);
        $this->paymentRequest->setPayload(['payment_id' => 'pay_of_someone_else', 'amount' => 1]);
        $this->client->expects(self::once())->method('retrieve')->with('pay_test_123')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_test_123', 'is_paid' => true]));
        $this->notificationHandlerSetsStatus(PayPlugApiClientInterface::STATUS_CAPTURED);
        $this->expectTransitionAppliedWithStatus(PayPlugApiClientInterface::STATUS_CAPTURED);
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash'));

        self::assertSame('pay_test_123', $this->payment->getDetails()['payment_id']);
    }

    private function notificationHandlerSetsStatus(string $status): void
    {
        $this->notificationHandler->expects(self::once())->method('treat')->willReturnCallback(
            static function (PaymentInterface $payment, PayplugPayment $payplugPayment, \ArrayObject $details) use ($status): void {
                $details['status'] = $status;
            },
        );
    }

    private function expectTransitionAppliedWithStatus(string $status): void
    {
        $this->transitionApplier->expects(self::once())->method('apply')
            ->with(self::callback(static fn (PaymentInterface $payment): bool => $status === $payment->getDetails()['status']))
            ->willReturn(true);
    }

    private function expectPaymentRequestCompleted(): void
    {
        $this->stateMachine->expects(self::once())->method('apply')->with(
            self::isInstanceOf(PaymentRequest::class),
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_COMPLETE,
        );
    }
}
