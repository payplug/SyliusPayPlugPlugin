<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserter;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;

/**
 * @group database
 */
final class CardInserterTest extends DatabaseTestCase
{
    /** Bounds each wait on the concurrent process: its output, its lock wait, its exit. */
    private const CONCURRENT_TIMEOUT_SECONDS = 30;

    private const SIGKILL = 9;

    private CustomerInterface $customer;

    private PaymentMethodInterface $paymentMethod;

    private string $alias;

    private CardInserter $inserter;

    protected function setUp(): void
    {
        parent::setUp();

        $customer = $this->entityManager->find(CustomerInterface::class, $this->createCustomer());
        self::assertInstanceOf(CustomerInterface::class, $customer);
        $this->customer = $customer;
        $paymentMethod = $this->entityManager->find(PaymentMethodInterface::class, $this->createPaymentMethod());
        self::assertInstanceOf(PaymentMethodInterface::class, $paymentMethod);
        $this->paymentMethod = $paymentMethod;
        $this->alias = 'alias_' . $this->suffix;

        $managerRegistry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);
        $this->inserter = new CardInserter($managerRegistry);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->delete('payplug_cards', ['external_id' => $this->alias]);

        parent::tearDown();
    }

    public function testInsertIfAbsent_withANewAlias_storesTheCard(): void
    {
        self::assertTrue($this->inserter->insertIfAbsent($this->card(true, 'VISA')));

        $row = $this->connection->fetchAssociative(
            'SELECT last4, country, exp_month, exp_year, brand, is_live, customer_id FROM payplug_cards WHERE external_id = ?',
            [$this->alias],
        );
        self::assertIsArray($row);
        self::assertSame('4242', $row['last4']);
        self::assertSame('FR', $row['country']);
        self::assertSame(12, (int) $row['exp_month']);
        self::assertSame(2030, (int) $row['exp_year']);
        self::assertSame('VISA', $row['brand']);
        self::assertTrue($this->connection->convertToPHPValue($row['is_live'], Types::BOOLEAN));
        self::assertSame($this->customer->getId(), (int) $row['customer_id']);
        self::assertTrue($this->entityManager->isOpen());
    }

    public function testInsertIfAbsent_withAnAlreadyStoredAlias_keepsTheStoredCard(): void
    {
        self::assertTrue($this->inserter->insertIfAbsent($this->card(false, 'VISA')));

        self::assertFalse($this->inserter->insertIfAbsent($this->card(false, 'MASTERCARD')));

        self::assertSame(1, $this->countCards());
        self::assertSame('VISA', $this->connection->fetchOne('SELECT brand FROM payplug_cards WHERE external_id = ?', [$this->alias]));
    }

    public function testInsertIfAbsent_withTheSameAliasInTheOtherMode_storesASecondCard(): void
    {
        self::assertTrue($this->inserter->insertIfAbsent($this->card(false, 'VISA')));

        self::assertTrue($this->inserter->insertIfAbsent($this->card(true, 'VISA')));

        self::assertSame(2, $this->countCards());
    }

    public function testInsertIfAbsent_withADuplicateInsideAnOpenTransaction_leavesTheTransactionCommittable(): void
    {
        self::assertTrue($this->inserter->insertIfAbsent($this->card(false, 'VISA')));
        $firstName = 'Paid ' . $this->suffix;

        $this->connection->beginTransaction();
        $this->customer->setFirstName($firstName);
        self::assertFalse($this->inserter->insertIfAbsent($this->card(false, 'MASTERCARD')));
        self::assertSame(1, $this->fetchInt('SELECT 1'));
        $this->entityManager->flush();
        $this->connection->commit();

        self::assertTrue($this->entityManager->isOpen());
        self::assertSame($firstName, $this->connection->fetchOne('SELECT first_name FROM sylius_customer WHERE id = ?', [$this->customer->getId()]));
        self::assertSame(1, $this->countCards());
    }

    public function testInsertIfAbsent_whenAnotherConnectionCommittedTheAliasDuringTheTransaction_returnsFalse(): void
    {
        $this->connection->beginTransaction();
        self::assertSame(0, $this->countCards());

        [$process, $pipes] = $this->startConcurrentInsert();

        try {
            $this->assertConcurrentOutput("ready\ntrue\n", $this->readOutput($pipes[1], true), $process, $pipes);
        } finally {
            $exitCode = $this->closeConcurrentInsert($process, $pipes);
        }
        self::assertSame(0, $exitCode);

        self::assertFalse($this->inserter->insertIfAbsent($this->card(false, 'VISA')));
        $this->connection->commit();

        self::assertSame(1, $this->countCards());
        self::assertSame('MASTERCARD', $this->connection->fetchOne('SELECT brand FROM payplug_cards WHERE external_id = ?', [$this->alias]));
    }

    public function testInsertIfAbsent_concurrentlyForTheSameAlias_waitsForTheFirstCommitThenReturnsFalse(): void
    {
        $this->connection->beginTransaction();
        self::assertTrue($this->inserter->insertIfAbsent($this->card(false, 'VISA')));

        [$process, $pipes] = $this->startConcurrentInsert();

        try {
            $this->assertConcurrentOutput("ready\n", $this->readOutput($pipes[1], false), $process, $pipes);
            self::assertTrue($this->waitForALockWait(), 'The concurrent insert never waited on a lock.');
            self::assertTrue(proc_get_status($process)['running'], 'The concurrent insert ended before the open transaction.');

            $this->connection->commit();

            $this->assertConcurrentOutput("false\n", $this->readOutput($pipes[1], true), $process, $pipes);
        } finally {
            $exitCode = $this->closeConcurrentInsert($process, $pipes);
        }

        self::assertSame(0, $exitCode);
        self::assertSame(1, $this->countCards());
        self::assertSame('VISA', $this->connection->fetchOne('SELECT brand FROM payplug_cards WHERE external_id = ?', [$this->alias]));
    }

    public function testInsertIfAbsent_withAnUnknownCustomer_throwsTheForeignKeyViolation(): void
    {
        $unknownCustomer = $this->createMock(CustomerInterface::class);
        $unknownCustomer->method('getId')->willReturn($this->fetchInt('SELECT MAX(id) FROM sylius_customer') + 1000);
        $card = $this->card(false, 'VISA')->setCustomer($unknownCustomer);

        $this->expectException(ForeignKeyConstraintViolationException::class);

        $this->inserter->insertIfAbsent($card);
    }

    /**
     * Starts bin/insert_card.php, which inserts a MASTERCARD card for the alias through
     * CardInserter on a connection of its own.
     *
     * @return array{resource, array<int, resource>}
     */
    private function startConcurrentInsert(): array
    {
        $process = proc_open(
            [
                \PHP_BINARY, '-d', 'memory_limit=-1', __DIR__ . '/bin/insert_card.php',
                (string) $this->customer->getId(), (string) $this->paymentMethod->getId(), $this->alias,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['APP_ENV' => 'test']),
        );
        self::assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return [$process, $pipes];
    }

    /**
     * Reads the non-blocking pipe until a full line, or its end, is read, or until the timeout.
     *
     * @param resource $pipe
     */
    private function readOutput($pipe, bool $untilEnd): string
    {
        $output = '';
        $deadline = microtime(true) + self::CONCURRENT_TIMEOUT_SECONDS;
        while (($remaining = $deadline - microtime(true)) > 0) {
            $read = [$pipe];
            $write = $except = null;
            if (0 === stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000))) {
                continue;
            }
            $chunk = fread($pipe, 8192);
            if (false === $chunk || '' === $chunk) {
                if (feof($pipe)) {
                    return $output;
                }

                continue;
            }
            $output .= $chunk;
            if (!$untilEnd && str_contains($output, "\n")) {
                return $output;
            }
        }

        return $output;
    }

    /**
     * Polls, on a connection of its own, for another session of the test database waiting on a
     * lock: the concurrent INSERT blocked on the unique index by this test's open transaction.
     */
    private function waitForALockWait(): bool
    {
        $monitor = DriverManager::getConnection($this->connection->getParams());
        $sql = $this->isPostgreSql()
            ? "SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND pid <> pg_backend_pid() AND wait_event_type = 'Lock'"
            : "SELECT COUNT(*) FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'";
        $deadline = microtime(true) + self::CONCURRENT_TIMEOUT_SECONDS;

        try {
            do {
                if (0 < (int) $monitor->fetchOne($sql)) {
                    return true;
                }
                usleep(50_000);
            } while (microtime(true) < $deadline);

            return false;
        } finally {
            $monitor->close();
        }
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function closeConcurrentInsert($process, array $pipes): int
    {
        $deadline = microtime(true) + self::CONCURRENT_TIMEOUT_SECONDS;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
            usleep(10_000);
        }
        if ($status['running']) {
            proc_terminate($process, self::SIGKILL);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $status['running'] ? -1 : $status['exitcode'];
    }

    /**
     * Its standard error is read only on a mismatch, once the process is killed: reading it
     * earlier would wait for a process that may itself be waiting for this test's transaction.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function assertConcurrentOutput(string $expected, string $actual, $process, array $pipes): void
    {
        if ($expected === $actual) {
            $this->addToAssertionCount(1);

            return;
        }
        proc_terminate($process, self::SIGKILL);
        self::fail(sprintf(
            "bin/insert_card.php printed %s instead of %s within %d s.\n%s",
            var_export($actual, true),
            var_export($expected, true),
            self::CONCURRENT_TIMEOUT_SECONDS,
            $this->readOutput($pipes[2], true),
        ));
    }

    private function card(bool $isLive, string $brand): Card
    {
        return (new Card())
            ->setExternalId($this->alias)
            ->setLast4('4242')
            ->setCountryCode('FR')
            ->setExpirationMonth(12)
            ->setExpirationYear(2030)
            ->setBrand($brand)
            ->setIsLive($isLive)
            ->setCustomer($this->customer)
            ->setPaymentMethod($this->paymentMethod);
    }

    private function countCards(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM payplug_cards WHERE external_id = ?', [$this->alias]);
    }
}
