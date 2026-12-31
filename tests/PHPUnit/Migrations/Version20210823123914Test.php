<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PayPlug\SyliusPayPlugPlugin\Migrations\Version20210823123914;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/migrations/Version20210823123914.php';

final class Version20210823123914Test extends TestCase
{
    use MigrationTestTrait;

    public function testUp_createsTheCardsTableWithItsColumns(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        self::assertColumns([
            'id' => ['integer', true, null, true],
            'external_id' => ['string', true, 255, false],
            'last4' => ['string', true, 255, false],
            'country' => ['string', true, 255, false],
            'exp_month' => ['integer', true, null, false],
            'exp_year' => ['integer', true, null, false],
            'brand' => ['string', true, 255, false],
            'is_live' => ['boolean', true, null, false],
            'customer_id' => ['integer', true, null, false],
            'paymentMethod_id' => ['integer', true, null, false],
        ], $schema->getTable('payplug_cards'));
    }

    public function testUp_keepsTheIndexAndForeignKeyNames(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_cards');
        self::assertSame([
            'IDX_5A9F79629395C3F3' => [['customer_id'], false],
            'IDX_5A9F7962F57FBCCC' => [['paymentMethod_id'], false],
            'primary' => [['id'], true],
        ], $this->indexes($table));
        self::assertSame([
            'FK_5A9F79629395C3F3' => ['sylius_customer', ['customer_id'], ['id'], null],
            'FK_5A9F7962F57FBCCC' => ['sylius_payment_method', ['paymentMethod_id'], ['id'], null],
        ], $this->foreignKeys($table));
    }

    public function testUp_keepsTheMySqlTableOptions(): void
    {
        $schema = $this->syliusSchema();

        $this->migration()->up($schema);

        $table = $schema->getTable('payplug_cards');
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

    public function testDown_dropsTheTableWithItsIndexesAndForeignKeys(): void
    {
        $schema = $this->syliusSchema();
        $this->migration()->up($schema);
        $migration = $this->migration();

        $migration->down($schema);

        self::assertFalse($schema->hasTable('payplug_cards'));
        self::assertTrue($schema->hasTable('sylius_customer'));
        self::assertSame([], $migration->getSql());
    }

    private function migration(): Version20210823123914
    {
        return $this->migrationOn(Version20210823123914::class, new MariaDBPlatform());
    }
}
