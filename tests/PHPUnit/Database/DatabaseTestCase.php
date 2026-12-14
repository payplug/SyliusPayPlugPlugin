<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Resource\Model\ResourceInterface;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Base for tests that run against the real database of `DATABASE_URL` (MySQL, MariaDB or
 * PostgreSQL). Each test deletes the rows it created instead of rolling back a transaction:
 * on PostgreSQL a failed statement aborts the surrounding transaction.
 */
abstract class DatabaseTestCase extends KernelTestCase
{
    protected EntityManagerInterface $entityManager;

    protected Connection $connection;

    protected string $suffix;

    /** @var array<string, list<int>> */
    private array $createdIds = [];

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $platform = $this->connection->getDatabasePlatform();
        self::assertTrue(
            $platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform,
            sprintf('Unsupported database platform %s: run these tests on MySQL, MariaDB or PostgreSQL.', $platform::class),
        );
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->createdIds, true) as $table => $ids) {
            foreach ($ids as $id) {
                $this->connection->delete($table, ['id' => $id]);
            }
        }
        $this->createdIds = [];
        $this->entityManager->clear();

        parent::tearDown();
    }

    protected function isPostgreSql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /**
     * Inserts with plain DBAL, so that a failing statement leaves the EntityManager open.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $types
     */
    protected function insertRow(string $table, array $data, array $types = []): int
    {
        if ($this->isPostgreSql()) {
            $data = ['id' => $this->fetchInt(sprintf("SELECT nextval('%s_id_seq')", $table))] + $data;
        }
        $this->connection->insert($table, $data, $types);
        $id = $data['id'] ?? $this->connection->lastInsertId();
        self::assertIsNumeric($id);
        $this->trackCreatedRow($table, (int) $id);

        return (int) $id;
    }

    /**
     * @param list<mixed> $params
     */
    protected function fetchInt(string $sql, array $params = []): int
    {
        $value = $this->connection->fetchOne($sql, $params);
        self::assertIsNumeric($value);

        return (int) $value;
    }

    protected function trackCreatedRow(string $table, int $id): void
    {
        $this->createdIds[$table][] = $id;
    }

    protected function createCustomer(): int
    {
        /** @var CustomerInterface $customer */
        $customer = $this->factory('sylius.factory.customer')->createNew();
        $customer->setEmail(sprintf('case-%s@example.com', $this->suffix));
        $customer->setEmailCanonical(sprintf('case-%s@example.com', $this->suffix));

        return $this->persist($customer, 'sylius_customer');
    }

    protected function createPaymentMethod(): int
    {
        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $this->factory('sylius.factory.payment_method')->createNew();
        $paymentMethod->setCode('case_' . $this->suffix);

        return $this->persist($paymentMethod, 'sylius_payment_method');
    }

    protected function persist(ResourceInterface $resource, string $table): int
    {
        $this->entityManager->persist($resource);
        $this->entityManager->flush();
        $id = $resource->getId();
        self::assertIsInt($id);
        $this->trackCreatedRow($table, $id);

        return $id;
    }

    protected function factory(string $serviceId): FactoryInterface
    {
        $factory = self::getContainer()->get($serviceId);
        self::assertInstanceOf(FactoryInterface::class, $factory);

        return $factory;
    }
}
