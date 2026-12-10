<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\IntegerType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Types;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20261209120000;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261209120000.php';

final class Version20261209120000Test extends TestCase
{
    private Connection&MockObject $connection;

    private AbstractSchemaManager&MockObject $schemaManager;

    protected function setUp(): void
    {
        $this->schemaManager = $this->createMock(AbstractSchemaManager::class);
        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('createSchemaManager')->willReturn($this->schemaManager);
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->connection->method('transactional')->willReturnCallback(static fn (\Closure $func): mixed => $func());
    }

    public function testUp_createsTheReferenceTableWithItsLookupIndexAndPaymentForeignKey(): void
    {
        $schema = $this->schemaWithPaymentTable();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_payment_reference');
        self::assertTrue($table->getColumn('id')->getAutoincrement());
        self::assertSame(['id'], $table->getPrimaryKey()?->getColumns());
        self::assertInstanceOf(StringType::class, $table->getColumn('reference')->getType());
        self::assertSame(255, $table->getColumn('reference')->getLength());
        self::assertTrue($table->getColumn('reference')->getNotnull());
        self::assertInstanceOf(IntegerType::class, $table->getColumn('payment_id')->getType());
        self::assertTrue($table->getColumn('payment_id')->getNotnull());

        $lookupIndex = $table->getIndex('UNIQ_payplug_payment_reference_reference');
        self::assertTrue($lookupIndex->isUnique());
        self::assertSame(['reference'], $lookupIndex->getColumns());
        self::assertSame(['payment_id'], $table->getIndex('idx_payplug_payment_reference_payment_id')->getColumns());

        $foreignKeys = \array_values($table->getForeignKeys());
        self::assertCount(1, $foreignKeys);
        self::assertSame('sylius_payment', $foreignKeys[0]->getForeignTableName());
        self::assertSame(['payment_id'], $foreignKeys[0]->getLocalColumns());
        self::assertSame(['id'], $foreignKeys[0]->getForeignColumns());
        self::assertSame('CASCADE', $foreignKeys[0]->onDelete());
    }

    /**
     * Raw SQL added with addSql() runs before the schema changes, and would tie the migration to
     * one database: the table is described through the Schema API only.
     */
    /**
     * On MySQL and MariaDB the CREATE TABLE commits implicitly: a migration-wide transaction would
     * leave the backfill's batch transactions nesting savepoints in a transaction that is gone.
     */
    public function testIsTransactional_returnsFalse(): void
    {
        self::assertFalse($this->migration()->isTransactional());
    }

    public function testUp_whenTheTableAlreadyExists_leavesTheSchemaUnchanged(): void
    {
        $schema = $this->schemaWithPaymentTable();
        $schema->createTable('payplug_payment_reference')->addColumn('id', Types::INTEGER);
        $before = clone $schema;

        $this->migration()->up($schema);

        self::assertEquals($before, $schema);
    }

    public function testUp_addsNoRawSql(): void
    {
        $migration = $this->migration();

        $migration->up($this->schemaWithPaymentTable());

        self::assertSame([], $migration->getSql());
    }

    public function testUp_producesValidSqlOnMariaDbAndPostgreSql(): void
    {
        $schema = $this->schemaWithPaymentTable();
        $this->migration()->up($schema);
        $table = $schema->getTable('payplug_payment_reference');

        foreach ([new MariaDBPlatform(), new PostgreSQLPlatform()] as $platform) {
            // getCreateTablesSQL() exists in DBAL 3 and 4 and includes the foreign keys in both.
            $sql = \implode("\n", $platform->getCreateTablesSQL([$table]));

            self::assertStringContainsString('CREATE TABLE payplug_payment_reference', $sql);
            self::assertStringContainsString('UNIQUE INDEX UNIQ_payplug_payment_reference_reference', $sql);
            self::assertStringContainsString('REFERENCES sylius_payment (id)', $sql);
            self::assertStringContainsString('ON DELETE CASCADE', $sql);
        }
    }

    /**
     * postUp also runs on --dry-run, when the table was not created.
     */
    public function testPostUp_whenTheTableDoesNotExist_skipsTheBackfill(): void
    {
        $this->schemaManager->method('tablesExist')->with(['payplug_payment_reference'])->willReturn(false);

        $this->connection->expects(self::never())->method('fetchAllAssociative');

        $this->migration()->postUp(new Schema());
    }

    public function testPostUp_whenTheTableExists_backfillsTheExistingPayplugPayments(): void
    {
        $this->schemaManager->method('tablesExist')->willReturn(true);
        $this->connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => \str_contains($sql, 'FROM sylius_payment p') ? [['id' => 3, 'details' => '{"payment_id":"pay_3"}']] : [],
        );

        $this->connection->expects(self::once())->method('executeStatement')
            ->with('INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?)', ['pay_3', 3])
            ->willReturn(1);

        $this->migration()->postUp(new Schema());
    }

    public function testPostUp_backfillsWithoutOpeningATransaction(): void
    {
        $this->schemaManager->method('tablesExist')->willReturn(true);
        $this->connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => \str_contains($sql, 'FROM sylius_payment p') ? [['id' => 3, 'details' => '{"payment_id":"pay_3"}']] : [],
        );
        $this->connection->method('executeStatement')->willReturn(1);

        $this->connection->expects(self::never())->method('transactional');
        $this->connection->expects(self::never())->method('beginTransaction');

        $this->migration()->postUp(new Schema());
    }

    public function testPostUp_reportsTheBackfilledAndSkippedCounts(): void
    {
        $this->schemaManager->method('tablesExist')->willReturn(true);
        $this->connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => \str_contains($sql, 'FROM sylius_payment p')
                ? [['id' => 1, 'details' => '{oops'], ['id' => 2, 'details' => '{"payment_id":"pay_2"}'], ['id' => 3, 'details' => '{"payment_id":"pay_3"}']]
                : [],
        );
        $this->connection->method('executeStatement')->willReturn(1);

        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('notice')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        (new Version20261209120000($this->connection, $logger))->postUp(new Schema());

        $output = \implode("\n", $messages);
        self::assertStringContainsString('2 PayPlug payment references backfilled.', $output);
        self::assertStringContainsString('1 PayPlug payments skipped', $output);
        self::assertStringContainsString('bin/console payplug:payment-references:rebuild', $output);
    }

    public function testPostUp_whenNothingIsSkipped_printsNoRebuildHint(): void
    {
        $this->schemaManager->method('tablesExist')->willReturn(true);
        $this->connection->method('fetchAllAssociative')->willReturn([]);

        $messages = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('notice')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        (new Version20261209120000($this->connection, $logger))->postUp(new Schema());

        $output = \implode("\n", $messages);
        self::assertStringContainsString('0 PayPlug payment references backfilled.', $output);
        self::assertStringContainsString('0 PayPlug payments skipped.', $output);
        self::assertStringNotContainsString('payplug:payment-references:rebuild', $output);
    }

    public function testDown_dropsTheTable(): void
    {
        $schema = $this->schemaWithPaymentTable();
        $this->migration()->up($schema);

        $this->migration()->down($schema);

        self::assertFalse($schema->hasTable('payplug_payment_reference'));
    }

    private function migration(): Version20261209120000
    {
        return new Version20261209120000($this->connection, new NullLogger());
    }

    private function schemaWithPaymentTable(): Schema
    {
        $schema = new Schema();
        $payment = $schema->createTable('sylius_payment');
        $payment->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $payment->setPrimaryKey(['id']);

        return $schema;
    }
}
