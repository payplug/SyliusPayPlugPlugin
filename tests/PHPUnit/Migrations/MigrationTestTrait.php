<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Query\Query;
use Psr\Log\NullLogger;

trait MigrationTestTrait
{
    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public function mySqlPlatforms(): iterable
    {
        yield 'MySQL' => [new MySQLPlatform()];
        yield 'MySQL 8.0' => [new MySQL80Platform()];
        yield 'MariaDB' => [new MariaDBPlatform()];
    }

    /**
     * @return iterable<string, array{AbstractPlatform}>
     */
    public function supportedPlatforms(): iterable
    {
        yield from $this->mySqlPlatforms();
        yield 'PostgreSQL' => [new PostgreSQLPlatform()];
    }

    /**
     * @template T of AbstractMigration
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function migrationOn(string $class, AbstractPlatform $platform): AbstractMigration
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        return new $class($connection, new NullLogger());
    }

    /**
     * @return list<string>
     */
    private function plannedSql(AbstractMigration $migration): array
    {
        return \array_map(static fn (Query $query): string => $query->getStatement(), $migration->getSql());
    }

    /**
     * The SQL doctrine/migrations would run for the schema changes a migration made.
     */
    private function schemaChangeSql(Schema $from, Schema $to, AbstractPlatform $platform): string
    {
        return \implode(";\n", $platform->getAlterSchemaSQL((new Comparator($platform))->compareSchemas($from, $to)));
    }

    /**
     * The Sylius tables the plugin's tables reference.
     */
    private function syliusSchema(): Schema
    {
        $schema = new Schema();
        foreach (['sylius_payment', 'sylius_payment_method', 'sylius_customer', 'sylius_refund_refund_payment'] as $name) {
            $table = $schema->createTable($name);
            $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
            $table->setPrimaryKey(['id']);
        }

        return $schema;
    }

    /**
     * DBAL 3 lists the primary key and foreign key columns first, DBAL 4 keeps the order they were
     * added in: the columns are compared by name.
     *
     * @param array<string, array{string, bool, int|null, bool}> $expected type, not null, length and autoincrement, by column name
     */
    private static function assertColumns(array $expected, Table $table): void
    {
        $columns = [];
        foreach ($table->getColumns() as $column) {
            $columns[$column->getName()] = [
                Type::getTypeRegistry()->lookupName($column->getType()),
                $column->getNotnull(),
                $column->getLength(),
                $column->getAutoincrement(),
            ];
        }
        \ksort($columns);
        \ksort($expected);

        self::assertSame($expected, $columns);
    }

    /**
     * @return array<string, array{list<string>, bool}> columns and uniqueness, by index name
     */
    private function indexes(Table $table): array
    {
        $indexes = [];
        foreach ($table->getIndexes() as $index) {
            $indexes[$index->getName()] = [\array_values($index->getColumns()), $index->isUnique()];
        }
        \ksort($indexes);

        return $indexes;
    }

    /**
     * @return array<string, array{string, list<string>, list<string>, string|null}> foreign table, local and foreign columns and ON DELETE, by constraint name
     */
    private function foreignKeys(Table $table): array
    {
        $foreignKeys = [];
        foreach ($table->getForeignKeys() as $foreignKey) {
            $foreignKeys[$foreignKey->getName()] = [
                $foreignKey->getForeignTableName(),
                \array_values($foreignKey->getLocalColumns()),
                \array_values($foreignKey->getForeignColumns()),
                $foreignKey->onDelete(),
            ];
        }
        \ksort($foreignKeys);

        return $foreignKeys;
    }
}
