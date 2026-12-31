<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserterInterface;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\NotifyHostedPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Command\NotifyHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Handler\HostedFieldsWebhookNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentUpdateLock;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\ScopedConfigurationRepositoryInterface;
use PayplugUnifiedCore\Contracts\ILock;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\Contracts\IPaymentRepository;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Exceptions\ApiException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;

final class NotifyHostedPaymentRequestHandlerTest extends TestCase
{
    private const STORED_OPERATION_ID = 'op_real';

    private const ORDER_NUMBER = '000000042';

    private PaymentRequestProviderInterface&MockObject $paymentRequestProvider;

    private StateMachineInterface&MockObject $stateMachine;

    private OperationStatusFetcherInterface&MockObject $operationStatusFetcher;

    private IPaymentRepository&MockObject $paymentRepository;

    private IOrderStateMutator&MockObject $orderStateMutator;

    private LoggerInterface&MockObject $logger;

    private PaymentMethodInterface&MockObject $method;

    private NotifyHostedPaymentRequestHandler $handler;

    protected function setUp(): void
    {
        $this->paymentRequestProvider = $this->createMock(PaymentRequestProviderInterface::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->operationStatusFetcher = $this->createMock(OperationStatusFetcherInterface::class);
        $this->paymentRepository = $this->createMock(IPaymentRepository::class);
        $this->orderStateMutator = $this->createMock(IOrderStateMutator::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->method = $this->createMock(PaymentMethodInterface::class);

        $configurationRepository = $this->createMock(ScopedConfigurationRepositoryInterface::class);
        $configurationRepository->method('forPaymentMethod')->willReturnSelf();
        $lock = $this->createMock(ILock::class);
        $lock->method('acquire')->willReturn(true);

        $webhookNotificationHandler = new HostedFieldsWebhookNotificationHandler(
            $this->paymentRepository,
            $this->orderStateMutator,
            $configurationRepository,
            new PaymentUpdateLock($lock, $this->createMock(EntityManagerInterface::class)),
            $this->createMock(LoggerInterface::class),
            new PayplugCardPersister(
                $this->createMock(FactoryInterface::class),
                $this->createMock(RepositoryInterface::class),
                $this->createMock(CardInserterInterface::class),
            ),
            $this->operationStatusFetcher,
        );

        $this->handler = new NotifyHostedPaymentRequestHandler(
            $this->paymentRequestProvider,
            $this->stateMachine,
            $this->operationStatusFetcher,
            $webhookNotificationHandler,
            $this->logger,
        );
    }

    /** @param mixed[] $details */
    private function paymentRequest(
        array $details = ['hosted_fields_operation_id' => self::STORED_OPERATION_ID],
        string $receivedBody = '{}',
        bool $withMethod = true,
    ): PaymentRequestInterface&MockObject {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getNumber')->willReturn(self::ORDER_NUMBER);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getAmount')->willReturn(1000);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getDetails')->willReturn($details);
        $payment->method('getMethod')->willReturn($withMethod ? $this->method : null);

        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayload')->willReturn([
            'http_request' => ['content' => $receivedBody, 'headers' => []],
        ]);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $this->paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        return $paymentRequest;
    }

    private static function operationBody(
        string $execCode,
        string $orderId = self::ORDER_NUMBER,
        int $amount = 1000,
    ): string {
        return (string) \json_encode([
            'id' => self::STORED_OPERATION_ID,
            'execCode' => $execCode,
            'orderId' => $orderId,
            'amount' => $amount,
        ]);
    }

    private function fetcherReturns(string $body): void
    {
        $this->operationStatusFetcher->expects(self::once())->method('getOperation')
            ->with(self::STORED_OPERATION_ID, $this->method)
            ->willReturn(['status' => 200, 'body' => $body]);
    }

    private function expectTransition(PaymentRequestInterface $paymentRequest, string $transition): void
    {
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, $transition);
    }

    private function expectNoPaymentStateChange(): void
    {
        $this->orderStateMutator->expects(self::never())->method('apply');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->paymentRepository->expects(self::never())->method('markTreated');
    }

    /** @return iterable<string, array{string}> */
    public static function receivedOrderIds(): iterable
    {
        yield 'order number' => [self::ORDER_NUMBER];
        yield 'payment id' => ['42'];
    }

    /** @dataProvider receivedOrderIds */
    public function testInvoke_whenTheFetchedOperationIsRefused_marksThePaymentFailed(string $receivedOrderId): void
    {
        $receivedBody = (string) \json_encode(['id' => 'op_other', 'execCode' => '0000', 'orderId' => $receivedOrderId, 'amount' => 1000]);
        $paymentRequest = $this->paymentRequest(receivedBody: $receivedBody);
        $this->fetcherReturns(self::operationBody('4001'));

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::FAILED);
        $this->paymentRepository->expects(self::once())->method('markTreated')->with(self::STORED_OPERATION_ID);
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    /** @dataProvider receivedOrderIds */
    public function testInvoke_whenTheFetchedOperationIsPending_leavesThePaymentUntouched(string $receivedOrderId): void
    {
        $receivedBody = (string) \json_encode(['id' => self::STORED_OPERATION_ID, 'execCode' => '0000', 'orderId' => $receivedOrderId, 'amount' => 1000]);
        $paymentRequest = $this->paymentRequest(receivedBody: $receivedBody);
        $this->fetcherReturns(self::operationBody('0001'));

        $this->expectNoPaymentStateChange();
        $this->paymentRepository->expects(self::never())->method('isTreated');
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheFetchedOperationIsPaid_marksThePaymentPaid(): void
    {
        $paymentRequest = $this->paymentRequest();
        $this->fetcherReturns(self::operationBody('0000'));
        $this->paymentRepository->method('isTreated')->with(self::STORED_OPERATION_ID)->willReturn(false);

        $this->paymentRepository->expects(self::once())->method('save');
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);
        $this->paymentRepository->expects(self::once())->method('markTreated')->with(self::STORED_OPERATION_ID);
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheFetchedOperationConfirmsADeferredCapturePayment_marksItAuthorized(): void
    {
        $paymentRequest = $this->paymentRequest([
            'hosted_fields_operation_id' => self::STORED_OPERATION_ID,
            AuthorizationDetails::DEFERRED => true,
        ]);
        $this->fetcherReturns(self::operationBody('0000'));

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::AUTHORIZED);
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheFetchedOperationIsAlreadyTreated_doesNotReapplyIt(): void
    {
        $paymentRequest = $this->paymentRequest();
        $this->fetcherReturns(self::operationBody('0000'));
        $this->paymentRepository->method('isTreated')->with(self::STORED_OPERATION_ID)->willReturn(true);

        $this->expectNoPaymentStateChange();
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheFetchedOrderIdDoesNotMatchThePayment_leavesThePaymentUntouched(): void
    {
        $paymentRequest = $this->paymentRequest();
        $this->fetcherReturns(self::operationBody('0000', orderId: '42'));

        $this->expectNoPaymentStateChange();
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheFetchedAmountDoesNotMatchThePayment_leavesThePaymentUntouched(): void
    {
        $paymentRequest = $this->paymentRequest();
        $this->fetcherReturns(self::operationBody('0000', amount: 999));

        $this->expectNoPaymentStateChange();
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheOperationCannotBeFetched_failsTheRequestWithoutChangingThePayment(): void
    {
        $paymentRequest = $this->paymentRequest();
        $this->operationStatusFetcher->method('getOperation')->willThrowException(new ApiException('timeout'));

        $this->expectNoPaymentStateChange();
        $this->logger->expects(self::once())->method('error');
        $paymentRequest->expects(self::once())->method('setResponseData')->with(self::arrayHasKey('error'));
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenTheFetchedBodyIsMalformed_failsTheRequestWithoutChangingThePayment(): void
    {
        $paymentRequest = $this->paymentRequest();
        $this->fetcherReturns('not json');

        $this->expectNoPaymentStateChange();
        $this->logger->expects(self::once())->method('error');
        $paymentRequest->expects(self::once())->method('setResponseData')->with(self::arrayHasKey('error'));
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    /** @return iterable<string, array{mixed[]}> */
    public static function detailsWithoutUsableOperationId(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['hosted_fields_operation_id' => '']];
        yield 'not a string' => [['hosted_fields_operation_id' => 123]];
    }

    /**
     * @dataProvider detailsWithoutUsableOperationId
     *
     * @param mixed[] $details
     */
    public function testInvoke_whenNoOperationIdIsStored_failsTheRequestWithoutFetching(array $details): void
    {
        $receivedBody = (string) \json_encode(['id' => 'op_other', 'execCode' => '0000', 'orderId' => self::ORDER_NUMBER, 'amount' => 1000]);
        $paymentRequest = $this->paymentRequest($details, $receivedBody);

        $this->operationStatusFetcher->expects(self::never())->method('getOperation');
        $this->expectNoPaymentStateChange();
        $this->logger->expects(self::once())->method('error');
        $paymentRequest->expects(self::once())->method('setResponseData')->with(self::arrayHasKey('error'));
        $this->expectTransition($paymentRequest, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }

    public function testInvoke_whenThePaymentHasNoMethod_throwsWithoutFetching(): void
    {
        $this->paymentRequest(withMethod: false);

        $this->operationStatusFetcher->expects(self::never())->method('getOperation');
        $this->stateMachine->expects(self::never())->method('apply');

        $this->expectException(\LogicException::class);

        $this->handler->__invoke(new NotifyHostedPaymentRequest(null));
    }
}
