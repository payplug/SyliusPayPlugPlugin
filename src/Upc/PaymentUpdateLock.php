<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Upc;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PayplugUnifiedCore\Contracts\ILock;
use Sylius\Component\Core\Model\PaymentInterface;

/**
 * Runs an operation under a lock, always released afterwards. Nothing is run, and false is
 * returned, when the lock is already held.
 */
final class PaymentUpdateLock
{
    private const TTL_SECONDS = 30;

    public function __construct(
        private ILock $lock,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param \Closure(): void $operation
     */
    public function run(string $key, \Closure $operation): bool
    {
        if (!$this->lock->acquire($key, self::TTL_SECONDS)) {
            return false;
        }

        try {
            $operation();
        } finally {
            $this->lock->release($key);
        }

        return true;
    }

    /**
     * The payment is read again once the lock is held and committed before its release, so that
     * $update never works on, nor writes back, details another process has changed since. Its row
     * is locked too: a process may release $key before its own transaction commits, and this read
     * waits for that commit.
     *
     * Unflushed changes to the payment, and to its payment requests (the refresh cascades to them),
     * are lost: call it before making any. Call it outside a transaction: within one, the commit
     * comes after the release, and an exception closes the caller's entity manager.
     *
     * @param \Closure(): void $update
     */
    public function updatePayment(PaymentInterface $payment, string $key, \Closure $update): bool
    {
        return $this->run($key, function () use ($payment, $update): void {
            $this->entityManager->wrapInTransaction(function () use ($payment, $update): void {
                $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
                $update();
            });
        });
    }
}
