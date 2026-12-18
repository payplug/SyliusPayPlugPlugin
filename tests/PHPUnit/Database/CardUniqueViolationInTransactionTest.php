<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserter;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Handler\PaymentNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use Psr\Log\NullLogger;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\CustomerRepositoryInterface;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Saves a card whose alias is already stored, as when the `findOneBy()` guard loses a race against
 * a concurrent save, through `PayplugCardPersister` and `PaymentNotificationHandler`. Inside an
 * outer transaction this is the shape of the Sylius payment request command bus
 * (`doctrine_transaction` middleware: begin, handler, flush, commit).
 *
 * @group database
 */
final class CardUniqueViolationInTransactionTest extends DatabaseTestCase
{
    private CustomerInterface $customer;

    private PaymentMethodInterface $paymentMethod;

    private string $alias;

    protected function setUp(): void
    {
        parent::setUp();

        $customer = $this->entityManager->find(CustomerInterface::class, $this->createCustomer());
        self::assertInstanceOf(CustomerInterface::class, $customer);
        $this->customer = $customer;
        $paymentMethod = $this->entityManager->find(PaymentMethodInterface::class, $this->createPaymentMethod());
        self::assertInstanceOf(PaymentMethodInterface::class, $paymentMethod);
        $this->paymentMethod = $paymentMethod;

        $this->alias = 'alias_' . $this->suffix;
        $this->insertRow('payplug_cards', [
            'external_id' => $this->alias,
            'last4' => '0001',
            'country' => 'FR',
            'exp_month' => 12,
            'exp_year' => 2030,
            'brand' => 'VISA',
            'is_live' => false,
            'customer_id' => $customer->getId(),
            'paymentMethod_id' => $paymentMethod->getId(),
        ], ['is_live' => Types::BOOLEAN]);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->delete('payplug_cards', ['external_id' => $this->alias]);

        parent::tearDown();
    }

    public function testPersist_withDuplicateAliasInsideAnOuterTransaction_leavesTheTransactionCommittable(): void
    {
        $firstName = 'Paid ' . $this->suffix;

        $this->connection->beginTransaction();
        $this->customer->setFirstName($firstName);
        $this->persister()->persist($this->alias, $this->payment(), $this->paymentMethod, [], []);
        self::assertSame(1, $this->fetchInt('SELECT 1'));
        $this->entityManager->flush();
        $this->connection->commit();

        self::assertSame(
            $firstName,
            $this->connection->fetchOne('SELECT first_name FROM sylius_customer WHERE id = ?', [$this->customer->getId()]),
        );
        self::assertSame(1, $this->countCards());
    }

