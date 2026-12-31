<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20210823123914 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added PayPlug card entity.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('payplug_cards');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('external_id', Types::STRING, ['length' => 255]);
        $table->addColumn('last4', Types::STRING, ['length' => 255]);
        $table->addColumn('country', Types::STRING, ['length' => 255]);
        $table->addColumn('exp_month', Types::INTEGER);
        $table->addColumn('exp_year', Types::INTEGER);
        $table->addColumn('brand', Types::STRING, ['length' => 255]);
        $table->addColumn('is_live', Types::BOOLEAN);
        $table->addColumn('customer_id', Types::INTEGER);
        $table->addColumn('paymentMethod_id', Types::INTEGER);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['customer_id'], 'IDX_5A9F79629395C3F3');
        $table->addIndex(['paymentMethod_id'], 'IDX_5A9F7962F57FBCCC');
        $table->addForeignKeyConstraint('sylius_customer', ['customer_id'], ['id'], [], 'FK_5A9F79629395C3F3');
        $table->addForeignKeyConstraint('sylius_payment_method', ['paymentMethod_id'], ['id'], [], 'FK_5A9F7962F57FBCCC');
        $table->addOption('charset', 'utf8');
        $table->addOption('collation', 'utf8_unicode_ci');
        $table->addOption('engine', 'InnoDB');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('payplug_cards');
    }
}
