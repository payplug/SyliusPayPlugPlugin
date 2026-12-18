<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Card;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserter;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\CardMetadata;

/**
 * Runs the generated SQL on an in-memory SQLite database holding the payplug_cards table and its
 * unique index on (external_id, is_live).
 *
 * @requires extension pdo_sqlite
 */
final class CardInserterSqliteTest extends TestCase
{
    private Connection $connection;

    private CardInserter $inserter;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $schema = new Schema();
        $table = $schema->createTable('payplug_cards');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true]);
        $table->addColumn('external_id', Types::STRING);
        $table->addColumn('last4', Types::STRING);
        $table->addColumn('country', Types::STRING);
        $table->addColumn('exp_month', Types::INTEGER);
        $table->addColumn('exp_year', Types::INTEGER);
        $table->addColumn('brand', Types::STRING);
        $table->addColumn('is_live', Types::BOOLEAN);
        $table->addColumn('customer_id', Types::INTEGER);
        $table->addColumn('paymentMethod_id', Types::INTEGER);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['external_id', 'is_live'], 'UNIQ_payplug_cards_external_id_is_live');
        foreach ($schema->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $entityManager->method('getConfiguration')->willReturn(new Configuration());
        $entityManager->method('getClassMetadata')->willReturn(CardMetadata::load());
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($entityManager);

        $this->inserter = new CardInserter($managerRegistry);
    }

    public function testInsertIfAbsent_withANewAlias_storesTheCardWithAGeneratedId(): void
    {
        self::assertTrue($this->inserter->insertIfAbsent($this->card(true, 'VISA')));

        $row = $this->connection->fetchAssociative('SELECT * FROM payplug_cards');
        self::assertIsArray($row);
        self::assertSame(1, (int) $row['id']);
        self::assertSame('alias_1', $row['external_id']);
        self::assertSame('4242', $row['last4']);
        self::assertSame('FR', $row['country']);
        self::assertSame(12, (int) $row['exp_month']);
        self::assertSame(2030, (int) $row['exp_year']);
        self::assertSame('VISA', $row['brand']);
        self::assertSame(1, (int) $row['is_live']);
        self::assertSame(7, (int) $row['customer_id']);
        self::assertSame(9, (int) $row['paymentMethod_id']);
    }

    public function testInsertIfAbsent_withAnAlreadyStoredAliasInsideATransaction_keepsTheStoredCardAndCommits(): void
    {
        self::assertTrue($this->inserter->insertIfAbsent($this->card(false, 'VISA')));

        $this->connection->beginTransaction();
        self::assertFalse($this->inserter->insertIfAbsent($this->card(false, 'MASTERCARD')));
        self::assertTrue($this->inserter->insertIfAbsent($this->card(true, 'MASTERCARD')));
        $this->connection->commit();

        self::assertSame(
            [['brand' => 'VISA', 'is_live' => 0], ['brand' => 'MASTERCARD', 'is_live' => 1]],
            array_map(
                static fn (array $row): array => ['brand' => $row['brand'], 'is_live' => (int) $row['is_live']],
                $this->connection->fetchAllAssociative('SELECT brand, is_live FROM payplug_cards ORDER BY id'),
            ),
        );
    }

    private function card(bool $isLive, string $brand): Card
    {
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(7);
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getId')->willReturn(9);

        return (new Card())
            ->setExternalId('alias_1')
            ->setLast4('4242')
            ->setCountryCode('FR')
            ->setExpirationMonth(12)
            ->setExpirationYear(2030)
            ->setBrand($brand)
            ->setIsLive($isLive)
            ->setCustomer($customer)
            ->setPaymentMethod($paymentMethod);
    }
}
