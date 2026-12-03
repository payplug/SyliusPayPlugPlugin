<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\OrderPay\Provider\NotifyPaymentProvider;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepositoryInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Pins, on every engine, the IPN lookup of a payment by its PayPlug id and the last fallback of
 * `NotifyPaymentProvider`, which looks an order up by id. The payment lookup goes through the indexed
 * `payplug_payment_reference` table and is exact-case. The order lookup by id only runs for a
 * reference that fits `sylius_order.id` (int4), so a reference that matches no order number or token
 * and cannot be an id ends in "not found" instead of a database error on PostgreSQL.
 *
 * @group database
 */
final class PaymentAndOrderReferenceLookupTest extends DatabaseTestCase
{
    public function testFindOneByPayPlugPaymentId_withTheStoredCase_findsThePayment(): void
    {
        $this->createPaymentWithPayPlugId('pay_AbC1_' . $this->suffix);

        $payment = $this->paymentRepository()->findOneByPayPlugPaymentId('pay_AbC1_' . $this->suffix);

        self::assertInstanceOf(PaymentInterface::class, $payment);
        self::assertSame('pay_AbC1_' . $this->suffix, $payment->getDetails()['payment_id'] ?? null);
    }

    public function testFindOneByPayPlugPaymentId_withAnotherCase_findsNothing(): void
    {
        $this->createPaymentWithPayPlugId('pay_AbC1_' . $this->suffix);

        $payment = $this->paymentRepository()->findOneByPayPlugPaymentId('pay_abc1_' . $this->suffix);

        self::assertNull($payment);
    }

    /**
     * @dataProvider provideReferencesThatCannotBeAnOrderId
     */
    public function testGetPayment_withAReferenceThatCannotBeAnOrderId_throwsOrderNotFound(string $orderReference): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('Order with reference "%s" not found', $orderReference));

        $this->notifyPaymentProvider()->getPayment($this->notificationRequest($orderReference), $this->paymentMethod());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideReferencesThatCannotBeAnOrderId(): iterable
    {
        yield 'non-numeric reference' => ['Ref-' . bin2hex(random_bytes(4))];
        yield 'reference above the int4 range' => ['2147483648'];
    }

    private function paymentRepository(): PaymentRepositoryInterface
    {
        $paymentRepository = self::getContainer()->get(PaymentRepositoryInterface::class);
        self::assertInstanceOf(PaymentRepositoryInterface::class, $paymentRepository);

        return $paymentRepository;
    }

    private function notifyPaymentProvider(): NotifyPaymentProvider
    {
        $orderRepository = self::getContainer()->get('sylius.repository.order');
        self::assertInstanceOf(OrderRepositoryInterface::class, $orderRepository);

        return new NotifyPaymentProvider($orderRepository);
    }

    private function notificationRequest(string $orderReference): Request
    {
        return new Request(
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([
                'id' => 'pay_' . $this->suffix,
                'object' => 'payment',
                'metadata' => ['order_number' => $orderReference],
            ], \JSON_THROW_ON_ERROR),
        );
    }

    private function paymentMethod(): PaymentMethodInterface
    {
        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $this->factory('sylius.factory.payment_method')->createNew();

        return $paymentMethod;
    }

    private function createPaymentWithPayPlugId(string $payplugPaymentId): void
    {
        $paymentMethod = $this->createPayPlugPaymentMethod();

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
        $payment->setMethod($paymentMethod);
        $order->addPayment($payment);
        $this->persist($payment, 'sylius_payment');
        $this->entityManager->clear();
    }

    private function createPayPlugPaymentMethod(): PaymentMethodInterface
    {
        /** @var GatewayConfigInterface $gatewayConfig */
        $gatewayConfig = $this->factory('sylius.factory.gateway_config')->createNew();
        $gatewayConfig->setFactoryName(PayPlugGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setGatewayName('case_' . $this->suffix);
        $this->persist($gatewayConfig, 'sylius_gateway_config');

        $paymentMethod = $this->paymentMethod();
        $paymentMethod->setCode('case_' . $this->suffix);
        $paymentMethod->setGatewayConfig($gatewayConfig);
        $this->persist($paymentMethod, 'sylius_payment_method');

        return $paymentMethod;
    }
}
