<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use PayplugUnifiedCore\Contracts\IPaymentRepository;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Exceptions\PaymentNotFoundException;

/**
 * Pins how `payplug_upc_operation.operation_id` compares case on each engine, through the UPC
 * repository adapter that keeps webhook processing idempotent, and its unique index.
 *
 * MySQL/MariaDB (`utf8_unicode_ci`) ignores case for both; PostgreSQL is case-sensitive for both.
 *
 * @group database
 */
final class PayPlugOperationCaseSensitivityTest extends DatabaseTestCase
{
    private IPaymentRepository $operationRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $operationRepository = self::getContainer()->get(IPaymentRepository::class);
        self::assertInstanceOf(IPaymentRepository::class, $operationRepository);
        $this->operationRepository = $operationRepository;
    }

    public function testGetByOperationId_withTheStoredCase_findsTheOperation(): void
    {
        $this->insertOperation('op_AbC1_' . $this->suffix);

        $operation = $this->operationRepository->getByOperationId('op_AbC1_' . $this->suffix);

        self::assertSame('op_AbC1_' . $this->suffix, $operation->operationId);
    }

    public function testGetByOperationId_withAnotherCase_findsTheOperationOnMySql(): void
    {
        if ($this->isPostgreSql()) {
            self::markTestSkipped('MySQL/MariaDB only: PostgreSQL compares operation_id case-sensitively.');
        }
        $this->insertOperation('op_AbC1_' . $this->suffix);

        $operation = $this->operationRepository->getByOperationId('op_abc1_' . $this->suffix);

        self::assertSame('op_AbC1_' . $this->suffix, $operation->operationId);
    }

    public function testGetByOperationId_withAnotherCase_findsNothingOnPostgreSql(): void
    {
        if (!$this->isPostgreSql()) {
            self::markTestSkipped('PostgreSQL only: MySQL/MariaDB compare operation_id case-insensitively.');
        }
        $this->insertOperation('op_AbC1_' . $this->suffix);

        $this->expectException(PaymentNotFoundException::class);

        $this->operationRepository->getByOperationId('op_abc1_' . $this->suffix);
    }

    public function testInsert_withTheSameOperationId_isRejected(): void
    {
        $this->insertOperation('op_Dup_' . $this->suffix);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->insertOperation('op_Dup_' . $this->suffix);
    }

    public function testInsert_withTheSameOperationIdInAnotherCase_isRejectedOnMySql(): void
    {
        if ($this->isPostgreSql()) {
            self::markTestSkipped('MySQL/MariaDB only: the PostgreSQL unique index on operation_id is case-sensitive.');
        }
        $this->insertOperation('op_Dup_' . $this->suffix);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->insertOperation('op_dup_' . $this->suffix);
    }

    public function testInsert_withTheSameOperationIdInAnotherCase_isAcceptedOnPostgreSql(): void
    {
        if (!$this->isPostgreSql()) {
            self::markTestSkipped('PostgreSQL only: the MySQL/MariaDB unique index on operation_id ignores case.');
        }
        $this->insertOperation('op_Dup_' . $this->suffix);

        $this->insertOperation('op_dup_' . $this->suffix);

        self::assertSame(2, $this->fetchInt(
            'SELECT COUNT(*) FROM payplug_upc_operation WHERE LOWER(operation_id) = LOWER(?)',
            ['op_dup_' . $this->suffix],
        ));
    }

    private function insertOperation(string $operationId): void
    {
        $this->insertRow('payplug_upc_operation', [
            'order_id' => 'order_' . $this->suffix,
            'operation_id' => $operationId,
            'exec_code' => '0000',
            'outcome' => PaymentOutcome::PAID,
            'amount' => 1000,
            'treated' => false,
            'created_at' => new \DateTimeImmutable(),
        ], ['treated' => Types::BOOLEAN, 'created_at' => Types::DATETIME_IMMUTABLE]);
    }
}
