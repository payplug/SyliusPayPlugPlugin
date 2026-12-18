<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

/**
 * On PostgreSQL the Doctrine mapping of these ids uses a sequence and no column default.
 *
 * @group database
 */
final class SequenceIdColumnsTest extends DatabaseTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public function sequenceIdTables(): iterable
    {
        foreach (['payplug_cards', 'payplug_upc_operation', 'payplug_refund_history'] as $table) {
            yield $table => [$table];
        }
    }

    /**
     * @dataProvider sequenceIdTables
     */
    public function testIdColumn_onPostgreSql_hasNoDefaultAndKeepsItsSequence(string $table): void
    {
        if (!$this->isPostgreSql()) {
            self::markTestSkipped('PostgreSQL only: MySQL/MariaDB generate the id with AUTO_INCREMENT.');
        }

        $column = $this->connection->fetchAssociative(
            "SELECT column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = 'id'",
            [$table],
        );

        self::assertSame(['column_default' => null], $column);
        self::assertSame(1, $this->fetchInt(
            'SELECT CASE WHEN to_regclass(?) IS NULL THEN 0 ELSE 1 END',
            [$table . '_id_seq'],
        ));
    }
}
