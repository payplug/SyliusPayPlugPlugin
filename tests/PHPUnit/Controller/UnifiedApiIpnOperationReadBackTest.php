<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller;

use PayPlug\SyliusPayPlugPlugin\Card\CardInserterInterface;
use PayPlug\SyliusPayPlugPlugin\Controller\UnifiedApiIpnAction;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Handler\HostedFieldsWebhookNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\ScopedConfigurationRepositoryInterface;
use PayplugUnifiedCore\Contracts\ILock;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\Contracts\IPaymentRepository;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Runs the webhook route with the real notification handler: the payment outcome applied is the
 * one PayPlug returns for the recorded operation.
 */
final class UnifiedApiIpnOperationReadBackTest extends TestCase
{
    private OperationStatusFetcherInterface&MockObject $operationStatusFetcher;

    private IOrderStateMutator&MockObject $orderStateMutator;

    private UnifiedApiIpnAction $action;

    protected function setUp(): void
    {
        $this->operationStatusFetcher = $this->createMock(OperationStatusFetcherInterface::class);
        $this->orderStateMutator = $this->createMock(IOrderStateMutator::class);

        $configurationRepository = $this->createMock(ScopedConfigurationRepositoryInterface::class);
        $configurationRepository->method('forPaymentMethod')->willReturnSelf();
        $lock = $this->createMock(ILock::class);
        $lock->method('acquire')->willReturn(true);
        $paymentRepository = $this->createMock(PaymentRepositoryInterface::class);
        $paymentRepository->method('findOneByPayPlugPaymentId')->with('pay_1')->willReturn($this->hostedFieldsPayment());

        $this->action = new UnifiedApiIpnAction(
            $this->createMock(LoggerInterface::class),
            new HostedFieldsWebhookNotificationHandler(
                $this->createMock(IPaymentRepository::class),
                $this->orderStateMutator,
                $configurationRepository,
                $lock,
                $this->createMock(LoggerInterface::class),
                new PayplugCardPersister(
                    $this->createMock(FactoryInterface::class),
                    $this->createMock(RepositoryInterface::class),
                    $this->createMock(CardInserterInterface::class),
                ),
                $this->operationStatusFetcher,
            ),
            $paymentRepository,
        );
    }

    public function testInvoke_onAPaidNotificationForAPendingOperation_doesNotCompleteThePayment(): void
    {
        $this->apiReturnsExecCode('0001');

        $this->orderStateMutator->expects(self::never())->method('apply');

        $response = $this->action->__invoke(self::paidNotification());

        self::assertSame(200, $response->getStatusCode());
    }

    public function testInvoke_onAPaidNotificationForARefusedOperation_appliesTheRefusal(): void
    {
        $this->apiReturnsExecCode('4001');

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::FAILED);

        $this->action->__invoke(self::paidNotification());
    }

    public function testInvoke_onAPaidNotificationForAPaidOperation_completesThePayment(): void
    {
        $this->apiReturnsExecCode('0000');

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->action->__invoke(self::paidNotification());
    }

    private function hostedFieldsPayment(): PaymentInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn(PayPlugGatewayFactory::FACTORY_NAME);
        $gatewayConfig->method('getConfig')->willReturn([PayPlugGatewayFactory::HOSTED_FIELDS => true]);
        $method = $this->createMock(PaymentMethodInterface::class);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getAmount')->willReturn(1000);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getDetails')->willReturn([
            'hosted_fields_payment_id' => 'pay_1',
            'hosted_fields_operation_id' => 'op_1',
        ]);

        return $payment;
    }

    private function apiReturnsExecCode(string $execCode): void
    {
        $this->operationStatusFetcher->method('getOperation')->willReturn([
            'status' => 200,
            'body' => self::operation('op_1', $execCode),
        ]);
    }

    private static function paidNotification(): Request
    {
        return Request::create('/payplug/v2/ipn', 'POST', content: self::operation('pay_1', '0000'));
    }

    private static function operation(string $id, string $execCode): string
    {
        return (string) \json_encode(['id' => $id, 'execCode' => $execCode, 'orderId' => '42', 'amount' => 1000]);
    }
}
