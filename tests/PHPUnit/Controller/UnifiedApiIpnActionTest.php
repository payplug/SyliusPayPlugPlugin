<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller;

use PayPlug\SyliusPayPlugPlugin\Controller\UnifiedApiIpnAction;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Handler\HostedFieldsWebhookNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepositoryInterface;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Exceptions\InvalidNotificationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\HttpFoundation\Request;

final class UnifiedApiIpnActionTest extends TestCase
{
    private LoggerInterface&MockObject $logger;

    private HostedFieldsWebhookNotificationHandler&MockObject $hostedFieldsWebhookNotificationHandler;

    private PaymentRepositoryInterface&MockObject $paymentRepository;

    private UnifiedApiIpnAction $action;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->hostedFieldsWebhookNotificationHandler = $this->createMock(HostedFieldsWebhookNotificationHandler::class);
        $this->paymentRepository = $this->createMock(PaymentRepositoryInterface::class);

        $this->action = new UnifiedApiIpnAction(
            $this->logger,
            $this->hostedFieldsWebhookNotificationHandler,
            $this->paymentRepository,
        );
    }

    private function paymentWithGatewayConfig(bool $hostedFields): PaymentInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn(PayPlugGatewayFactory::FACTORY_NAME);
        $gatewayConfig->method('getConfig')->willReturn([PayPlugGatewayFactory::HOSTED_FIELDS => $hostedFields]);

        $method = $this->createMock(PaymentMethodInterface::class);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($method);

        return $payment;
    }

    public function testInvoke_forAHostedFieldsPayment_delegatesToTheWebhookNotificationHandler(): void
    {
        $payment = $this->paymentWithGatewayConfig(hostedFields: true);
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->with('pay_1')->willReturn($payment);

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1', 'execCode' => '0000']));
        $request->headers->set('Authorization', 'Bearer shared-secret');

        $this->hostedFieldsWebhookNotificationHandler->expects(self::once())->method('treatReceivedNotification')
            ->with($payment, $request->getContent(), self::callback(static fn (array $headers): bool => 'Bearer shared-secret' === ($headers['authorization'] ?? null)));

        $response = $this->action->__invoke($request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testInvoke_forAHostedFieldsPayment_whenNotificationIsInvalid_logsAndStillReturns200(): void
    {
        $payment = $this->paymentWithGatewayConfig(hostedFields: true);
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn($payment);
        $this->hostedFieldsWebhookNotificationHandler->method('treatReceivedNotification')->willThrowException(new InvalidNotificationException('boom'));

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1']));

        $this->logger->expects(self::once())->method('error');

        $response = $this->action->__invoke($request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testInvoke_whenTheOperationCannotBeRead_logsAndReturnsServiceUnavailable(): void
    {
        $payment = $this->paymentWithGatewayConfig(hostedFields: true);
        $payment->method('getId')->willReturn(42);
        $payment->method('getDetails')->willReturn(['hosted_fields_operation_id' => 'op_1']);
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn($payment);
        $this->hostedFieldsWebhookNotificationHandler->method('treatReceivedNotification')->willThrowException(new ApiException('unusable', 0, new \RuntimeException('malformed body')));

        $this->logger->expects(self::once())->method('error')->with(self::anything(), [
            'sylius_payment_id' => 42,
            'hosted_fields_operation_id' => 'op_1',
            'error' => 'unusable',
            'cause' => 'malformed body',
        ]);

        $response = $this->action->__invoke(Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1'])));

        self::assertSame(503, $response->getStatusCode());
    }

    public function testInvoke_forANonUnifiedApiPayment_returnsUnauthorizedWithoutCallingTheWebhookNotificationHandler(): void
    {
        $payment = $this->paymentWithGatewayConfig(hostedFields: false);
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn($payment);

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1']));

        $this->hostedFieldsWebhookNotificationHandler->expects(self::never())->method('treatReceivedNotification');

        $response = $this->action->__invoke($request);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testInvoke_whenPaymentIsNotFound_returnsUnauthorized(): void
    {
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn(null);

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1']));

        $response = $this->action->__invoke($request);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testInvoke_whenBodyHasNoId_returnsUnauthorized(): void
    {
        $this->paymentRepository->expects(self::never())->method('findOneByPayPlugPaymentId');

        $request = Request::create('/payplug/v2/ipn', 'POST', content: '{}');

        $response = $this->action->__invoke($request);

        self::assertSame(401, $response->getStatusCode());
    }

    /**
     * PayPlug's webhook can be delivered before CaptureHostedPaymentRequestHandler's own
     * hosted_fields_payment_id/hosted_fields_operation_id write has committed (Sylius's
     * doctrine_transaction messenger middleware only commits once that whole handler returns) —
     * findOneByPayPlugPaymentId() briefly returns null for a payment that does exist.
     */
    public function testInvoke_whenPaymentNotYetVisibleOnFirstLookup_retriesAndStillDelegatesToTheWebhookNotificationHandler(): void
    {
        $payment = $this->paymentWithGatewayConfig(hostedFields: true);
        $this->paymentRepository->expects(self::exactly(3))->method('findOneByPayPlugPaymentId')
            ->with('pay_1')
            ->willReturnOnConsecutiveCalls(null, null, $payment);

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1', 'execCode' => '0000']));

        $this->hostedFieldsWebhookNotificationHandler->expects(self::once())->method('treatReceivedNotification')
            ->with($payment, $request->getContent(), self::isType('array'));

        $response = $this->action->__invoke($request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testInvoke_whenPaymentNeverBecomesVisible_logsTheUnresolvedIdOnce(): void
    {
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn(null);

        $this->logger->expects(self::once())->method('warning')
            ->with(self::stringContains('payplug:payment-references:rebuild'), ['payplug_id' => 'op_1']);

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'op_1', 'token' => 'tok_secret']));

        $this->action->__invoke($request);
    }

    public function testInvoke_whenPaymentNeverBecomesVisible_logsTheIdTruncatedTo64Characters(): void
    {
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn(null);

        $this->logger->expects(self::once())->method('warning')
            ->with(self::anything(), ['payplug_id' => 'op_' . \str_repeat('x', 61)]);

        $this->action->__invoke(Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'op_' . \str_repeat('x', 5000)])));
    }

    public function testInvoke_whenBodyHasNoId_logsNothing(): void
    {
        $this->logger->expects(self::never())->method('warning');

        $this->action->__invoke(Request::create('/payplug/v2/ipn', 'POST', content: '{}'));
    }

    public function testInvoke_whenPaymentNeverBecomesVisible_stopsRetryingAndReturnsUnauthorized(): void
    {
        $this->paymentRepository->expects(self::exactly(4))->method('findOneByPayPlugPaymentId')->with('pay_1')->willReturn(null);

        $request = Request::create('/payplug/v2/ipn', 'POST', content: \json_encode(['id' => 'pay_1']));

        $this->hostedFieldsWebhookNotificationHandler->expects(self::never())->method('treatReceivedNotification');

        $response = $this->action->__invoke($request);

        self::assertSame(401, $response->getStatusCode());
    }
}
