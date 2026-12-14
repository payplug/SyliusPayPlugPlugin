<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20260810120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added PayPlug UPC operation entity.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('payplug_upc_operation');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('order_id', Types::STRING, ['length' => 255]);
        $table->addColumn('operation_id', Types::STRING, ['length' => 255]);
        $table->addColumn('exec_code', Types::STRING, ['length' => 255]);
        $table->addColumn('outcome', Types::STRING, ['length' => 255]);
        $table->addColumn('amount', Types::INTEGER);
        $table->addColumn('treated', Types::BOOLEAN);
        $table->addColumn('created_at', Types::DATETIME_IMMUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['operation_id'], 'UNIQ_payplug_upc_operation_operation_id');
        $table->addIndex(['order_id'], 'idx_payplug_upc_operation_order_id');
        $table->addOption('charset', 'utf8');
        $table->addOption('collation', 'utf8_unicode_ci');
        $table->addOption('engine', 'InnoDB');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('payplug_upc_operation');
    }
}
