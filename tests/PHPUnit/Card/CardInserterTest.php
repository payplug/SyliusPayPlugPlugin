<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Card;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Id\AbstractIdGenerator;
use Doctrine\ORM\Id\IdentityGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserter;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\CardMetadata;

final class CardInserterTest extends TestCase
{
    private const COLUMNS = '(external_id, last4, country, exp_month, exp_year, brand, is_live, customer_id, paymentMethod_id)';

    private ManagerRegistry&MockObject $managerRegistry;

    private EntityManagerInterface&MockObject $entityManager;

    private Connection&MockObject $connection;

    /** @var ClassMetadata<Card> */
    private ClassMetadata $metadata;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->metadata = CardMetadata::load();

        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('getConnection')->willReturn($this->connection);
        $this->entityManager->method('getConfiguration')->willReturn(new Configuration());
        $this->entityManager->method('getClassMetadata')->with(Card::class)->willReturnCallback(fn (): ClassMetadata => $this->metadata);

        $this->managerRegistry = $this->createMock(ManagerRegistry::class);
        $this->managerRegistry->method('getManagerForClass')->with(Card::class)->willReturn($this->entityManager);
    }

    public function testInsertIfAbsent_onPostgreSql_insertsWithOnConflictDoNothing(): void
    {
        $this->usePlatform(new PostgreSQLPlatform());

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(
                'INSERT INTO payplug_cards ' . self::COLUMNS . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON CONFLICT (external_id, is_live) DO NOTHING',
                ['alias_1', '4242', 'FR', 12, 2030, 'VISA', true, 7, 9],
                [Types::STRING, Types::STRING, Types::STRING, Types::INTEGER, Types::INTEGER, Types::STRING, Types::BOOLEAN, Types::INTEGER, Types::INTEGER],
            )
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_withASequenceIdGenerator_insertsTheNextSequenceValue(): void
    {
        $this->usePlatform(new PostgreSQLPlatform());
        $card = $this->card();
        $idGenerator = $this->createMock(AbstractIdGenerator::class);
        $idGenerator->method('isPostInsertGenerator')->willReturn(false);
        $idGenerator->expects(self::once())->method('generateId')->with($this->entityManager, $card)->willReturn(42);
        $this->metadata->idGenerator = $idGenerator;

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(
                'INSERT INTO payplug_cards (id, external_id, last4, country, exp_month, exp_year, brand, is_live, customer_id, paymentMethod_id)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (external_id, is_live) DO NOTHING',
                [42, 'alias_1', '4242', 'FR', 12, 2030, 'VISA', true, 7, 9],
                [Types::INTEGER, Types::STRING, Types::STRING, Types::STRING, Types::INTEGER, Types::INTEGER, Types::STRING, Types::BOOLEAN, Types::INTEGER, Types::INTEGER],
            )
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($card));
    }

    public function testInsertIfAbsent_onMySql_insertsWithOnDuplicateKeyUpdate(): void
    {
        $this->usePlatform(new MySQLPlatform());

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(
                'INSERT INTO payplug_cards ' . self::COLUMNS . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON DUPLICATE KEY UPDATE id = id',
                ['alias_1', '4242', 'FR', 12, 2030, 'VISA', true, 7, 9],
                self::anything(),
            )
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_onMariaDb_insertsWithOnDuplicateKeyUpdate(): void
    {
        $this->usePlatform(new MariaDBPlatform());

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(self::stringEndsWith(' ON DUPLICATE KEY UPDATE id = id'), self::anything(), self::anything())
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($this->card()));
    }

    /**
     * The platform comes from a pdo_sqlite connection: its class is SqlitePlatform on DBAL 3 and
     * SQLitePlatform on DBAL 4.
     *
     * @requires extension pdo_sqlite
     */
    public function testInsertIfAbsent_onSqlite_insertsWithOnConflictDoNothing(): void
    {
        $this->usePlatform(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])->getDatabasePlatform());

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(
                'INSERT INTO payplug_cards ' . self::COLUMNS . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                . ' ON CONFLICT (external_id, is_live) DO NOTHING',
                ['alias_1', '4242', 'FR', 12, 2030, 'VISA', true, 7, 9],
                self::anything(),
            )
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_onPostgreSqlWithQuotedNamesInTheMapping_quotesThem(): void
    {
        $this->usePlatform(new PostgreSQLPlatform());
        $this->metadata = $this->metadataWithQuotedNames();

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(
                'INSERT INTO "order" ("key", last4, country, exp_month, exp_year, "group", "user", customer_id, "paymentMethod_id")'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT ("key", "user") DO NOTHING',
                self::anything(),
                self::anything(),
            )
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_onMySqlWithQuotedNamesInTheMapping_quotesThem(): void
    {
        $this->usePlatform(new MySQLPlatform());
        $this->metadata = $this->metadataWithQuotedNames();

        $this->connection->expects(self::once())->method('executeStatement')
            ->with(
                'INSERT INTO `order` (`key`, last4, country, exp_month, exp_year, `group`, `user`, customer_id, `paymentMethod_id`)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `select` = `select`',
                self::anything(),
                self::anything(),
            )
            ->willReturn(1);

        self::assertTrue($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_whenTheAliasIsAlreadyStored_returnsFalse(): void
    {
        $this->usePlatform(new MySQLPlatform());
        $this->connection->method('executeStatement')->willReturn(0);

        self::assertFalse($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_onPostgreSqlWhenTheAliasIsAlreadyStored_returnsFalse(): void
    {
        $this->usePlatform(new PostgreSQLPlatform());
        $this->connection->method('executeStatement')->willReturn(0);

        self::assertFalse($this->inserter()->insertIfAbsent($this->card()));
    }

    public function testInsertIfAbsent_withAnotherDatabaseError_letsItPropagate(): void
    {
        $this->usePlatform(new PostgreSQLPlatform());
        $error = $this->createMock(ForeignKeyConstraintViolationException::class);
        $this->connection->method('executeStatement')->willThrowException($error);

        $this->expectExceptionObject($error);

        $this->inserter()->insertIfAbsent($this->card());
    }

    public function testInsertIfAbsent_onAnUnsupportedPlatform_throwsWithoutQuerying(): void
    {
        $this->usePlatform(new SQLServerPlatform());
        $this->connection->expects(self::never())->method('executeStatement');

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('SQLServerPlatform');

        $this->inserter()->insertIfAbsent($this->card());
    }

    public function testInsertIfAbsent_whenCardIsNotManagedByTheOrm_throws(): void
    {
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($this->createMock(ObjectManager::class));

        $this->expectException(\LogicException::class);

        (new CardInserter($managerRegistry))->insertIfAbsent($this->card());
    }

    /**
     * A Card mapping overridden with reserved words, quoted with backticks as Doctrine requires.
     *
     * @return ClassMetadata<Card>
     */
    private function metadataWithQuotedNames(): ClassMetadata
    {
        $metadata = new ClassMetadata(Card::class);
        $metadata->setPrimaryTable(['name' => '`order`']);
        $metadata->mapField(['fieldName' => 'id', 'columnName' => '`select`', 'type' => Types::INTEGER, 'id' => true]);
        $metadata->mapField(['fieldName' => 'externalId', 'columnName' => '`key`', 'type' => Types::STRING]);
        $metadata->mapField(['fieldName' => 'last4', 'type' => Types::STRING]);
        $metadata->mapField(['fieldName' => 'countryCode', 'columnName' => 'country', 'type' => Types::STRING]);
        $metadata->mapField(['fieldName' => 'expirationMonth', 'columnName' => 'exp_month', 'type' => Types::INTEGER]);
        $metadata->mapField(['fieldName' => 'expirationYear', 'columnName' => 'exp_year', 'type' => Types::INTEGER]);
        $metadata->mapField(['fieldName' => 'brand', 'columnName' => '`group`', 'type' => Types::STRING]);
        $metadata->mapField(['fieldName' => 'isLive', 'columnName' => '`user`', 'type' => Types::BOOLEAN]);
        $metadata->mapManyToOne([
            'fieldName' => 'customer',
            'targetEntity' => CustomerInterface::class,
            'joinColumns' => [['name' => 'customer_id', 'referencedColumnName' => 'id']],
        ]);
        $metadata->mapManyToOne([
            'fieldName' => 'paymentMethod',
            'targetEntity' => PaymentMethodInterface::class,
            'joinColumns' => [['name' => '`paymentMethod_id`', 'referencedColumnName' => 'id']],
        ]);
        $metadata->idGenerator = new IdentityGenerator();

        return $metadata;
    }

    private function usePlatform(AbstractPlatform $platform): void
    {
        $this->connection->method('getDatabasePlatform')->willReturn($platform);
    }

    private function inserter(): CardInserter
    {
        return new CardInserter($this->managerRegistry);
    }

    private function card(): Card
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
            ->setBrand('VISA')
            ->setIsLive(true)
            ->setCustomer($customer)
            ->setPaymentMethod($paymentMethod);
    }
}
