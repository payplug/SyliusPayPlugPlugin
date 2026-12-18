<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20261217120000;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\CoreBundle\Doctrine\Migrations\MigrationSkipInterface;

require_once \dirname(__DIR__, 3) . '/migrations/Version20261217120000.php';

final class Version20261217120000Test extends TestCase
{
    use MigrationTestTrait;

    public function testIsTransactional_returnsTrue(): void
    {
        self::assertTrue($this->migrationOn(Version20261217120000::class, new PostgreSQLPlatform())->isTransactional());
    }

    /**
     * Sylius records a skipped migration as executed only when it implements this interface.
     */
    public function testMigration_isRecordedByTheSyliusSkipListenerWhenSkipped(): void
    {
        self::assertInstanceOf(
            MigrationSkipInterface::class,
            $this->migrationOn(Version20261217120000::class, new MySQLPlatform()),
        );
    }

    public function testUpAndDown_onPostgreSql_leaveTheSchemaUnchanged(): void
    {
        $schema = $this->syliusSchema();
        $before = clone $schema;

        $this->migrationOn(Version20261217120000::class, new PostgreSQLPlatform())->up($schema);
        $this->migrationOn(Version20261217120000::class, new PostgreSQLPlatform())->down($schema);

        self::assertEquals($before, $schema);
    }

    /**
     * PDO reads `?` as a positional parameter and `:name` as a named one, and the statements are
     * run without parameters.
     */
    public function testUpAndDown_onPostgreSql_useNoPdoPlaceholder(): void
    {
        $up = $this->migrationOn(Version20261217120000::class, new PostgreSQLPlatform());
        $up->up(new Schema());
        $down = $this->migrationOn(Version20261217120000::class, new PostgreSQLPlatform());
        $down->down(new Schema());

        foreach ([...$this->plannedSql($up), ...$this->plannedSql($down)] as $sql) {
            self::assertStringNotContainsString('?', $sql);
            self::assertDoesNotMatchRegularExpression('/(?<!:):[a-z_]/i', $sql);
        }
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public function otherPlatforms(): iterable
    {
        yield from $this->mySqlPlatforms();
        yield 'SQL Server' => [new SQLServerPlatform()];
        yield 'Oracle' => [new OraclePlatform()];
    }

    /**
     * @dataProvider otherPlatforms
     */
    public function testUp_onAnyOtherPlatform_isSkippedForPostgreSqlOnly(AbstractPlatform $platform): void
    {
        $migration = $this->migrationOn(Version20261217120000::class, $platform);

        try {
            $migration->up(new Schema());
            self::fail('The migration should have been skipped.');
        } catch (SkipMigration $exception) {
            self::assertStringContainsString('PostgreSQL', $exception->getMessage());
        }

        self::assertSame([], $migration->getSql());
    }

    /**
     * @dataProvider otherPlatforms
     */
    public function testDown_onAnyOtherPlatform_isSkippedForPostgreSqlOnly(AbstractPlatform $platform): void
    {
        $migration = $this->migrationOn(Version20261217120000::class, $platform);

        try {
            $migration->down(new Schema());
            self::fail('The migration should have been skipped.');
        } catch (SkipMigration $exception) {
            self::assertStringContainsString('PostgreSQL', $exception->getMessage());
        }

        self::assertSame([], $migration->getSql());
    }
}
