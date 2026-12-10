<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceBackfiller;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSynchronizer;
use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use Psr\Log\NullLogger;

/**
 * The table is described through the Schema API and backfilled in postUp(), from PHP, so the
 * migration runs on MySQL, MariaDB and PostgreSQL alike.
 *
 * Neither the migration nor its backfill opens a transaction: on MySQL and MariaDB a CREATE TABLE
 * commits implicitly while DBAL keeps counting the transaction as open, so with DBAL 4 (which always
 * nests with savepoints) any later transaction becomes a savepoint in a transaction that no longer
 * exists. If the backfill stops, the table is kept and running the migration again completes it.
 *
 * doctrine/migrations runs postUp() on --dry-run too and gives the migration no way to tell: a dry
 * run creates nothing, so the backfill finds no table and skips; but if the table already exists
 * (an interrupted run, or doctrine:schema:update), a dry run completes it, as the rebuild command
 * would. The backfill is idempotent, so this does no harm.
 */
final class Version20261209120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Added the PayPlug payment reference table and backfilled it from the existing PayPlug payments (PRE-3893).';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable(PaymentReferenceSynchronizer::TABLE)) {
            return;
        }

        $table = $schema->createTable(PaymentReferenceSynchronizer::TABLE);
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('payment_id', Types::INTEGER);
        $table->addColumn('reference', Types::STRING, ['length' => 255]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['reference'], 'UNIQ_payplug_payment_reference_reference');
        $table->addIndex(['payment_id'], 'idx_payplug_payment_reference_payment_id');
        $table->addForeignKeyConstraint('sylius_payment', ['payment_id'], ['id'], ['onDelete' => 'CASCADE']);
    }

    public function postUp(Schema $schema): void
    {
        if (!$this->sm->tablesExist([PaymentReferenceSynchronizer::TABLE])) {
            return;
        }

        $backfiller = new PaymentReferenceBackfiller(
            $this->connection,
            new PaymentReferencesResolver(),
            new PaymentReferenceSynchronizer($this->connection, new NullLogger()),
            new NullLogger(),
        );

        $result = $backfiller->backfill(useTransactions: false);

        $this->write(\sprintf('%d PayPlug payment references backfilled.', $result->insertedReferences));
        $this->write(\sprintf('%d PayPlug payments skipped.', $result->skippedPayments));
        if ($result->skippedPayments > 0) {
            $this->write('Run bin/console payplug:payment-references:rebuild: the payplug log then lists each skipped payment id and the reason.');
        }
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable(PaymentReferenceSynchronizer::TABLE);
    }
}
