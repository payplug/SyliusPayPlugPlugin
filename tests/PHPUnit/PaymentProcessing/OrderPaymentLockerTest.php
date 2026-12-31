<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentProcessing;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;

final class OrderPaymentLockerTest extends TestCase
{
    public function testTheOrderIsLockedBeforeThePaymentIsLockedAndReadAgain(): void
    {
        $order = new Order();
        $payment = new Payment();
        $payment->setOrder($order);
        $calls = [];
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('lock')->with($order, LockMode::PESSIMISTIC_WRITE)->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'lock order';
        });
        $entityManager->method('refresh')->with($payment, LockMode::PESSIMISTIC_WRITE)->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'refresh payment';
        });

        (new OrderPaymentLocker($entityManager))->lock($payment);

        self::assertSame(['lock order', 'refresh payment'], $calls);
    }
}
