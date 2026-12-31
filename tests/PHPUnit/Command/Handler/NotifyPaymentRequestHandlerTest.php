<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Payplug\Exception\UnknownAPIResourceException;
use Payplug\Resource\IVerifiableAPIResource;
use Payplug\Resource\Payment as PayplugPayment;
use Payplug\Resource\Refund;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\NotifyPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Command\NotifyPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Handler\PaymentNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Handler\RefundNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Handler\SupersededPaymentNotificationGuard;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\PaymentTransitionApplier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class NotifyPaymentRequestHandlerTest extends TestCase
{
    private const DETAILS = ['payment_id' => 'pay_current', 'status' => 'created'];

    private PayPlugApiClientInterface&MockObject $client;

    private PaymentNotificationHandler&MockObject $paymentNotificationHandler;

    private RefundNotificationHandler&MockObject $refundNotificationHandler;

    private PaymentTransitionApplier&MockObject $transitionApplier;

    private StateMachineInterface&MockObject $stateMachine;

    private EntityManagerInterface&MockObject $entityManager;

    private RecordingLogger $logger;

    private Payment $payment;

    private PaymentRequest $paymentRequest;

    private NotifyPaymentRequestHandler $handler;

    protected function setUp(): void
    {
        $order = new Order();
        $order->setNumber('000042');
        $this->payment = new Payment();
        $this->payment->setOrder($order);
        $this->payment->setMethod(new PaymentMethod());
        $this->payment->setState(PaymentInterface::STATE_NEW);
        $this->payment->setDetails(self::DETAILS);
        $this->paymentRequest = new PaymentRequest($this->payment, new PaymentMethod());
        $this->paymentRequest->setPayload(['http_request' => ['content' => '{"id":"any"}']]);

        $provider = $this->createMock(PaymentRequestProviderInterface::class);
        $provider->method('provide')->willReturn($this->paymentRequest);
        $this->client = $this->createMock(PayPlugApiClientInterface::class);
        $clientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $clientFactory->method('createForPaymentMethod')->willReturn($this->client);
        $this->paymentNotificationHandler = $this->createMock(PaymentNotificationHandler::class);
        $this->refundNotificationHandler = $this->createMock(RefundNotificationHandler::class);
        $this->transitionApplier = $this->createMock(PaymentTransitionApplier::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->logger = new RecordingLogger();

        $this->handler = new NotifyPaymentRequestHandler(
            $provider,
            $this->stateMachine,
            $clientFactory,
            $this->paymentNotificationHandler,
            $this->refundNotificationHandler,
            $this->transitionApplier,
            new SupersededPaymentNotificationGuard(new OrderPaymentLocker($this->entityManager), $this->logger),
        );
    }

    public function testANotificationOfTheCurrentPaymentIsAppliedToTheDetailsReadUnderTheLock(): void
    {
        $this->entityManager->expects(self::once())->method('refresh')->with($this->payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(function (): void {
                $this->payment->setDetails([...self::DETAILS, 'added_meanwhile' => true]);
            });
        $this->expectNotificationApplied($this->payplugPayment('pay_current', ['is_paid' => true]));

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['payment_id' => 'pay_current', 'status' => 'captured', 'added_meanwhile' => true], $this->payment->getDetails());
        self::assertSame([], $this->logger->records);
    }

    /**
     * @dataProvider provideDetailsWithoutPaymentId
     *
     * @param array<string, mixed> $details
     */
    public function testWithoutAStoredPaymentIdTheNotificationIsStillApplied(array $details): void
    {
        $this->payment->setDetails($details);
        $this->expectNotificationApplied($this->payplugPayment('pay_any', ['is_paid' => true]));

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame('captured', $this->payment->getDetails()['status']);
        self::assertSame([], $this->logger->records);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function provideDetailsWithoutPaymentId(): iterable
    {
        yield 'no details' => [[]];
        yield 'null id' => [['payment_id' => null]];
        yield 'empty id' => [['payment_id' => '']];
        yield 'ids of another flow' => [['hosted_fields_payment_id' => 'pay_hosted']];
    }

    /** A refund carries its own id, and the id of its payment in `payment_id`. */
    public function testARefundIsAppliedWhateverItsIds(): void
    {
        $this->payment->setState(PaymentInterface::STATE_COMPLETED);
        $refund = Refund::fromAttributes(['id' => 're_1', 'payment_id' => 'pay_replaced', 'amount' => 500]);
        $this->client->method('treat')->willReturn($refund);
        $this->paymentNotificationHandler->expects(self::once())->method('treat')->with($this->payment, $refund);
        $this->refundNotificationHandler->expects(self::once())->method('treat')->with($this->payment, $refund)
            ->willReturnCallback(static function (PaymentInterface $payment, IVerifiableAPIResource $resource, \ArrayObject $details): void {
                $details['status'] = 'refunded';
            });
        $this->transitionApplier->expects(self::never())->method('apply');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['payment_id' => 'pay_current', 'status' => 'refunded'], $this->payment->getDetails());
        self::assertSame([], $this->logger->records);
    }

    /**
     * @dataProvider provideReplacedPayments
     *
     * @param array<string, mixed> $attributes
     */
    public function testANotificationOfAReplacedPaymentChangesNothingAndIsLogged(
        array $attributes,
        string $state,
        string $level,
    ): void {
        $this->payment->setState($state);
        $this->payment->setDetails(['payment_id' => 'pay_replaced', 'status' => 'created']);
        $this->entityManager->expects(self::once())->method('refresh')->willReturnCallback(function (): void {
            $this->payment->setDetails(self::DETAILS);
        });
        $this->client->method('treat')->willReturn($this->payplugPayment('pay_replaced', [...$attributes, 'billing' => ['email' => 'jane@example.com']]));
        $this->paymentNotificationHandler->expects(self::never())->method('treat');
        $this->refundNotificationHandler->expects(self::never())->method('treat');
        $this->transitionApplier->expects(self::never())->method('apply');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(self::DETAILS, $this->payment->getDetails());
        self::assertSame($state, $this->payment->getState());
        self::assertCount(1, $this->logger->records);
        self::assertSame($level, $this->logger->records[0]['level']);
        $context = ['order_number' => '000042', 'notified_payplug_payment_id' => 'pay_replaced', 'current_payplug_payment_id' => 'pay_current'];
        if ('error' === $level) {
            self::assertStringContainsString('manual reconciliation', $this->logger->records[0]['message']);
            $context['order_payment_state'] = $state;
        }
        self::assertSame($context, $this->logger->records[0]['context']);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function provideReplacedPayments(): iterable
    {
        $new = PaymentInterface::STATE_NEW;
        $completed = PaymentInterface::STATE_COMPLETED;

        yield 'aborted' => [['failure' => ['code' => 'aborted', 'message' => '']], $new, 'info'];
        yield 'failed' => [['failure' => ['code' => 'card_declined', 'message' => '']], $new, 'info'];
        yield 'paid while the order payment is completed' => [['is_paid' => true], $completed, 'error'];
        yield 'authorized while the order payment is completed' => [['authorization' => ['authorized_amount' => 1000, 'expires_at' => 1_790_600_000]], $completed, 'error'];
        yield 'paid while the order payment is authorized' => [['is_paid' => true], PaymentInterface::STATE_AUTHORIZED, 'error'];
        yield 'paid while the order payment is failed' => [['is_paid' => true], PaymentInterface::STATE_FAILED, 'error'];
        yield 'paid while the order payment is cancelled' => [['is_paid' => true], PaymentInterface::STATE_CANCELLED, 'error'];
    }

    /**
     * @dataProvider provideReplacedPaymentsThatTookMoney
     *
     * @param array<string, mixed> $attributes
     */
    public function testAReplacedPaymentThatTookMoneyBecomesThePaymentOfTheOpenOrderPayment(
        array $attributes,
        string $status,
        string $state,
    ): void {
        $this->payment->setState($state);
        $this->payment->setDetails([
            ...self::DETAILS,
            'is_live' => false,
            'integration' => 'INTEGRATED_PAYMENT',
            'failure' => ['code' => 'card_declined', 'message' => ''],
            'redirect_url' => 'https://secure.payplug.com/pay/pay_current',
            'payplug_response' => ['id' => 'pay_current'],
        ]);
        $resource = $this->payplugPayment('pay_replaced', $attributes);
        $this->client->method('treat')->willReturn($resource);
        $this->paymentNotificationHandler->expects(self::once())->method('treat')
            ->willReturnCallback(static function (PaymentInterface $payment, IVerifiableAPIResource $notified, \ArrayObject $details) use ($resource, $status): void {
                self::assertSame($resource, $notified);
                self::assertSame('pay_replaced', $details['payment_id']);
                $details['status'] = $status;
            });
        $this->refundNotificationHandler->expects(self::once())->method('treat');
        $this->transitionApplier->expects(self::once())->method('apply')->with($this->payment);

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(
            ['payment_id' => 'pay_replaced', 'status' => $status, 'is_live' => false, 'integration' => 'INTEGRATED_PAYMENT'],
            $this->payment->getDetails(),
        );
        self::assertCount(1, $this->logger->records);
        self::assertSame('error', $this->logger->records[0]['level']);
        self::assertSame(
            ['order_number' => '000042', 'notified_payplug_payment_id' => 'pay_replaced', 'current_payplug_payment_id' => 'pay_current'],
            $this->logger->records[0]['context'],
        );
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function provideReplacedPaymentsThatTookMoney(): iterable
    {
        $authorization = ['authorization' => ['authorized_amount' => 1000, 'expires_at' => 1_790_600_000]];

        yield 'paid, new order payment' => [['is_paid' => true], 'captured', PaymentInterface::STATE_NEW];
        yield 'authorized, new order payment' => [$authorization, 'authorized', PaymentInterface::STATE_NEW];
        yield 'paid, processing order payment' => [['is_paid' => true], 'captured', PaymentInterface::STATE_PROCESSING];
    }

    public function testACompletedPaymentIsLeftUnchanged(): void
    {
        $this->payment->setState(PaymentInterface::STATE_COMPLETED);
        $this->client->method('treat')->willReturn($this->payplugPayment('pay_current', ['is_paid' => true]));
        $this->paymentNotificationHandler->expects(self::never())->method('treat');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(self::DETAILS, $this->payment->getDetails());
    }

    public function testAnUnreadableNotificationStillFailsTheRequest(): void
    {
        $this->client->method('treat')->willThrowException(new UnknownAPIResourceException('Request body is not valid JSON.'));

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_FAIL);

        self::assertSame(['error' => 'Request body is not valid JSON.'], $this->paymentRequest->getResponseData());
    }

    public function testADatabaseDeadlockReachesPayplugAsAnErrorSoThatItNotifiesAgain(): void
    {
        $deadlock = new class('Deadlock found.') extends \RuntimeException implements RetryableException {
        };
        $this->client->method('treat')->willReturn($this->payplugPayment('pay_current', []));
        $this->entityManager->method('refresh')->willThrowException($deadlock);
        $this->stateMachine->expects(self::never())->method('apply');

        $this->expectExceptionObject($deadlock);

        ($this->handler)(new NotifyPaymentRequest('hash'));
    }

    private function expectNotificationApplied(PayplugPayment $resource): void
    {
        $this->client->method('treat')->willReturn($resource);
        $this->paymentNotificationHandler->expects(self::once())->method('treat')->with($this->payment, $resource)
            ->willReturnCallback(static function (PaymentInterface $payment, IVerifiableAPIResource $resource, \ArrayObject $details): void {
                $details['status'] = 'captured';
            });
        $this->transitionApplier->expects(self::once())->method('apply')->with($this->payment);
    }

    /** @param array<string, mixed> $attributes */
    private function payplugPayment(string $id, array $attributes): PayplugPayment
    {
        return PayplugPayment::fromAttributes(['id' => $id, 'is_paid' => false, 'failure' => null, ...$attributes]);
    }

    private function handleAndExpect(string $transition): void
    {
        $this->stateMachine->expects(self::once())->method('apply')->with($this->paymentRequest, PaymentRequestTransitions::GRAPH, $transition);

        ($this->handler)(new NotifyPaymentRequest('hash'));
    }
}
