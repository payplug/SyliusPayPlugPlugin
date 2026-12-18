<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller\Api;

use Payplug\Exception\ConnectionException;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\OneySimulationController;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyEligibility;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluatorInterface;
use PayPlug\SyliusPayPlugPlugin\Oney\OneySimulationNormalizer;
use PayPlug\SyliusPayPlugPlugin\Provider\OneySimulation\OneySimulationDataProviderInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\ShopApiCartResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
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

final class OneySimulationControllerTest extends TestCase
{
    private const LIMITS = ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000];

    private OneyOrderEligibilityEvaluatorInterface&MockObject $evaluator;

    private OneySimulationDataProviderInterface&MockObject $simulationDataProvider;

    /** @var OrderRepositoryInterface<OrderInterface>&MockObject */
    private OrderRepositoryInterface&MockObject $orderRepository;

    private RecordingLogger $logger;

    private Order $order;

    protected function setUp(): void
    {
        $this->evaluator = $this->createMock(OneyOrderEligibilityEvaluatorInterface::class);
        $this->simulationDataProvider = $this->createMock(OneySimulationDataProviderInterface::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->logger = new RecordingLogger();

        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $this->order = new Order();
        $this->order->setChannel($channel);
        $this->order->setCurrencyCode('EUR');
        $this->orderRepository->method('findOneBy')->willReturnCallback(
            fn (array $criteria): ?Order => ['tokenValue' => 'tok_123'] === $criteria ? $this->order : null,
        );
    }

    public function testAnEligibleOrderGetsTheSimulationAsJson(): void
    {
        $this->evaluator->method('evaluate')->willReturn(new OneyEligibility([], self::LIMITS));
        $this->simulationDataProvider->expects(self::once())->method('getForCart')->with($this->order)->willReturn([
            'current_total' => 45845,
            'min_amount' => 10000,
            'max_amount' => 300000,
            'x3_with_fees' => [
                'installments' => [['date' => '2020-11-26T01:00:00.000000Z', 'amount' => 15281], ['date' => '2020-12-26T01:00:00.000000Z', 'amount' => 15283]],
                'total_cost' => 458,
                'effective_annual_percentage_rate' => 20.0,
                'down_payment_amount' => 15739,
            ],
        ]);

        $response = $this->controller()('tok_123');

        self::assertSame(200, $response->getStatusCode());
        $json = self::json($response);
        self::assertSame('EUR', $json['currency']);
        self::assertSame(45845, $json['currentTotal']);
        self::assertSame('oney_x3_with_fees', $json['choices'][0]['code']);
        self::assertSame(3, $json['choices'][0]['count']);
    }

    public function testAnIneligibleOrderIsRefusedWithoutCallingPayplug(): void
    {
        $reasons = [['code' => 'oney_amount_below_minimum', 'minAmount' => 10000, 'currency' => 'EUR']];
        $this->evaluator->method('evaluate')->willReturn(new OneyEligibility($reasons, self::LIMITS));
        $this->simulationDataProvider->expects(self::never())->method('getForCart');

        $response = $this->controller()('tok_123');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            ['code' => 'oney_order_ineligible', 'message' => 'The order cannot be paid with Oney.', 'reasons' => $reasons],
            self::json($response),
        );
    }

    public function testAnEmptySimulationIsABadGateway(): void
    {
        $this->evaluator->method('evaluate')->willReturn(new OneyEligibility([], self::LIMITS));
        $this->simulationDataProvider->method('getForCart')->willReturn([]);

        $response = $this->controller()('tok_123');

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('oney_simulation_unavailable', self::json($response)['code']);
    }

    /**
     * @dataProvider localesWithoutRegionProvider
     */
    public function testALocaleWithoutRegionIsABadGatewayWithoutCallingPayplug(string $localeCode): void
    {
        $this->order->setLocaleCode($localeCode);
        $this->evaluator->method('evaluate')->willReturn(new OneyEligibility([], self::LIMITS));
        $this->simulationDataProvider->expects(self::never())->method('getForCart');

        $response = $this->controller()('tok_123');

        self::assertSame(502, $response->getStatusCode());
        self::assertSame(
            ['code' => 'oney_simulation_unavailable', 'message' => 'The Oney simulation is currently unavailable.'],
            self::json($response),
        );
        self::assertSame(
            [['level' => 'warning', 'message' => 'PayPlug Oney simulation unavailable for a locale without region', 'context' => ['localeCode' => $localeCode]]],
            $this->logger->records,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function localesWithoutRegionProvider(): iterable
    {
        yield 'language only' => ['fr'];
        yield 'empty region' => ['fr_'];
    }

    /**
     * @dataProvider localesSentToPayplugProvider
     */
    public function testALocaleWithRegionOrNoLocaleGetsTheSimulation(?string $localeCode): void
    {
        if (null !== $localeCode) {
            $this->order->setLocaleCode($localeCode);
        }
        self::assertSame($localeCode, $this->order->getLocaleCode());
        $this->evaluator->method('evaluate')->willReturn(new OneyEligibility([], self::LIMITS));
        $this->simulationDataProvider->expects(self::once())->method('getForCart')->with($this->order)->willReturn([
            'current_total' => 45845,
            'min_amount' => 10000,
            'max_amount' => 300000,
            'x3_with_fees' => [
                'installments' => [['date' => '2020-11-26T01:00:00.000000Z', 'amount' => 15281], ['date' => '2020-12-26T01:00:00.000000Z', 'amount' => 15283]],
                'total_cost' => 458,
                'effective_annual_percentage_rate' => 20.0,
                'down_payment_amount' => 15739,
            ],
        ]);

        $response = $this->controller()('tok_123');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('oney_x3_with_fees', self::json($response)['choices'][0]['code']);
        self::assertSame([], $this->logger->records);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function localesSentToPayplugProvider(): iterable
    {
        yield 'language and region' => ['fr_FR'];
        yield 'no locale' => [null];
    }

    public function testAnUnknownTokenIsAJsonNotFound(): void
    {
        $this->evaluator->expects(self::never())->method('evaluate');
        $this->simulationDataProvider->expects(self::never())->method('getForCart');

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
        $this->simulationDataProvider->expects(self::never())->method('getForCart');

        $response = $this->controller()('tok_123');

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('order_not_found', self::json($response)['code']);
    }

    public function testAPlacedOrderIsAJsonConflict(): void
    {
        $this->order->setState(OrderInterface::STATE_NEW);
        $this->simulationDataProvider->expects(self::never())->method('getForCart');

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
        $this->simulationDataProvider->expects(self::never())->method('getForCart');

        $response = $this->controller()('tok_123');

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['code' => 'payplug_unavailable', 'message' => 'PayPlug is currently unavailable.'], self::json($response));
        self::assertSame([['level' => 'warning', 'message' => 'PayPlug Oney simulation unavailable', 'context' => ['reason' => $failure::class]]], $this->logger->records);
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function accountFailuresProvider(): iterable
    {
        yield 'empty account' => [new GatewayAccountUnavailableException('SENTINEL_ACCOUNT')];
        yield 'PayPlug API unreachable' => [new ConnectionException('SENTINEL_CONNECTION')];
    }

    private function controller(): OneySimulationController
    {
        $channelContext = $this->createMock(ChannelContextInterface::class);
        $channelContext->method('getChannel')->willReturn($this->order->getChannel());

        return new OneySimulationController(
            new ShopApiCartResolver($this->orderRepository, $channelContext, $this->createMock(UserContextInterface::class)),
            $this->evaluator,
            $this->simulationDataProvider,
            new OneySimulationNormalizer(new NullLogger()),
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
