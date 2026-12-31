<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20210410143918;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/migrations/Version20210410143918.php';

final class Version20210410143918Test extends TestCase
{
    use MigrationTestTrait;

    public function testUp_createsTheRefundHistoryTableWithItsColumns(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        self::assertColumns([
            'id' => ['integer', true, null, true],
            'refund_payment_id' => ['integer', false, null, false],
            'payment_id' => ['integer', false, null, false],
            'externalId' => ['string', false, 255, false],
            'value' => ['integer', false, null, false],
            'processed' => ['boolean', true, null, false],
            'createdAt' => ['datetime', true, null, false],
        ], $schema->getTable('payplug_refund_history'));
    }

    public function testUp_keepsTheIndexAndForeignKeyNames(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_refund_history');
        self::assertSame([
            'IDX_2D7BF4D84C3A3BB' => [['payment_id'], false],
            'UNIQ_2D7BF4D8E739D017' => [['refund_payment_id'], true],
            'primary' => [['id'], true],
        ], $this->indexes($table));
        self::assertSame([
            'FK_2D7BF4D84C3A3BB' => ['sylius_payment', ['payment_id'], ['id'], 'SET NULL'],
            'FK_2D7BF4D8E739D017' => ['sylius_refund_refund_payment', ['refund_payment_id'], ['id'], null],
        ], $this->foreignKeys($table));
    }

    public function testUp_keepsTheMySqlTableOptions(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_refund_history');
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

        self::assertFalse($schema->hasTable('payplug_refund_history'));
        self::assertTrue($schema->hasTable('sylius_payment'));
    }

    private function migration(): Version20210410143918
    {
        return $this->migrationOn(Version20210410143918::class, new MariaDBPlatform());
    }
}
