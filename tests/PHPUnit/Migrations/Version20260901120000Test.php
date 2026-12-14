<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20210823123914;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20260901120000;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/migrations/Version20210823123914.php';
require_once \dirname(__DIR__, 3) . '/migrations/Version20260901120000.php';

final class Version20260901120000Test extends TestCase
{
    use MigrationTestTrait;

    private const UNIQUE_INDEX_SQL = 'CREATE UNIQUE INDEX UNIQ_payplug_cards_external_id_is_live ON payplug_cards (external_id, is_live)';

    /**
     * @dataProvider mySqlPlatforms
     */
    public function testUp_onMySqlOrMariaDb_keepsTheHistoricalDeduplication(AbstractPlatform $platform): void
    {
        $migration = $this->migrationOn(Version20260901120000::class, $platform);

        $migration->up($this->schemaWithCardsTable());

        self::assertSame([
            'DELETE t1 FROM payplug_cards t1 INNER JOIN payplug_cards t2 ON t1.external_id = t2.external_id AND t1.is_live = t2.is_live AND t1.id > t2.id',
            self::UNIQUE_INDEX_SQL,
        ], $this->plannedSql($migration));
    }

    /**
     * Like the unique index created next, the comparison is case-sensitive on PostgreSQL.
     */
    public function testUp_onPostgreSql_keepsTheLowestIdOfEachPairWithDeleteUsingThenCreatesTheIndex(): void
    {
        $migration = $this->migrationOn(Version20260901120000::class, new PostgreSQLPlatform());

        $migration->up($this->schemaWithCardsTable());

        self::assertSame([
            'DELETE FROM payplug_cards t1 USING payplug_cards t2 WHERE t1.external_id = t2.external_id AND t1.is_live = t2.is_live AND t1.id > t2.id',
            self::UNIQUE_INDEX_SQL,
        ], $this->plannedSql($migration));
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public function unsupportedPlatforms(): iterable
    {
        yield 'SQL Server' => [new SQLServerPlatform()];
        yield 'Oracle' => [new OraclePlatform()];
    }

    /**
     * @dataProvider unsupportedPlatforms
     */
    public function testUp_onAnUnsupportedPlatform_abortsBeforePlanningAnySql(AbstractPlatform $platform): void
    {
        $migration = $this->migrationOn(Version20260901120000::class, $platform);

        try {
            $migration->up($this->schemaWithCardsTable());
            self::fail('The migration should have aborted.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('MySQL, MariaDB and PostgreSQL only', $exception->getMessage());
        }

        self::assertSame([], $migration->getSql());
    }

    /**
     * @dataProvider supportedPlatforms
     */
    public function testDown_dropsTheUniqueIndexWithTheSyntaxOfThePlatform(AbstractPlatform $platform): void
    {
        $from = $this->schemaWithCardsTable();
        $from->getTable('payplug_cards')->addUniqueIndex(['external_id', 'is_live'], 'UNIQ_payplug_cards_external_id_is_live');
        $to = clone $from;
        $migration = $this->migrationOn(Version20260901120000::class, $platform);

        $migration->down($to);

        self::assertSame([], $migration->getSql());
        self::assertFalse($to->getTable('payplug_cards')->hasIndex('UNIQ_payplug_cards_external_id_is_live'));
        self::assertSame(
            $platform instanceof PostgreSQLPlatform
                ? 'DROP INDEX UNIQ_payplug_cards_external_id_is_live'
                : 'DROP INDEX UNIQ_payplug_cards_external_id_is_live ON payplug_cards',
            $this->schemaChangeSql($from, $to, $platform),
        );
    }

    private function schemaWithCardsTable(): Schema
    {
        $schema = $this->syliusSchema();
        $this->migrationOn(Version20210823123914::class, new MariaDBPlatform())->up($schema);

        return $schema;
    }
}
