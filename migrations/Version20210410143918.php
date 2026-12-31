<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20210410143918 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Refund history table for PayPlug';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('payplug_refund_history');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('refund_payment_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('payment_id', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('externalId', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('value', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('processed', Types::BOOLEAN);
        $table->addColumn('createdAt', Types::DATETIME_MUTABLE);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['refund_payment_id'], 'UNIQ_2D7BF4D8E739D017');
        $table->addIndex(['payment_id'], 'IDX_2D7BF4D84C3A3BB');
        $table->addForeignKeyConstraint('sylius_refund_refund_payment', ['refund_payment_id'], ['id'], [], 'FK_2D7BF4D8E739D017');
        $table->addForeignKeyConstraint('sylius_payment', ['payment_id'], ['id'], ['onDelete' => 'SET NULL'], 'FK_2D7BF4D84C3A3BB');
        $table->addOption('charset', 'utf8');
        $table->addOption('collation', 'utf8_unicode_ci');
        $table->addOption('engine', 'InnoDB');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('payplug_refund_history');
    }
}
