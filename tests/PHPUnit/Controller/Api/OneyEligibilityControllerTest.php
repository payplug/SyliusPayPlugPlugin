<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller\Api;

use Payplug\Exception\ConnectionException;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\OneyEligibilityController;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyEligibility;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluatorInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\ShopApiCartResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class OneyEligibilityControllerTest extends TestCase
{
    private OneyOrderEligibilityEvaluatorInterface&MockObject $evaluator;

    /** @var OrderRepositoryInterface<OrderInterface>&MockObject */
    private OrderRepositoryInterface&MockObject $orderRepository;

    private RecordingLogger $logger;

    private Order $order;

    protected function setUp(): void
    {
        $this->evaluator = $this->createMock(OneyOrderEligibilityEvaluatorInterface::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->logger = new RecordingLogger();

        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $this->order = new Order();
        $this->order->setChannel($channel);
        $this->orderRepository->method('findOneBy')->willReturnCallback(
            fn (array $criteria): ?Order => ['tokenValue' => 'tok_123'] === $criteria ? $this->order : null,
        );
    }

    public function testAnEligibleOrderReturnsTheVerdictAndTheLimits(): void
    {
        $this->evaluator->expects(self::once())->method('evaluate')->with($this->order)
            ->willReturn(new OneyEligibility([], ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000]));

        $response = $this->controller()('tok_123');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['eligible' => true, 'reasons' => [], 'limits' => ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000], 'maxItems' => 999],
            self::json($response),
        );
    }

    public function testAnIneligibleOrderIsAnAnswerWithItsReasons(): void
    {
        $this->evaluator->method('evaluate')->willReturn(new OneyEligibility(
            [['code' => 'oney_amount_below_minimum', 'minAmount' => 10000, 'currency' => 'EUR']],
            ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000],
        ));

        $response = $this->controller()('tok_123');

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse(self::json($response)['eligible']);
        self::assertSame('oney_amount_below_minimum', self::json($response)['reasons'][0]['code']);
    }

    public function testAnUnknownTokenIsAJsonNotFound(): void
    {
        $this->evaluator->expects(self::never())->method('evaluate');

        $response = $this->controller()('tok_unknown');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('order_not_found', self::json($response)['code']);
    }

    public function testAVisitorGetsNotFoundForTheCartOfACustomerWithAnAccount(): void
    {
        $customer = new Customer();
        $customer->setEmail('shopper@example.test');
        (new ShopUser())->setCustomer($customer);
        $this->order->setCustomerWithAuthorization($customer);
        $this->evaluator->expects(self::never())->method('evaluate');

        $response = $this->controller()('tok_123');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('order_not_found', self::json($response)['code']);
    }

    public function testAPlacedOrderIsAJsonConflict(): void
    {
        $this->order->setState(OrderInterface::STATE_NEW);
        $this->evaluator->expects(self::never())->method('evaluate');

        $response = $this->controller()('tok_123');

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('order_not_in_cart_state', self::json($response)['code']);
    }

    /**
     * @dataProvider accountFailuresProvider
     */
    public function testAnUnreadableAccountIsAJsonServiceUnavailable(\Throwable $failure): void
    {
        $this->evaluator->method('evaluate')->willThrowException($failure);

        $response = $this->controller()('tok_123');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('payplug_unavailable', self::json($response)['code']);
        self::assertStringNotContainsString('SENTINEL', (string) $response->getContent());
        self::assertSame([['level' => 'warning', 'message' => 'PayPlug Oney eligibility unavailable', 'context' => ['reason' => $failure::class]]], $this->logger->records);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function accountFailuresProvider(): iterable
    {
        yield 'gateway not connected' => [new GatewayConfigurationException('SENTINEL_CONFIG')];
        yield 'empty account' => [new GatewayAccountUnavailableException('SENTINEL_ACCOUNT')];
        yield 'PayPlug API unreachable' => [new ConnectionException('SENTINEL_CONNECTION')];
    }

    public function testAnUnrelatedFailureIsNotTurnedIntoAnAnswer(): void
    {
        $this->evaluator->method('evaluate')->willThrowException(new \LogicException('unrelated'));

        $this->expectException(\LogicException::class);

        $this->controller()('tok_123');
    }

    private function controller(): OneyEligibilityController
    {
        $channelContext = $this->createMock(ChannelContextInterface::class);
        $channelContext->method('getChannel')->willReturn($this->order->getChannel());

        return new OneyEligibilityController(
            new ShopApiCartResolver($this->orderRepository, $channelContext, $this->createMock(UserContextInterface::class)),
            $this->evaluator,
            $this->logger,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