    public function testPersist_withDuplicateAliasOutsideATransaction_leavesAnOpenEntityManager(): void
    {
        $this->persister()->persist($this->alias, $this->payment(), $this->paymentMethod, [], []);

        $entityManager = $this->managerRegistry()->getManagerForClass(Card::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertTrue($entityManager->isOpen());
        self::assertSame(1, $this->countCards());
    }

    public function testTreat_withDuplicateAliasInsideAnOuterTransaction_capturesAndLeavesTheTransactionCommittable(): void
    {
        $firstName = 'Paid ' . $this->suffix;
        $details = new \ArrayObject(['status' => PayPlugApiClientInterface::STATUS_CREATED]);

        $this->connection->beginTransaction();
        $this->customer->setFirstName($firstName);
        $this->notificationHandler()->treat($this->payment(), $this->paidPaymentResource(), $details);
        self::assertSame(1, $this->fetchInt('SELECT 1'));
        $this->entityManager->flush();
        $this->connection->commit();

        self::assertSame(PayPlugApiClientInterface::STATUS_CAPTURED, $details['status']);
        self::assertSame(
            $firstName,
            $this->connection->fetchOne('SELECT first_name FROM sylius_customer WHERE id = ?', [$this->customer->getId()]),
        );
        self::assertSame(1, $this->countCards());
    }

    public function testTreat_withDuplicateAliasOutsideATransaction_capturesAndLeavesAnOpenEntityManager(): void
    {
        $details = new \ArrayObject(['status' => PayPlugApiClientInterface::STATUS_CREATED]);

        $this->notificationHandler()->treat($this->payment(), $this->paidPaymentResource(), $details);

        self::assertSame(PayPlugApiClientInterface::STATUS_CAPTURED, $details['status']);
        $entityManager = $this->managerRegistry()->getManagerForClass(Card::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertTrue($entityManager->isOpen());
        self::assertSame(1, $this->countCards());
    }

    private function persister(): PayplugCardPersister
    {
        return new PayplugCardPersister(
            $this->cardFactory(),
            $this->raceLosingCardRepository(),
            new CardInserter($this->managerRegistry()),
        );
    }

    /**
     * The handler's own entity manager only refreshes the payment, a test double here: the card is
     * saved through the manager registry, on the real connection.
     */
    private function notificationHandler(): PaymentNotificationHandler
    {
        $customerRepository = self::getContainer()->get('sylius.repository.customer');
        self::assertInstanceOf(CustomerRepositoryInterface::class, $customerRepository);

        return new PaymentNotificationHandler(
            new NullLogger(),
            $this->raceLosingCardRepository(),
            $this->cardFactory(),
            $customerRepository,
            $this->createMock(EntityManagerInterface::class),
            new LockFactory(new InMemoryStore()),
            new RequestStack(),
            $this->managerRegistry(),
        );
    }

    private function paidPaymentResource(): PayplugPayment
    {
        return PayplugPayment::fromAttributes([
            'id' => 'pay_' . $this->suffix,
            'is_paid' => true,
            'is_live' => false,
            'created_at' => time(),
            'metadata' => ['customer_id' => $this->customer->getId()],
            'card' => [
                'id' => $this->alias,
                'brand' => 'Visa',
                'country' => 'FR',
                'last4' => '4242',
                'exp_month' => 12,
                'exp_year' => 2030,
            ],
        ]);
    }

    private function payment(): PaymentInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($this->customer);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethod')->willReturn($this->paymentMethod);

        return $payment;
    }

    private function cardFactory(): FactoryInterface
    {
        $factory = self::getContainer()->get('payplug.factory.payplug_card');
        self::assertInstanceOf(FactoryInterface::class, $factory);

        return $factory;
    }

    private function managerRegistry(): ManagerRegistry
    {
        $managerRegistry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $managerRegistry);

        return $managerRegistry;
    }

    /**
     * The real card repository, except that `findOneBy()` misses the stored alias, as it does when
     * a concurrent save commits right after the lookup.
     */
    private function raceLosingCardRepository(): RepositoryInterface
    {
        $cardRepository = self::getContainer()->get('payplug.repository.payplug_card');
        self::assertInstanceOf(RepositoryInterface::class, $cardRepository);

        return new class($cardRepository) implements RepositoryInterface {
            public function __construct(private RepositoryInterface $inner)
            {
            }

            public function createPaginator(array $criteria = [], array $sorting = []): iterable
            {
                return $this->inner->createPaginator($criteria, $sorting);
            }

            public function add(\Sylius\Resource\Model\ResourceInterface $resource): void
            {
                $this->inner->add($resource);
            }

            public function remove(\Sylius\Resource\Model\ResourceInterface $resource): void
            {
                $this->inner->remove($resource);
            }

            public function find(mixed $id): ?object
            {
                return $this->inner->find($id);
            }

            public function findAll(): array
            {
                return $this->inner->findAll();
            }

            public function findBy(
                array $criteria,
                ?array $orderBy = null,
                ?int $limit = null,
                ?int $offset = null,
            ): array {
                return $this->inner->findBy($criteria, $orderBy, $limit, $offset);
            }

            public function findOneBy(array $criteria): ?object
            {
                return null;
            }

            public function getClassName(): string
            {
                return $this->inner->getClassName();
            }
        };
    }

    private function countCards(): int
    {
        return $this->fetchInt('SELECT COUNT(*) FROM payplug_cards WHERE external_id = ?', [$this->alias]);
    }
}
