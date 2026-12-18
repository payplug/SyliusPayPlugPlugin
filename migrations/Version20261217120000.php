<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Sylius\Bundle\CoreBundle\Doctrine\Migrations\MigrationSkipInterface;

/**
 * On PostgreSQL the Doctrine mapping of these ids uses a sequence and no column default. Each
 * statement only changes a column in the other state: an identity column has no default and
 * rejects both DROP DEFAULT and SET DEFAULT, so it is left as it is.
 */
final class Version20261217120000 extends AbstractMigration implements MigrationSkipInterface
{
    private const TABLES = ['payplug_cards', 'payplug_upc_operation', 'payplug_refund_history'];

    public function getDescription(): string
    {
        return 'Dropped the sequence default of the PayPlug id columns on PostgreSQL to match the Doctrine mapping (PRE-3988).';
    }

    public function up(Schema $schema): void
    {
        $this->skipUnlessPostgreSql();

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf(<<<'SQL'
                DO $$
                BEGIN
                    IF EXISTS (
                        SELECT 1 FROM information_schema.columns
                        WHERE table_schema = current_schema() AND table_name = '%1$s' AND column_name = 'id'
                          AND column_default IS NOT NULL AND is_identity = 'NO'
                    ) THEN
                        ALTER TABLE %1$s ALTER id DROP DEFAULT;
                    END IF;
                END $$
                SQL, $table));
        }
    }

    public function down(Schema $schema): void
    {
        $this->skipUnlessPostgreSql();

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf(<<<'SQL'
                DO $$
                DECLARE
                    seq text;
                BEGIN
                    IF EXISTS (
                        SELECT 1 FROM information_schema.columns
                        WHERE table_schema = current_schema() AND table_name = '%1$s' AND column_name = 'id'
                          AND column_default IS NULL AND is_identity = 'NO'
                    ) THEN
                        seq := pg_get_serial_sequence('%1$s', 'id');
                        IF seq IS NOT NULL THEN
                            EXECUTE format('ALTER TABLE %%I ALTER id SET DEFAULT nextval(%%L)', '%1$s', seq);
                        END IF;
                    END IF;
                END $$
                SQL, $table));
        }
    }

    private function skipUnlessPostgreSql(): void
    {
        $this->skipIf(
            !$this->platform instanceof PostgreSQLPlatform,
            'Only PostgreSQL has a default on the PayPlug id columns.',
        );
    }
}
