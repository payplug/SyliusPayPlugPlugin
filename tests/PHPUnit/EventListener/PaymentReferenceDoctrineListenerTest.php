<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PayPlug\SyliusPayPlugPlugin\EventListener\PaymentReferenceDoctrineListener;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSynchronizer;
use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethod;

final class PaymentReferenceDoctrineListenerTest extends TestCase
{
    private Connection&MockObject $connection;

    private PaymentReferenceDoctrineListener $listener;

    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);

        $this->listener = new PaymentReferenceDoctrineListener(
            new PaymentReferencesResolver(),
            new PaymentReferenceSynchronizer($this->connection, new NullLogger()),
        );
    }

    /**
     * Written from postPersist, inside the flush transaction that inserts the payment, so a
     * notification never sees the payment's details committed without their references.
     */
    public function testPostPersist_ofAPayplugPayment_recordsItsReferences(): void
    {
        $payment = $this->payment(12, PayPlugGatewayFactory::FACTORY_NAME, ['payment_id' => 'pay_1']);

        $this->connection->expects(self::once())->method('executeStatement')
            ->with('INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?)', ['pay_1', 12])
            ->willReturn(1);

        $this->listener->postPersist(new PostPersistEventArgs($payment, $this->createMock(EntityManagerInterface::class)));
    }

    public function testPostUpdate_ofAPayplugPayment_recordsTheIdsAddedToItsDetails(): void
    {
        $payment = $this->payment(12, OneyGatewayFactory::FACTORY_NAME, [
            'payment_id' => 'pay_1',
            'refunds' => [['id' => 'ref_1', 'internal_id' => null, 'amount' => 100]],
        ]);
        $this->connection->method('fetchAllAssociative')->willReturn([['id' => 1, 'reference' => 'pay_1', 'payment_id' => 12]]);

        $this->connection->expects(self::once())->method('executeStatement')
            ->with('INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?)', ['ref_1', 12])
            ->willReturn(1);

        $this->listener->postUpdate(new PostUpdateEventArgs($payment, $this->entityManagerWithChangeSet($payment, ['details' => [[], []]])));
    }

    public function testPostUpdate_whenTheDetailsDidNotChange_neitherReadsTheGatewayNorQueries(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(12);

        $payment->expects(self::never())->method('getMethod');
        $payment->expects(self::never())->method('getDetails');
        $this->connection->expects(self::never())->method('fetchAllAssociative');

        $this->listener->postUpdate(new PostUpdateEventArgs($payment, $this->entityManagerWithChangeSet($payment, ['state' => ['new', 'completed']])));
    }

    public function testPostUpdate_withARealUnitOfWork_syncsWhenTheDetailsArrayWasModified(): void
    {
        $payment = $this->managedPayment(['payment_id' => 'pay_1']);
        $details = $payment->getDetails();
        $details['refunds'][] = ['id' => 'ref_1', 'internal_id' => null, 'amount' => 100];
        $payment->setDetails($details);
        $this->connection->method('fetchAllAssociative')->willReturn([['id' => 1, 'reference' => 'pay_1', 'payment_id' => 12]]);

        $this->connection->expects(self::once())->method('executeStatement')
            ->with('INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?)', ['ref_1', 12])
            ->willReturn(1);

        $this->flushChanges($payment);
    }

    public function testPostUpdate_withARealUnitOfWork_skipsWhenOnlyAnotherFieldChanged(): void
    {
        $payment = $this->managedPayment(['payment_id' => 'pay_1']);
        $payment->setState(PaymentInterface::STATE_COMPLETED);

        $this->connection->expects(self::never())->method('fetchAllAssociative');
        $this->connection->expects(self::never())->method('executeStatement');

        $this->flushChanges($payment);
    }

    public function testPostUpdate_ofAPaymentOfAnotherGateway_recordsNothing(): void
    {
        $payment = $this->payment(12, 'stripe', ['payment_id' => 'pay_1']);

        $this->connection->expects(self::never())->method('fetchAllAssociative');
        $this->connection->expects(self::never())->method('executeStatement');

        $this->listener->postUpdate(new PostUpdateEventArgs($payment, $this->entityManagerWithChangeSet($payment, ['details' => [[], []]])));
    }

    public function testPostUpdate_ofAPaymentWithoutMethod_recordsNothing(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(12);
        $payment->method('getMethod')->willReturn(null);
        $payment->method('getDetails')->willReturn(['payment_id' => 'pay_1']);

        $this->connection->expects(self::never())->method('fetchAllAssociative');

        $this->listener->postUpdate(new PostUpdateEventArgs($payment, $this->entityManagerWithChangeSet($payment, ['details' => [[], []]])));
    }

    public function testPostPersist_ofAnotherEntity_recordsNothing(): void
    {
        $this->connection->expects(self::never())->method('fetchAllAssociative');

        $this->listener->postPersist(new PostPersistEventArgs(new Order(), $this->createMock(EntityManagerInterface::class)));
    }

    public function testPostPersist_ofAPaymentWithoutId_recordsNothing(): void
    {
        $payment = $this->payment(null, PayPlugGatewayFactory::FACTORY_NAME, ['payment_id' => 'pay_1']);

        $this->connection->expects(self::never())->method('fetchAllAssociative');

        $this->listener->postPersist(new PostPersistEventArgs($payment, $this->createMock(EntityManagerInterface::class)));
    }

    /**
     * @param array<string, mixed> $details
     */
    private function payment(?int $id, string $factoryName, array $details): PaymentInterface&MockObject
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factoryName);

        $method = new PaymentMethod();
        $method->setGatewayConfig($gatewayConfig);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn($id);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getDetails')->willReturn($details);

        return $payment;
    }

    /**
     * @param array<string, mixed> $changeSet
     */
    private function entityManagerWithChangeSet(PaymentInterface $payment, array $changeSet): EntityManagerInterface
    {
        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method('getEntityChangeSet')->with($payment)->willReturn($changeSet);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        return $entityManager;
    }

    /**
     * A payment of a PayPlug gateway, managed by an entity manager that maps its id, state and details.
     *
     * @param array<string, mixed> $details
     */
    private function managedPayment(array $details): Payment
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([], true);
        $this->entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);

        $metadata = new ClassMetadata(Payment::class);
        $metadata->mapField(['fieldName' => 'id', 'type' => 'integer', 'id' => true]);
        $metadata->mapField(['fieldName' => 'state', 'type' => 'string']);
        $metadata->mapField(['fieldName' => 'details', 'type' => 'json']);
        $metadata->wakeupReflection(new RuntimeReflectionService());
        $this->entityManager->getMetadataFactory()->setMetadataFor(Payment::class, $metadata);

        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(PayPlugGatewayFactory::FACTORY_NAME);
        $method = new PaymentMethod();
        $method->setGatewayConfig($gatewayConfig);

        $payment = new Payment();
        $metadata->setIdentifierValues($payment, ['id' => 12]);
        $payment->setMethod($method);
        $payment->setState(PaymentInterface::STATE_NEW);
        $payment->setDetails($details);
        $this->entityManager->getUnitOfWork()->registerManaged($payment, ['id' => 12], [
            'id' => 12,
            'state' => PaymentInterface::STATE_NEW,
            'details' => $details,
        ]);

        return $payment;
    }

    private function flushChanges(Payment $payment): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        $unitOfWork->computeChangeSet($this->entityManager->getClassMetadata(Payment::class), $payment);

        $this->listener->postUpdate(new PostUpdateEventArgs($payment, $this->entityManager));
    }
}
