<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use Payplug\Exception\ConnectionException;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\StatusPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Command\StatusPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Handler\PaymentNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\PaymentTransitionApplier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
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

    private Payment $payment;

    private StatusPaymentRequestHandler $handler;

    protected function setUp(): void
    {
        $this->payment = new Payment();
        $this->payment->setMethod(new PaymentMethod());
        $this->payment->setDetails(['payment_id' => 'pay_test_123', 'status' => PayPlugApiClientInterface::STATUS_CREATED]);

        $paymentRequestProvider = $this->createMock(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn(new PaymentRequest($this->payment, new PaymentMethod()));
        $this->client = $this->createMock(PayPlugApiClientInterface::class);
        $clientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $clientFactory->method('createForPaymentMethod')->willReturn($this->client);
        $this->notificationHandler = $this->createMock(PaymentNotificationHandler::class);
        $this->transitionApplier = $this->createMock(PaymentTransitionApplier::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);

        $this->handler = new StatusPaymentRequestHandler(
            $paymentRequestProvider,
            $this->stateMachine,
            $clientFactory,
            $this->notificationHandler,
            $this->transitionApplier,
            $this->createMock(LoggerInterface::class),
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
