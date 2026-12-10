<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\OrderPay\Provider;

use PayPlug\SyliusPayPlugPlugin\OrderPay\Provider\NotifyRefundPaymentProvider;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Symfony\Component\HttpFoundation\Request;

final class NotifyRefundPaymentProviderTest extends TestCase
{
    private PaymentRepositoryInterface&MockObject $paymentRepository;

    private LoggerInterface&MockObject $logger;

    private NotifyRefundPaymentProvider $provider;

    protected function setUp(): void
    {
        $this->paymentRepository = $this->createMock(PaymentRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->provider = new NotifyRefundPaymentProvider($this->paymentRepository, $this->logger);
    }

    public function testGetPayment_resolvesThePaymentFromThePayloadPaymentId(): void
    {
        $method = new PaymentMethod();
        $payment = new Payment();
        $payment->setMethod($method);
        $this->paymentRepository->expects(self::once())->method('findOneByPayPlugPaymentId')->with('pay_1')->willReturn($payment);

        self::assertSame($payment, $this->provider->getPayment($this->refundRequest('pay_1'), $method));
    }

    public function testGetPayment_whenThePaymentIsUnknown_logsTheIdAndThrows(): void
    {
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn(null);

        $this->logger->expects(self::once())->method('warning')
            ->with(self::stringContains('payplug:payment-references:rebuild'), ['payplug_id' => 'pay_1']);
        $this->expectException(\InvalidArgumentException::class);

        $this->provider->getPayment($this->refundRequest('pay_1'), new PaymentMethod());
    }

    public function testGetPayment_whenThePaymentIsUnknown_logsTheIdTruncatedTo64Characters(): void
    {
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn(null);

        $this->logger->expects(self::once())->method('warning')
            ->with(self::anything(), ['payplug_id' => 'pay_' . \str_repeat('x', 60)]);
        $this->expectException(\InvalidArgumentException::class);

        $this->provider->getPayment($this->refundRequest('pay_' . \str_repeat('x', 5000)), new PaymentMethod());
    }

    public function testGetPayment_whenThePaymentBelongsToAnotherMethod_throwsWithoutLoggingAMiss(): void
    {
        $payment = new Payment();
        $payment->setMethod(new PaymentMethod());
        $this->paymentRepository->method('findOneByPayPlugPaymentId')->willReturn($payment);

        $this->logger->expects(self::never())->method('warning');
        $this->expectException(\InvalidArgumentException::class);

        $this->provider->getPayment($this->refundRequest('pay_1'), new PaymentMethod());
    }

    private function refundRequest(string $paymentId): Request
    {
        return Request::create('/payment-methods/payplug', 'POST', [
            'id' => 're_1',
            'object' => 'refund',
            'payment_id' => $paymentId,
            'metadata' => [],
        ]);
    }
}
