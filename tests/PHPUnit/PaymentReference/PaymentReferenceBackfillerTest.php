<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentReference;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceBackfiller;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceBackfillResult;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSynchronizer;
use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PaymentReferenceBackfillerTest extends TestCase
{
    private Connection&MockObject $connection;

    private LoggerInterface&MockObject $logger;

    /** @var list<list<array{id: int|string, details: string|null}>> */
    private array $batches = [];

    /** @var list<array{sql: string, params: array<mixed>}> */
    private array $paymentQueries = [];

    /** @var array<string, int> reference => payment id, as stored in payplug_payment_reference */
    private array $storedReferences = [];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->connection->method('transactional')->willReturnCallback(static fn (\Closure $func): mixed => $func());
        $this->connection->method('fetchAllAssociative')->willReturnCallback($this->fetchAllAssociative(...));
        $this->connection->method('executeStatement')->willReturnCallback($this->executeStatement(...));
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public static function platforms(): iterable
    {
        yield 'MariaDB' => [new MariaDBPlatform()];
        yield 'PostgreSQL' => [new PostgreSQLPlatform()];
    }

    public function testBackfill_byDefault_wrapsEachBatchInATransaction(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->batches = [
            [['id' => 1, 'details' => '{"payment_id":"pay_1"}'], ['id' => 2, 'details' => '{"payment_id":"pay_2"}']],
            [['id' => 3, 'details' => '{"payment_id":"pay_3"}']],
        ];

        $this->connection->expects(self::exactly(2))->method('transactional');

        $this->backfiller()->backfill(2);
    }

    /**
     * The migration's case: on MySQL and MariaDB, DBAL may still count the transactions of earlier
     * migrations whose DDL committed implicitly, and a new one would become a dangling savepoint.
     */
    public function testBackfill_withoutTransactions_opensNoneAndStillWritesTheReferences(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->batches = [
            [['id' => 1, 'details' => '{"payment_id":"pay_1"}'], ['id' => 2, 'details' => '{"payment_id":"pay_2"}']],
            [['id' => 3, 'details' => '{"payment_id":"pay_3"}']],
        ];

        $this->connection->expects(self::never())->method('transactional');
        $this->connection->expects(self::never())->method('beginTransaction');

        self::assertEquals(new PaymentReferenceBackfillResult(3, 0), $this->backfiller()->backfill(2, useTransactions: false));
        self::assertSame(['pay_1' => 1, 'pay_2' => 2, 'pay_3' => 3], $this->storedReferences);
    }

    /**
     * @dataProvider platforms
     */
    public function testBackfill_readsPayplugPaymentsInIdKeyedBatchesWithPortableSql(AbstractPlatform $platform): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn($platform);
        $this->batches = [
            [['id' => 1, 'details' => '{"payment_id":"pay_1"}'], ['id' => 4, 'details' => '{"payment_id":"pay_4"}']],
            [['id' => '9', 'details' => '{"payment_id":"pay_9"}']],
        ];

        self::assertEquals(new PaymentReferenceBackfillResult(3, 0), $this->backfiller()->backfill(2));

        self::assertCount(2, $this->paymentQueries);
        self::assertSame(['payplug%', 0], $this->paymentQueries[0]['params']);
        self::assertSame(['payplug%', 4], $this->paymentQueries[1]['params']);
        foreach ($this->paymentQueries as $query) {
            self::assertStringContainsString('g.factory_name LIKE ?', $query['sql']);
            self::assertStringContainsString('p.id > ?', $query['sql']);
            self::assertStringContainsString('ORDER BY p.id', $query['sql']);
            self::assertStringContainsString('LIMIT 2', $query['sql']);
            self::assertStringNotContainsString('JSON_', $query['sql']);
            self::assertStringNotContainsString('->>', $query['sql']);
            self::assertStringNotContainsString('CAST(', $query['sql']);
        }
        self::assertSame(['pay_1' => 1, 'pay_4' => 4, 'pay_9' => 9], $this->storedReferences);
    }

    public function testBackfill_recordsTheIdsOfLegacyHostedFieldsAndRefundedPayments(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->batches = [[
            ['id' => 1, 'details' => '{"payment_id":"pay_1","status":"created"}'],
            ['id' => 2, 'details' => '{"hosted_fields_payment_id":"pay_h","hosted_fields_operation_id":"op_1","refunds":[{"id":"ref_1","internal_id":null,"amount":5}]}'],
        ]];

        self::assertEquals(new PaymentReferenceBackfillResult(4, 0), $this->backfiller()->backfill());
        self::assertSame(['pay_1' => 1, 'pay_h' => 2, 'op_1' => 2, 'ref_1' => 2], $this->storedReferences);
    }

    public function testBackfill_skipsRowsWithInvalidOrMissingDetailsWithoutFailing(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->batches = [[
            ['id' => 1, 'details' => '{oops'],
            ['id' => 2, 'details' => null],
            ['id' => 3, 'details' => '"a string"'],
            ['id' => 4, 'details' => '{"payment_id":"pay_4"}'],
        ]];

        $this->logger->expects(self::exactly(2))->method('warning')
            ->with(self::anything(), self::callback(static fn (array $context): bool => \in_array($context['payment_id'], [1, 3], true)));

        self::assertEquals(new PaymentReferenceBackfillResult(1, 2), $this->backfiller()->backfill());
        self::assertSame(['pay_4' => 4], $this->storedReferences);
    }

    public function testBackfill_runTwice_insertsNothingTheSecondTime(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $rows = [['id' => 1, 'details' => '{"payment_id":"pay_1"}'], ['id' => 2, 'details' => '{"payment_id":"pay_2"}']];

        $this->batches = [$rows];
        self::assertEquals(new PaymentReferenceBackfillResult(2, 0), $this->backfiller()->backfill());

        $this->batches = [$rows];
        self::assertEquals(new PaymentReferenceBackfillResult(0, 0), $this->backfiller()->backfill());
    }

    public function testBackfill_withNoPayplugPayment_insertsNothing(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->connection->expects(self::never())->method('executeStatement');

        self::assertEquals(new PaymentReferenceBackfillResult(0, 0), $this->backfiller()->backfill());
    }

    /**
     * About 1M payments must not mean about 1M SELECTs and 2M autocommitted INSERTs in the migration.
     */
    public function testBackfill_queriesAndWritesOncePerBatchNotOncePerPayment(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->batches = [[
            ['id' => 1, 'details' => '{"payment_id":"pay_1","hosted_fields_operation_id":"op_1"}'],
            ['id' => 2, 'details' => '{"payment_id":"pay_2"}'],
            ['id' => 3, 'details' => '{"payment_id":"pay_3","refunds":[{"id":"ref_3"}]}'],
        ]];

        $this->connection->expects(self::exactly(2))->method('fetchAllAssociative');
        $this->connection->expects(self::once())->method('executeStatement');

        self::assertEquals(new PaymentReferenceBackfillResult(5, 0), $this->backfiller()->backfill(useTransactions: false));
    }

    public function testBackfill_countsOncePerPaymentTheReferencesAlreadyRecordedForAnotherPayment(): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->storedReferences = ['pay_1' => 1, 'op_1' => 1];
        $this->batches = [[
            ['id' => 1, 'details' => '{"payment_id":"pay_1","hosted_fields_operation_id":"op_1"}'],
            ['id' => 2, 'details' => '{"payment_id":"pay_1","hosted_fields_operation_id":"op_1","refunds":[{"id":"ref_2"}]}'],
            ['id' => 3, 'details' => '{"payment_id":"pay_3"}'],
        ]];

        self::assertEquals(new PaymentReferenceBackfillResult(2, 1), $this->backfiller()->backfill());
        self::assertSame(['pay_1' => 1, 'op_1' => 1, 'ref_2' => 2, 'pay_3' => 3], $this->storedReferences);
    }

    private function backfiller(): PaymentReferenceBackfiller
    {
        return new PaymentReferenceBackfiller(
            $this->connection,
            new PaymentReferencesResolver(),
            new PaymentReferenceSynchronizer($this->connection, $this->createMock(LoggerInterface::class)),
            $this->logger,
        );
    }

    /**
     * @param array<mixed> $params
     *
     * @return list<array<string, mixed>>
     */
    private function fetchAllAssociative(string $sql, array $params = []): array
    {
        if (\str_contains($sql, 'FROM ' . PaymentReferenceSynchronizer::TABLE)) {
            [$paymentIds, $references] = $params;
            $rows = [];
            foreach ($this->storedReferences as $reference => $ownerId) {
                if (\in_array($ownerId, $paymentIds, true) || \in_array($reference, $references, true)) {
                    $rows[] = ['id' => \crc32($reference), 'reference' => $reference, 'payment_id' => $ownerId];
                }
            }

            return $rows;
        }

        $this->paymentQueries[] = ['sql' => $sql, 'params' => $params];

        return \array_shift($this->batches) ?? [];
    }

    /**
     * @param array<mixed> $params
     */
    private function executeStatement(string $sql, array $params = []): int
    {
        if (\str_starts_with($sql, 'DELETE')) {
            $this->storedReferences = \array_filter(
                $this->storedReferences,
                static fn (string $reference): bool => !\in_array(\crc32($reference), $params[0], true),
                \ARRAY_FILTER_USE_KEY,
            );

            return 1;
        }

        foreach (\array_chunk($params, 2) as [$reference, $paymentId]) {
            $this->storedReferences[$reference] = $paymentId;
        }

        return \count($params) / 2;
    }
}
