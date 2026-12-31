<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentProcessing;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\PaymentInterface;

/**
 * Locks a payment whose outcome is about to be applied, and reads it again. The rows stay locked until
 * the transaction of the payment request bus commits.
 *
 * The order is always locked first: applying an outcome writes both rows, and Doctrine writes them in
 * the order they were loaded, so two requests handling the same payment could otherwise deadlock.
 */
final class OrderPaymentLocker
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function lock(PaymentInterface $payment): void
    {
        $order = $payment->getOrder() ?? throw new \LogicException('Order not found for payment');
        $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
        $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
    }
}
