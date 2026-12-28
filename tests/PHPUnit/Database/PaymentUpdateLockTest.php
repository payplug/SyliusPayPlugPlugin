<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentUpdateLock;
use PayPlug\SyliusPayPlugPlugin\Upc\SyliusUpcLock;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @group database
 */
final class PaymentUpdateLockTest extends DatabaseTestCase
{
    private Connection $otherConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherConnection = DriverManager::getConnection($this->connection->getParams());
    }

    protected function tearDown(): void
    {
        $this->otherConnection->close();

        parent::tearDown();
    }

    public function testUpdatePayment_whenTheDetailsChangedSinceThePaymentWasLoaded_keepsBothChanges(): void
    {
        $capture = ['id' => 'op_c1_' . $this->suffix, 'amount' => 500];
        $captureRecordedSince = ['id' => 'op_c2_' . $this->suffix, 'amount' => 200];
        $payment = $this->createPayment([AuthorizationDetails::CAPTURES => [$capture]]);
        $this->otherConnection->update(
            'sylius_payment',
            ['details' => json_encode([AuthorizationDetails::CAPTURES => [$capture, $captureRecordedSince]], \JSON_THROW_ON_ERROR)],
            ['id' => $payment->getId()],
        );
        $lockedDuringTheUpdate = null;

        $updated = (new PaymentUpdateLock(new SyliusUpcLock(new LockFactory(new InMemoryStore())), $this->entityManager))->updatePayment(
            $payment,
            'payment_' . $this->suffix,
            function () use ($payment, $capture, &$lockedDuringTheUpdate): void {
                $lockedDuringTheUpdate = $this->isRowLocked($payment);
                $payment->setDetails(AuthorizationDetails::withOperationFailed($payment->getDetails(), AuthorizationDetails::OPERATION_CAPTURE, $capture['id']));
            },
        );

        self::assertTrue($updated);
        self::assertTrue($lockedDuringTheUpdate, 'The payment row was not locked during the update.');
        self::assertFalse($this->isRowLocked($payment), 'The payment row is still locked after the update.');
        self::assertEquals([[...$capture, 'failed' => true], $captureRecordedSince], $this->storedCaptures($payment));
    }

    /** @param mixed[] $details */
    private function createPayment(array $details): PaymentInterface
    {
        /** @var OrderInterface $order */
        $order = $this->factory('sylius.factory.order')->createNew();
        $order->setCurrencyCode('EUR');
        $order->setLocaleCode('fr_FR');
        $this->persist($order, 'sylius_order');

        /** @var PaymentInterface $payment */
        $payment = $this->factory('sylius.factory.payment')->createNew();
        $payment->setCurrencyCode('EUR');
        $payment->setAmount(1000);
        $payment->setDetails($details);
        $order->addPayment($payment);
        $this->persist($payment, 'sylius_payment');

        return $payment;
    }

    private function isRowLocked(PaymentInterface $payment): bool
    {
        try {
            $this->otherConnection->fetchOne('SELECT id FROM sylius_payment WHERE id = ? FOR UPDATE NOWAIT', [$payment->getId()]);
        } catch (DriverException) {
            return true;
        }

        return false;
    }

    private function storedCaptures(PaymentInterface $payment): mixed
    {
        $details = $this->otherConnection->fetchOne('SELECT details FROM sylius_payment WHERE id = ?', [$payment->getId()]);
        self::assertIsString($details);

        return json_decode($details, true, 512, \JSON_THROW_ON_ERROR)[AuthorizationDetails::CAPTURES] ?? null;
    }
}
