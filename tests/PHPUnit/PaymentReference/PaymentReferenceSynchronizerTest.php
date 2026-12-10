<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentReference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSynchronizer;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSyncResult;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PaymentReferenceSynchronizerTest extends TestCase
{
    private const PAYMENT_ID = 7;

    private const INSERT_ONE = 'INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?)';

    private Connection&MockObject $connection;

    private LoggerInterface&MockObject $logger;

    private PaymentReferenceSynchronizer $synchronizer;

    /** @var list<array{sql: string, params: array<mixed>, types: array<mixed>}> */
    private array $statements = [];

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = [], array $types = []): int {
                $this->statements[] = ['sql' => $sql, 'params' => $params, 'types' => $types];

                return 1;
            },
        );

        $this->synchronizer = new PaymentReferenceSynchronizer($this->connection, $this->logger);
    }

    public function testSync_readsThePaymentsRowsAndTheRequestedReferencesInOneQuery(): void
    {
        $this->connection->expects(self::once())->method('fetchAllAssociative')
            ->with(
                self::logicalAnd(
                    self::stringContains('FROM payplug_payment_reference'),
                    self::stringContains('payment_id IN (?)'),
                    self::stringContains('reference IN (?)'),
                ),
                [[self::PAYMENT_ID], ['pay_1', 'ref_1']],
                [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
            )
            ->willReturn([]);

        $this->synchronizer->sync(self::PAYMENT_ID, ['pay_1', 'ref_1']);
    }

    public function testSync_insertsEveryMissingReferenceInOneStatement(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([]);

        self::assertEquals(new PaymentReferenceSyncResult(2, 0), $this->synchronizer->sync(self::PAYMENT_ID, ['pay_1', 'ref_1']));
        self::assertSame([[
            'sql' => 'INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?), (?, ?)',
            'params' => ['pay_1', self::PAYMENT_ID, 'ref_1', self::PAYMENT_ID],
            'types' => [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
        ]], $this->statements);
    }

    public function testSync_whenAlreadyInSync_writesNothing(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'reference' => 'pay_1', 'payment_id' => self::PAYMENT_ID],
        ]);

        self::assertEquals(new PaymentReferenceSyncResult(0, 0), $this->synchronizer->sync(self::PAYMENT_ID, ['pay_1']));
        self::assertSame([], $this->statements);
    }

    /**
     * PostgreSQL returns integer columns as integers, the MySQL drivers may return them as strings.
     */
    public function testSync_withThePaymentIdReturnedAsAString_stillRecognisesItsOwnRows(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => '1', 'reference' => 'pay_1', 'payment_id' => (string) self::PAYMENT_ID],
        ]);

        $this->logger->expects(self::never())->method('warning');

        self::assertEquals(new PaymentReferenceSyncResult(0, 0), $this->synchronizer->sync(self::PAYMENT_ID, ['pay_1']));
        self::assertSame([], $this->statements);
    }

    /**
     * An aborted and recreated legacy payment replaces its payment_id: the old id must stop
     * resolving it, as it no longer appears in its details.
     */
    public function testSync_removesTheReferencesNoLongerInTheDetails(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 4, 'reference' => 'pay_old', 'payment_id' => self::PAYMENT_ID],
        ]);

        self::assertEquals(new PaymentReferenceSyncResult(1, 0), $this->synchronizer->sync(self::PAYMENT_ID, ['pay_new']));
        self::assertSame([
            ['sql' => 'DELETE FROM payplug_payment_reference WHERE id IN (?)', 'params' => [[4]], 'types' => [ArrayParameterType::INTEGER]],
            ['sql' => self::INSERT_ONE, 'params' => ['pay_new', self::PAYMENT_ID], 'types' => [ParameterType::STRING, ParameterType::INTEGER]],
        ], $this->statements);
    }

    public function testSync_withNoReferenceLeft_deletesAllTheRowsOfThePaymentInOneStatement(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 4, 'reference' => 'pay_1', 'payment_id' => self::PAYMENT_ID],
            ['id' => 5, 'reference' => 'op_1', 'payment_id' => self::PAYMENT_ID],
        ]);

        self::assertEquals(new PaymentReferenceSyncResult(0, 0), $this->synchronizer->sync(self::PAYMENT_ID, []));
        self::assertCount(1, $this->statements);
        self::assertSame([[4, 5]], $this->statements[0]['params']);
    }

    public function testSync_neverReassignsAReferenceOwnedByAnotherPayment(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'reference' => 'pay_1', 'payment_id' => 9],
        ]);

        $this->logger->expects(self::once())->method('warning')
            ->with(self::anything(), self::callback(
                static fn (array $context): bool => self::PAYMENT_ID === $context['payment_id'] && 9 === $context['owner_payment_id'],
            ));

        self::assertEquals(new PaymentReferenceSyncResult(0, 1), $this->synchronizer->sync(self::PAYMENT_ID, ['pay_1']));
        self::assertSame([], $this->statements);
    }

    /**
     * A case-insensitive MySQL collation returns pay_ABC for pay_abc, and would reject inserting
     * pay_abc next to it through the unique index.
     */
    public function testSync_skipsAReferenceDifferingOnlyByCaseFromAnotherPaymentsOne(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 1, 'reference' => 'pay_ABC', 'payment_id' => 9],
        ]);

        $this->logger->expects(self::once())->method('warning');

        self::assertEquals(new PaymentReferenceSyncResult(1, 1), $this->synchronizer->sync(self::PAYMENT_ID, ['pay_abc', 'op_1']));
        self::assertCount(1, $this->statements);
        self::assertSame(['op_1', self::PAYMENT_ID], $this->statements[0]['params']);
    }

    public function testSyncMany_withNoPayment_runsNoQuery(): void
    {
        $this->connection->expects(self::never())->method('fetchAllAssociative');

        self::assertSame([], $this->synchronizer->syncMany([]));
        self::assertSame([], $this->statements);
    }

    public function testSyncMany_readsOnceAndWritesOnceForTheWholeBatch(): void
    {
        $this->connection->expects(self::once())->method('fetchAllAssociative')
            ->with(self::anything(), [[1, 2, 3], ['pay_1', 'op_1', 'pay_2', 'pay_3']])
            ->willReturn([
                ['id' => 10, 'reference' => 'pay_1', 'payment_id' => 1],
                ['id' => 11, 'reference' => 'pay_old', 'payment_id' => 2],
            ]);

        self::assertEquals([
            1 => new PaymentReferenceSyncResult(1, 0),
            2 => new PaymentReferenceSyncResult(1, 0),
            3 => new PaymentReferenceSyncResult(1, 0),
        ], $this->synchronizer->syncMany([1 => ['pay_1', 'op_1'], 2 => ['pay_2'], 3 => ['pay_3']]));

        self::assertCount(2, $this->statements);
        self::assertSame([[11]], $this->statements[0]['params']);
        self::assertSame('INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?), (?, ?), (?, ?)', $this->statements[1]['sql']);
        self::assertSame(['op_1', 1, 'pay_2', 2, 'pay_3', 3], $this->statements[1]['params']);
    }

    /**
     * Same outcome as syncing each payment on its own, in order: the first one gets the id.
     */
    public function testSyncMany_whenTwoPaymentsOfTheBatchHoldTheSameId_givesItToTheFirstOnly(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([]);

        $this->logger->expects(self::once())->method('warning')
            ->with(self::anything(), self::callback(
                static fn (array $context): bool => 2 === $context['payment_id'] && 1 === $context['owner_payment_id'],
            ));

        self::assertEquals([
            1 => new PaymentReferenceSyncResult(1, 0),
            2 => new PaymentReferenceSyncResult(1, 1),
        ], $this->synchronizer->syncMany([1 => ['pay_1'], 2 => ['PAY_1', 'ref_2']]));
        self::assertSame(['pay_1', 1, 'ref_2', 2], $this->statements[0]['params']);
    }

    /**
     * Payment 1 drops pay_x in this batch, so payment 2, synced after it, may take it.
     */
    public function testSyncMany_letsALaterPaymentTakeAnIdAnEarlierOneOfTheBatchDropped(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([
            ['id' => 10, 'reference' => 'pay_x', 'payment_id' => 1],
        ]);

        $this->logger->expects(self::never())->method('warning');

        self::assertEquals([
            1 => new PaymentReferenceSyncResult(0, 0),
            2 => new PaymentReferenceSyncResult(1, 0),
        ], $this->synchronizer->syncMany([1 => [], 2 => ['pay_x']]));
        self::assertSame('DELETE FROM payplug_payment_reference WHERE id IN (?)', $this->statements[0]['sql']);
        self::assertSame(['pay_x', 2], $this->statements[1]['params']);
    }

    public function testSyncMany_splitsTheInsertsInStatementsOf500Rows(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([]);

        $referencesByPaymentId = [];
        for ($paymentId = 1; $paymentId <= 501; ++$paymentId) {
            $referencesByPaymentId[$paymentId] = ['pay_' . $paymentId];
        }

        $this->synchronizer->syncMany($referencesByPaymentId);

        self::assertCount(2, $this->statements);
        self::assertCount(1000, $this->statements[0]['params']);
        self::assertSame(['pay_501', 501], $this->statements[1]['params']);
    }
}
