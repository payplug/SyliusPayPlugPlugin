<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20260907140000;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/migrations/Version20260907140000.php';

final class Version20260907140000Test extends TestCase
{
    use MigrationTestTrait;

    /**
     * @dataProvider mySqlPlatforms
     */
    public function testUp_onMySqlAndMariaDb_runsTheHistoricalJsonRemove(AbstractPlatform $platform): void
    {
        $migration = $this->migrationOn(Version20260907140000::class, $platform);

        $migration->up(new Schema());

        self::assertSame([
            "UPDATE sylius_gateway_config\nSET config = JSON_REMOVE(config, '\$.hfSubMerchantId')\nWHERE factory_name = 'payplug'\n  AND JSON_CONTAINS_PATH(config, 'one', '\$.hfSubMerchantId')",
        ], $this->plannedSql($migration));
    }

    public function testUp_onPostgreSql_removesTheKeyThroughJsonb(): void
    {
        $migration = $this->migrationOn(Version20260907140000::class, new PostgreSQLPlatform());

        $migration->up(new Schema());

        self::assertSame([
            "UPDATE sylius_gateway_config\nSET config = (config::jsonb - 'hfSubMerchantId')::json\nWHERE factory_name = 'payplug'\n  AND (config::jsonb -> 'hfSubMerchantId') IS NOT NULL",
        ], $this->plannedSql($migration));
    }

    /**
     * PDO reads `?` as a positional parameter and `:name` as a named one, and the statement is
     * run without parameters.
     */
    public function testUp_onPostgreSql_usesNoPdoPlaceholder(): void
    {
        $migration = $this->migrationOn(Version20260907140000::class, new PostgreSQLPlatform());

        $migration->up(new Schema());

        foreach ($this->plannedSql($migration) as $sql) {
            self::assertStringNotContainsString('?', $sql);
            self::assertDoesNotMatchRegularExpression('/(?<!:):[a-z_]/i', $sql);
            self::assertStringNotContainsString('JSON_', $sql);
        }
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
        $migration = $this->migrationOn(Version20260907140000::class, $platform);

        try {
            $migration->up(new Schema());
            self::fail('The migration should have aborted.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('MySQL, MariaDB and PostgreSQL only', $exception->getMessage());
        }

        self::assertSame([], $migration->getSql());
    }

    /**
     * @dataProvider supportedPlatforms
     */
    public function testDown_isNotReversibleAndChangesNothing(AbstractPlatform $platform): void
    {
        $schema = new Schema();
        $migration = $this->migrationOn(Version20260907140000::class, $platform);

        $migration->down($schema);

        self::assertSame([], $migration->getSql());
        self::assertEquals(new Schema(), $schema);
    }
}
