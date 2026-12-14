<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20260810120000;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/migrations/Version20260810120000.php';

final class Version20260810120000Test extends TestCase
{
    use MigrationTestTrait;

    public function testUp_createsTheOperationTableWithItsColumns(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        self::assertColumns([
            'id' => ['integer', true, null, true],
            'order_id' => ['string', true, 255, false],
            'operation_id' => ['string', true, 255, false],
            'exec_code' => ['string', true, 255, false],
            'outcome' => ['string', true, 255, false],
            'amount' => ['integer', true, null, false],
            'treated' => ['boolean', true, null, false],
            'created_at' => ['datetime_immutable', true, null, false],
        ], $schema->getTable('payplug_upc_operation'));
    }

    public function testUp_keepsTheIndexNames(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_upc_operation');
        self::assertSame([
            'UNIQ_payplug_upc_operation_operation_id' => [['operation_id'], true],
            'idx_payplug_upc_operation_order_id' => [['order_id'], false],
            'primary' => [['id'], true],
        ], $this->indexes($table));
        self::assertSame([], $this->foreignKeys($table));
    }

    public function testUp_keepsTheMySqlTableOptions(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_upc_operation');
        self::assertSame('utf8', $table->getOption('charset'));
        self::assertSame('utf8_unicode_ci', $table->getOption('collation'));
        self::assertSame('InnoDB', $table->getOption('engine'));
    }

    public function testUp_addsNoRawSql(): void
    {
        $migration = $this->migration();

        $migration->up($this->syliusSchema());

        self::assertSame([], $migration->getSql());
    }

    public function testDown_dropsTheTable(): void
    {
        $schema = $this->syliusSchema();
        $this->migration()->up($schema);

        $this->migration()->down($schema);

        self::assertFalse($schema->hasTable('payplug_upc_operation'));
    }

    private function migration(): Version20260810120000
    {
        return $this->migrationOn(Version20260810120000::class, new MariaDBPlatform());
    }
}
