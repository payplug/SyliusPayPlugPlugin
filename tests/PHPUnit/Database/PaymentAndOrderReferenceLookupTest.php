<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Exception\DriverException;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepositoryInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;

/**
 * Pins, per engine, two lookups that do not depend on a `payplug_*` table: the IPN lookup of a
 * payment by its PayPlug id (`details LIKE` on the json `sylius_payment.details` column), and the
 * last fallback of `NotifyPaymentProvider`, which looks an order up by id with a reference that
 * may not be numeric. Both fail on PostgreSQL: a fix of either lookup changes these tests.
 * The fixes are tracked under PRE-3439: PRE-3893 for the payment lookup (flip the
 * `testFindOneByPayPlugPaymentId_*` tests), PRE-3902 for the order lookup (flip
 * `testOrderFindOneById_withANonNumericReference_*`).
 * On MySQL and MariaDB the json column compares in binary, so the payment lookup is case-sensitive.
 *
 * @group database
 */
final class PaymentAndOrderReferenceLookupTest extends DatabaseTestCase
{
    private const SQLSTATE_UNDEFINED_FUNCTION = '42883';

    private const SQLSTATE_INVALID_TEXT_REPRESENTATION = '22P02';

    public function testFindOneByPayPlugPaymentId_withTheStoredCase_findsThePaymentOnMySqlAndFailsOnPostgreSql(): void
    {
        $this->createPaymentWithPayPlugId('pay_AbC1_' . $this->suffix);

        if ($this->isPostgreSql()) {
            $this->assertFailsWithSqlState(
                self::SQLSTATE_UNDEFINED_FUNCTION,
                fn () => $this->paymentRepository()->findOneByPayPlugPaymentId('pay_AbC1_' . $this->suffix),
            );

            return;
        }
        $payment = $this->paymentRepository()->findOneByPayPlugPaymentId('pay_AbC1_' . $this->suffix);

        self::assertInstanceOf(PaymentInterface::class, $payment);
        self::assertSame('pay_AbC1_' . $this->suffix, $payment->getDetails()['payment_id'] ?? null);
    }

    public function testFindOneByPayPlugPaymentId_withAnotherCase_findsNothingOnMySqlAndFailsOnPostgreSql(): void
    {
        $this->createPaymentWithPayPlugId('pay_AbC1_' . $this->suffix);

        if ($this->isPostgreSql()) {
            $this->assertFailsWithSqlState(
                self::SQLSTATE_UNDEFINED_FUNCTION,
                fn () => $this->paymentRepository()->findOneByPayPlugPaymentId('pay_abc1_' . $this->suffix),
            );

            return;
        }
        $payment = $this->paymentRepository()->findOneByPayPlugPaymentId('pay_abc1_' . $this->suffix);

        self::assertNull($payment);
    }

    public function testOrderFindOneById_withANonNumericReference_findsNothingOnMySqlAndFailsOnPostgreSql(): void
    {
        $orderRepository = self::getContainer()->get('sylius.repository.order');
        self::assertInstanceOf(OrderRepositoryInterface::class, $orderRepository);

        if ($this->isPostgreSql()) {
            $this->assertFailsWithSqlState(
                self::SQLSTATE_INVALID_TEXT_REPRESENTATION,
                fn () => $orderRepository->findOneBy(['id' => 'Ref-' . $this->suffix]),
            );

            return;
        }
        $order = $orderRepository->findOneBy(['id' => 'Ref-' . $this->suffix]);

        self::assertNull($order);
    }

    private function assertFailsWithSqlState(string $expectedSqlState, callable $lookup): void
    {
        try {
            $lookup();
        } catch (DriverException $exception) {
            self::assertSame($expectedSqlState, $exception->getSQLState(), $exception->getMessage());

            return;
        }

        self::fail(sprintf('Expected a database error with SQLSTATE %s.', $expectedSqlState));
    }

    private function paymentRepository(): PaymentRepositoryInterface
    {
        $paymentRepository = self::getContainer()->get(PaymentRepositoryInterface::class);
        self::assertInstanceOf(PaymentRepositoryInterface::class, $paymentRepository);

        return $paymentRepository;
    }

    private function createPaymentWithPayPlugId(string $payplugPaymentId): void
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
        $payment->setDetails(['payment_id' => $payplugPaymentId]);
        $order->addPayment($payment);
        $this->persist($payment, 'sylius_payment');
        $this->entityManager->clear();
    }
}
