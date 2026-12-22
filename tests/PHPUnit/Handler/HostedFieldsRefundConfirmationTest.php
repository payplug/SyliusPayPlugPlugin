<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Handler;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserterInterface;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Handler\HostedFieldsWebhookNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\RefundPaymentProcessor;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Repository\RefundHistoryRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentUpdateLock;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\RefundCreatorInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\ScopedConfigurationRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\SyliusOrderStateMutator;
use PayplugUnifiedCore\Contracts\ILock;
use PayplugUnifiedCore\Contracts\IPaymentRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Abstraction\StateMachine\SymfonyWorkflowAdapter;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\Payment as BasePayment;
use Sylius\Component\Payment\PaymentTransitions;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\Registry;
use Symfony\Component\Workflow\StateMachine;
use Symfony\Component\Workflow\SupportStrategy\InstanceOfSupportStrategy;
use Symfony\Component\Workflow\Transition;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the handler with the real SyliusOrderStateMutator, a real payment state machine and
 * RefundPaymentProcessor listening to its "refund" transition, as the container wires them.
 */
final class HostedFieldsRefundConfirmationTest extends TestCase
{
    /** @var array<int|null> amount of each refund created on PayPlug */
    private array $createdRefundAmounts = [];

    /**
     * @dataProvider refundAmountProvider
     */
    public function testTreat_onARefundConfirmation_keepsThePaymentCompletedAndCreatesNoRefund(int $refundAmount): void
    {
        $payment = self::completedPayment($this->hostedFieldsMethod(), $refundAmount);

        $operationRepository = $this->createMock(IPaymentRepository::class);
        $operationRepository->expects(self::once())->method('markTreated')->with('op_refund_1');

        $this->handler($payment, $operationRepository)->treat(
            $payment,
            (string) \json_encode(['id' => 'op_refund_1', 'execCode' => '0000', 'orderId' => '000000042', 'amount' => $refundAmount]),
            [],
        );

        self::assertSame([], $this->createdRefundAmounts);
        self::assertSame(PaymentInterface::STATE_COMPLETED, $payment->getState());
        self::assertCount(1, $payment->getDetails()['refunds']);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function refundAmountProvider(): iterable
    {
        yield 'partial refund' => [500];
        yield 'full refund' => [10000];
    }

    private function handler(
        PaymentInterface $payment,
        IPaymentRepository $operationRepository,
    ): HostedFieldsWebhookNotificationHandler {
        $paymentRepository = $this->createMock(PaymentRepositoryInterface::class);
        $paymentRepository->method('find')->with(42)->willReturn($payment);

        $configurationRepository = $this->createMock(ScopedConfigurationRepositoryInterface::class);
        $configurationRepository->method('forPaymentMethod')->willReturnSelf();

        $lock = $this->createMock(ILock::class);
        $lock->method('acquire')->willReturn(true);

        return new HostedFieldsWebhookNotificationHandler(
            $operationRepository,
            new SyliusOrderStateMutator($paymentRepository, $this->stateMachine($lock), new NullLogger()),
            $configurationRepository,
            new PaymentUpdateLock($lock, $this->createMock(EntityManagerInterface::class)),
            new NullLogger(),
            new PayplugCardPersister(
                $this->createMock(FactoryInterface::class),
                $this->createMock(RepositoryInterface::class),
                $this->createMock(CardInserterInterface::class),
            ),
            $this->createMock(OperationStatusFetcherInterface::class),
        );
    }

    private function stateMachine(ILock $lock): SymfonyWorkflowAdapter
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            \sprintf('workflow.%s.completed.%s', PaymentTransitions::GRAPH, PaymentTransitions::TRANSITION_REFUND),
            $this->refundPaymentProcessor($lock)->onRefundCompleteTransitionEvent(...),
        );

        $registry = new Registry();
        $registry->addWorkflow(
            new StateMachine(
                new Definition(
                    [PaymentInterface::STATE_COMPLETED, PaymentInterface::STATE_REFUNDED],
                    [new Transition(PaymentTransitions::TRANSITION_REFUND, PaymentInterface::STATE_COMPLETED, PaymentInterface::STATE_REFUNDED)],
                ),
                new MethodMarkingStore(true, 'state'),
                $dispatcher,
                PaymentTransitions::GRAPH,
            ),
            new InstanceOfSupportStrategy(PaymentInterface::class),
        );

        return new SymfonyWorkflowAdapter($registry);
    }

    private function refundPaymentProcessor(ILock $lock): RefundPaymentProcessor
    {
        $refundCreator = $this->createMock(RefundCreatorInterface::class);
        $refundCreator->method('createRefund')->willReturnCallback(
            function (PaymentMethodInterface $method, string $paymentId, string $orderId, ?int $amount): array {
                $this->createdRefundAmounts[] = $amount;

                return ['status' => 200, 'body' => '{"operationIds":["op_refund_2"]}'];
            },
        );

        return new RefundPaymentProcessor(
            new RequestStack(),
            new NullLogger(),
            $this->createMock(TranslatorInterface::class),
            $this->createMock(RepositoryInterface::class),
            $this->createMock(RefundHistoryRepositoryInterface::class),
            $this->createMock(PayPlugApiClientFactoryInterface::class),
            $refundCreator,
            $lock,
        );
    }

    private function hostedFieldsMethod(): PaymentMethodInterface
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn(PayPlugGatewayFactory::FACTORY_NAME);
        $gatewayConfig->method('getConfig')->willReturn([PayPlugGatewayFactory::HOSTED_FIELDS => true]);

        $method = $this->createMock(PaymentMethodInterface::class);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);

        return $method;
    }

    private static function completedPayment(PaymentMethodInterface $method, int $refundAmount): Payment
    {
        $order = new Order();
        $order->setNumber('000000042');

        $payment = new Payment();
        (new \ReflectionProperty(BasePayment::class, 'id'))->setValue($payment, 42);
        $payment->setOrder($order);
        $payment->setMethod($method);
        $payment->setAmount(10000);
        $payment->setCurrencyCode('EUR');
        $payment->setState(PaymentInterface::STATE_COMPLETED);
        $payment->setDetails([
            'hosted_fields_payment_id' => 'pay_1',
            'hosted_fields_operation_id' => 'op_1',
            'refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => $refundAmount]],
        ]);

        return $payment;
    }
}
