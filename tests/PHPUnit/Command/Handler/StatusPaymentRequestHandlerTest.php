<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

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

    public function testACanceledStatusFromTheReturnUrlCancelsWithoutCallingPayplug(): void
    {
        $this->client->expects(self::never())->method('retrieve');
        $this->transitionApplier->expects(self::once())->method('apply')
            ->with(self::callback(static fn (PaymentInterface $payment): bool => PayPlugApiClientInterface::STATUS_CANCELED === $payment->getDetails()['status']))
            ->willReturn(true);
        $this->expectPaymentRequestCompleted();

        ($this->handler)(new StatusPaymentRequest('hash', PayPlugApiClientInterface::STATUS_CANCELED));

        self::assertSame(PayPlugApiClientInterface::STATUS_CANCELED, $this->payment->getDetails()['status']);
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

    private function expectPaymentRequestCompleted(): void
    {
        $this->stateMachine->expects(self::once())->method('apply')->with(
            self::isInstanceOf(PaymentRequest::class),
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_COMPLETE,
        );
    }
}
