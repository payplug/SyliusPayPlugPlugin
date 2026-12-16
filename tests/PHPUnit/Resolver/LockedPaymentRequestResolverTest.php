<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Resolver;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\Resolver\LockedPaymentRequestResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\PaymentBundle\Checker\FinalizedPaymentRequestCheckerInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;

final class LockedPaymentRequestResolverTest extends TestCase
{
    private FinalizedPaymentRequestCheckerInterface&MockObject $finalizedChecker;

    private EntityManagerInterface&MockObject $entityManager;

    private PaymentRequest $paymentRequest;

    private LockedPaymentRequestResolver $resolver;

    protected function setUp(): void
    {
        $payment = new Payment();
        $payment->setOrder(new Order());
        $this->paymentRequest = new PaymentRequest($payment, new PaymentMethod());
        $provider = $this->createMock(PaymentRequestProviderInterface::class);
        $provider->method('provide')->willReturn($this->paymentRequest);
        $this->finalizedChecker = $this->createMock(FinalizedPaymentRequestCheckerInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->resolver = new LockedPaymentRequestResolver($provider, $this->finalizedChecker, new OrderPaymentLocker($this->entityManager));
    }

    public function testReturnsTheRequestOnceItsOrderThenItsPaymentAreLockedAndThePaymentReadAgain(): void
    {
        $calls = [];
        /** @var Payment $payment */
        $payment = $this->paymentRequest->getPayment();
        $this->entityManager->expects(self::once())->method('lock')->with($payment->getOrder(), LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'lock order';
            });
        $this->entityManager->expects(self::once())->method('refresh')->with($payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'refresh payment';
            });

        self::assertSame($this->paymentRequest, $this->resolver->resolve(new CaptureHostedPaymentRequest('hash')));
        self::assertSame(['lock order', 'refresh payment'], $calls);
    }

    public function testReturnsNothingForARequestAlreadyHandled(): void
    {
        $this->finalizedChecker->method('isFinal')->with($this->paymentRequest)->willReturn(true);
        $this->entityManager->expects(self::never())->method('lock');
        $this->entityManager->expects(self::never())->method('refresh');

        self::assertNull($this->resolver->resolve(new CaptureHostedPaymentRequest('hash')));
    }
}
