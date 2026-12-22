<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Upc;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentUpdateLock;
use PayplugUnifiedCore\Contracts\ILock;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Payment;

final class PaymentUpdateLockTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    public function testUpdatePayment_readsThePaymentAgainAndCommitsItWhileTheLockIsHeld(): void
    {
        self::assertTrue($this->updatePayment($this->paymentUpdateLock()));

        self::assertSame(['acquire key 30', 'begin', 'refresh', 'update', 'flush', 'commit', 'release key'], $this->calls);
    }

    public function testUpdatePayment_whenTheLockIsHeld_leavesThePaymentUntouched(): void
    {
        self::assertFalse($this->updatePayment($this->paymentUpdateLock(acquired: false)));

        self::assertSame(['acquire key 30'], $this->calls);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function failingSteps(): iterable
    {
        yield 'refresh' => ['refresh', ['acquire key 30', 'begin', 'refresh', 'release key']];
        yield 'flush' => ['flush', ['acquire key 30', 'begin', 'refresh', 'update', 'flush', 'release key']];
    }

    /**
     * @dataProvider failingSteps
     *
     * @param list<string> $expectedCalls
     */
    public function testUpdatePayment_whenAStepThrows_releasesTheLock(string $failingStep, array $expectedCalls): void
    {
        try {
            $this->updatePayment($this->paymentUpdateLock(failingStep: $failingStep));
            self::fail('The exception was expected to be thrown again.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failingStep, $exception->getMessage());
        }

        self::assertSame($expectedCalls, $this->calls);
    }

    private function updatePayment(PaymentUpdateLock $paymentUpdateLock): bool
    {
        return $paymentUpdateLock->updatePayment(new Payment(), 'key', function (): void {
            $this->calls[] = 'update';
        });
    }

    private function paymentUpdateLock(bool $acquired = true, ?string $failingStep = null): PaymentUpdateLock
    {
        $lock = $this->createMock(ILock::class);
        $lock->method('acquire')->willReturnCallback(function (string $key, int $ttl) use ($acquired): bool {
            $this->calls[] = \sprintf('acquire %s %d', $key, $ttl);

            return $acquired;
        });
        $lock->method('release')->willReturnCallback(function (string $key): void {
            $this->calls[] = 'release ' . $key;
        });

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(function (callable $operation) use ($entityManager): void {
            $this->calls[] = 'begin';
            $operation($entityManager);
            $entityManager->flush();
            $this->calls[] = 'commit';
        });
        $entityManager->method('refresh')->with(self::isInstanceOf(Payment::class), LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(fn () => $this->runStep('refresh', $failingStep));
        $entityManager->method('flush')->willReturnCallback(fn () => $this->runStep('flush', $failingStep));

        return new PaymentUpdateLock($lock, $entityManager);
    }

    private function runStep(string $step, ?string $failingStep): void
    {
        $this->calls[] = $step;
        if ($step === $failingStep) {
            throw new \RuntimeException($step);
        }
    }
}
