<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\OrderPay\Provider;

use PayPlug\SyliusPayPlugPlugin\OrderPay\Provider\NotifyPaymentProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;

final class NotifyPaymentProviderTest extends TestCase
{
    /** @var OrderRepositoryInterface<OrderInterface>&MockObject */
    private OrderRepositoryInterface&MockObject $orderRepository;

    private NotifyPaymentProvider $provider;

    /** @var list<array<string, mixed>> */
    private array $queriedCriteria = [];

    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);

        $this->provider = new NotifyPaymentProvider($this->orderRepository);
    }

    public function testGetPayment_withAReferenceMatchingAnOrderNumber_returnsItsPaymentWithoutFurtherLookups(): void
    {
        [$order, $payment] = $this->orderWithPayment('pay_1');
        $this->ordersBy('number', 'ORD-001', $order);

        self::assertSame($payment, $this->provider->getPayment($this->notification('ORD-001'), new PaymentMethod()));
        self::assertSame([['number' => 'ORD-001']], $this->queriedCriteria);
    }

    public function testGetPayment_withAReferenceMatchingATokenValue_returnsItsPaymentWithoutAnIdLookup(): void
    {
        [$order, $payment] = $this->orderWithPayment('pay_1');
        $this->ordersBy('tokenValue', 'tok_abc', $order);

        self::assertSame($payment, $this->provider->getPayment($this->notification('tok_abc'), new PaymentMethod()));
        self::assertSame([['number' => 'tok_abc'], ['tokenValue' => 'tok_abc']], $this->queriedCriteria);
    }

    public function testGetPayment_withANumericStringReferenceMatchingAnOrderId_looksTheOrderUpByIntegerId(): void
    {
        [$order, $payment] = $this->orderWithPayment('pay_1');
        $this->ordersBy('id', 42, $order);

        self::assertSame($payment, $this->provider->getPayment($this->notification('42'), new PaymentMethod()));
        self::assertSame([['number' => '42'], ['tokenValue' => '42'], ['id' => 42]], $this->queriedCriteria);
    }

    public function testGetPayment_withAnIntegerReferenceMatchingAnOrderId_looksTheOrderUpByIntegerId(): void
    {
        [$order, $payment] = $this->orderWithPayment('pay_1');
        $this->ordersBy('id', 42, $order);

        self::assertSame($payment, $this->provider->getPayment($this->notification(42), new PaymentMethod()));
        self::assertSame(['id' => 42], $this->queriedCriteria[2]);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function acceptedOrderIds(): iterable
    {
        yield 'lowest id' => ['1', 1];
        yield 'highest int4 id' => ['2147483647', 2147483647];
    }

    /**
     * @dataProvider acceptedOrderIds
     */
    public function testGetPayment_withACanonicalIdWithinTheInt4Range_looksTheOrderUpById(
        string $reference,
        int $expectedId,
    ): void
    {
        [$order, $payment] = $this->orderWithPayment('pay_1');
        $this->ordersBy('id', $expectedId, $order);

        self::assertSame($payment, $this->provider->getPayment($this->notification($reference), new PaymentMethod()));
        self::assertSame(['id' => $expectedId], $this->queriedCriteria[2]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function referencesThatAreNotAnOrderId(): iterable
    {
        yield 'non-numeric' => ['ORD-abc'];
        yield 'leading zeros' => ['007'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'decimal' => ['1.5'];
        yield 'above int4' => ['2147483648'];
        yield 'above int64' => ['99999999999999999999'];
        yield 'leading space' => [' 12'];
        yield 'trailing space' => ['12 '];
        yield 'empty' => [''];
    }

    /**
     * @dataProvider referencesThatAreNotAnOrderId
     */
    public function testGetPayment_withAReferenceThatIsNotACanonicalOrderId_skipsTheIdLookupAndThrowsOrderNotFound(
        string $reference,
    ): void
    {
        $this->ordersBy('number', 'unrelated', null);

        try {
            $this->provider->getPayment($this->notification($reference), new PaymentMethod());
            self::fail('An order-not-found exception was expected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame(sprintf('Order with reference "%s" not found', $reference), $exception->getMessage());
        }
        self::assertSame([['number' => $reference], ['tokenValue' => $reference]], $this->queriedCriteria);
    }

    public function testGetPayment_withANumericReferenceMatchingNoOrder_throwsOrderNotFound(): void
    {
        $this->ordersBy('number', 'unrelated', null);

        try {
            $this->provider->getPayment($this->notification('42'), new PaymentMethod());
            self::fail('An order-not-found exception was expected');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Order with reference "42" not found', $exception->getMessage());
        }
        self::assertSame([['number' => '42'], ['tokenValue' => '42'], ['id' => 42]], $this->queriedCriteria);
    }

    public function testGetPayment_withoutAnOrderNumber_throwsWithoutQueryingOrders(): void
    {
        $this->orderRepository->expects(self::never())->method('findOneBy');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Order number not found in request payload');

        $this->provider->getPayment(
            Request::create('/', 'POST', ['id' => 'pay_1', 'object' => 'payment', 'metadata' => []]),
            new PaymentMethod(),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonScalarOrderNumbers(): iterable
    {
        yield 'list' => [['ORD-001']];
        yield 'associative array' => [['id' => 1]];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'float' => [1.5];
        yield 'whole float' => [12.0];
    }

    /**
     * @dataProvider nonScalarOrderNumbers
     */
    public function testGetPayment_withAnOrderNumberThatIsNotAStringNorAnInteger_throwsWithoutQueryingOrders(
        mixed $orderNumber,
    ): void
    {
        $this->orderRepository->expects(self::never())->method('findOneBy');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Order number not found in request payload');

        $this->provider->getPayment(
            Request::create('/', 'POST', [
                'id' => 'pay_1',
                'object' => 'payment',
                'metadata' => ['order_number' => $orderNumber],
            ]),
            new PaymentMethod(),
        );
    }

    public function testGetPayment_withAJsonObjectAsOrderNumber_throwsWithoutQueryingOrders(): void
    {
        $this->orderRepository->expects(self::never())->method('findOneBy');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Order number not found in request payload');

        $this->provider->getPayment(
            Request::create(
                '/',
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                '{"id":"pay_1","object":"payment","metadata":{"order_number":{"a":1}}}',
            ),
            new PaymentMethod(),
        );
    }

    public function testGetPayment_whenTheOrderHasNoPaymentWithThePayloadId_throws(): void
    {
        [$order] = $this->orderWithPayment('pay_other');
        $this->ordersBy('number', 'ORD-001', $order);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Payment with ID "pay_1" not found in order "ORD-001"');

        $this->provider->getPayment($this->notification('ORD-001'), new PaymentMethod());
    }

    private function ordersBy(string $field, string|int $value, ?OrderInterface $order): void
    {
        $this->orderRepository->method('findOneBy')->willReturnCallback(
            function (array $criteria) use ($field, $value, $order): ?OrderInterface {
                $this->queriedCriteria[] = $criteria;

                return $criteria === [$field => $value] ? $order : null;
            },
        );
    }

    /**
     * @return array{Order, Payment}
     */
    private function orderWithPayment(string $paymentId): array
    {
        $payment = new Payment();
        $payment->setDetails(['payment_id' => $paymentId]);
        $order = new Order();
        $order->addPayment($payment);

        return [$order, $payment];
    }

    private function notification(string|int $orderReference): Request
    {
        return Request::create('/', 'POST', [
            'id' => 'pay_1',
            'object' => 'payment',
            'metadata' => ['order_number' => $orderReference],
        ]);
    }
}
