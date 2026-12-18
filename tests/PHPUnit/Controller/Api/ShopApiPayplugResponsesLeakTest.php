<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller\Api;

use Doctrine\Common\Collections\ArrayCollection;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\OneyChecker;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\OneyEligibilityController;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\OneySimulationController;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\ScalapayConfigurationController;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluator;
use PayPlug\SyliusPayPlugPlugin\Oney\OneySimulationNormalizer;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproEligibilityChecker;
use PayPlug\SyliusPayPlugPlugin\Provider\OneySimulation\OneySimulationDataProviderInterface;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolver;
use PayPlug\SyliusPayPlugPlugin\Resolver\ShopApiCartResolver;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetEnvironment;
use PayPlug\SyliusPayPlugPlugin\Validator\OneyInvalidDataRetriever;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemUnitInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Sylius\Component\Locale\Context\LocaleContextInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Runs the PayPlug Shop API endpoints against the real account resolver, evaluator and normalizer
 * with secrets planted in the gateway configs, the account payload and the simulation payload, so
 * that only the documented keys, and none of the secrets, reach the responses.
 */
final class ShopApiPayplugResponsesLeakTest extends TestCase
{
    private const SENTINELS = [
        'SENTINEL_CLIENT_ID',
        'SENTINEL_CLIENT_SECRET',
        'SENTINEL_TEST_SECRET',
        'SENTINEL_TOKEN',
        'SENTINEL_ACCOUNT_ID',
        'SENTINEL_ACCOUNT_EMAIL',
        'SENTINEL_PERMISSION',
        'SENTINEL_ONEY_CONFIG',
        'SENTINEL_SIMULATION',
        'SENTINEL_PPRO_EXTRA',
        'SENTINEL_WIDGET_EXTRA',
        'SENTINEL_CUSTOMER',
    ];

    private const ERROR_KEYS = ['code', 'message', 'reasons'];

    private const SCALAPAY_MERCHANT_TOKEN = 'PUBLIC_SCALAPAY_TOKEN';

    private Channel $channel;

    protected function setUp(): void
    {
        $this->channel = new Channel();
        $this->channel->setCode('WEB_FR');
    }

    /**
     * @dataProvider totalsProvider
     */
    public function testOneyEligibilityLeaksNothing(int $total): void
    {
        $json = $this->call($this->oneyEligibilityController($total));

        $this->assertNoSentinel($json);
        self::assertSame(['eligible', 'reasons', 'limits', 'maxItems'], array_keys($json));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function totalsProvider(): iterable
    {
        yield 'eligible' => [50000];
        yield 'below the minimum' => [5056];
    }

    public function testOneySimulationLeaksNothing(): void
    {
        $json = $this->call($this->oneySimulationController(50000));

        $this->assertNoSentinel($json);
        self::assertSame(['currency', 'currentTotal', 'minAmount', 'maxAmount', 'choices'], array_keys($json));
        self::assertIsArray($json['choices']);
        foreach ($json['choices'] as $choice) {
            self::assertIsArray($choice);
            self::assertSame(['code', 'downPaymentAmount', 'installments', 'count', 'totalCost', 'effectiveAnnualPercentageRate'], array_keys($choice));
        }
    }

    public function testOneySimulationRefusalLeaksNothing(): void
    {
        $json = $this->call($this->oneySimulationController(5056));

        $this->assertNoSentinel($json);
        self::assertSame('oney_order_ineligible', $json['code']);
        self::assertSame([], array_diff(array_keys($json), self::ERROR_KEYS));
    }

    public function testAnUnknownOrderLeaksNothing(): void
    {
        $json = $this->call($this->oneyEligibilityController(50000), 'tok_unknown');

        self::assertSame(['code' => 'order_not_found', 'message' => 'The order was not found.'], $json);
    }

    public function testScalapayChannelConfigurationLeaksNothing(): void
    {
        $localeContext = $this->createMock(LocaleContextInterface::class);
        $localeContext->method('getLocaleCode')->willReturn('fr_FR');
        $controller = new ScalapayConfigurationController(
            $this->channelContext(),
            $localeContext,
            $this->paymentMethodRepository($this->scalapayMethod()),
            new ScalapayShopConfigurationProvider(
                new PproEligibilityChecker(new NullLogger(), new MockClock('2026-11-19T09:00:00+00:00')),
                new ScalapayWidgetEnvironment('https://api.payplug.com'),
            ),
        );

        $json = $this->decode($controller());

        $this->assertNoSentinel($json);
        self::assertSame(['merchantToken', 'environment', 'language', 'widget', 'eligibility'], array_keys($json));
        self::assertSame(self::SCALAPAY_MERCHANT_TOKEN, $json['merchantToken']);
    }

    private function oneyEligibilityController(int $total): \Closure
    {
        $controller = new OneyEligibilityController($this->cartResolver($total), $this->evaluator(), new NullLogger());

        return $controller(...);
    }

    private function oneySimulationController(int $total): \Closure
    {
        $simulationDataProvider = $this->createMock(OneySimulationDataProviderInterface::class);
        $simulationDataProvider->method('getForCart')->willReturn([
            'current_total' => $total,
            'min_amount' => 10000,
            'max_amount' => 300000,
            'merchant_id' => 'SENTINEL_SIMULATION',
            'x3_with_fees' => [
                'installments' => [
                    ['date' => '2020-11-26T01:00:00.000000Z', 'amount' => 15281, 'reference' => 'SENTINEL_SIMULATION'],
                    ['date' => '2020-12-26T01:00:00.000000Z', 'amount' => 15283],
                ],
                'total_cost' => 458,
                'nominal_annual_percentage_rate' => 15.0,
                'effective_annual_percentage_rate' => 20.0,
                'down_payment_amount' => 15739,
                'contract' => 'SENTINEL_SIMULATION',
            ],
        ]);
        $controller = new OneySimulationController(
            $this->cartResolver($total),
            $this->evaluator(),
            $simulationDataProvider,
            new OneySimulationNormalizer(new NullLogger()),
            new NullLogger(),
        );

        return $controller(...);
    }

    private function evaluator(): OneyOrderEligibilityEvaluator
    {
        $account = [
            'id' => 'SENTINEL_ACCOUNT_ID',
            'email' => 'SENTINEL_ACCOUNT_EMAIL',
            'is_live' => false,
            'permissions' => ['can_use_oney' => true, 'SENTINEL_PERMISSION' => true],
            'configuration' => ['oney' => [
                'min_amounts' => ['EUR' => 10000],
                'max_amounts' => ['EUR' => 300000],
                'allowed_countries' => ['FR'],
                'secret' => 'SENTINEL_ONEY_CONFIG',
            ]],
        ];
        $client = $this->createMock(PayPlugApiClientInterface::class);
        $client->method('getAccount')->willReturn($account);
        $apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $apiClientFactory->method('createForPaymentMethod')->willReturn($client);

        return new OneyOrderEligibilityEvaluator(
            $this->paymentMethodRepository($this->oneyMethod()),
            new GatewayAccountResolver($apiClientFactory),
            new OneyChecker($client),
            new OneyInvalidDataRetriever(),
        );
    }

    private function cartResolver(int $total): ShopApiCartResolver
    {
        $customer = new Customer();
        $customer->setEmail('shopper@example.test');
        $customer->setFirstName('SENTINEL_CUSTOMER');
        $address = new Address();
        $address->setCountryCode('FR');
        $address->setPhoneNumber('+33612345678');
        $address->setStreet('SENTINEL_CUSTOMER');

        $order = $this->createMock(OrderInterface::class);
        $order->method('getChannel')->willReturn($this->channel);
        $order->method('getState')->willReturn(OrderInterface::STATE_CART);
        $order->method('getTotal')->willReturn($total);
        $order->method('getCurrencyCode')->willReturn('EUR');
        $order->method('getItemUnits')->willReturn(new ArrayCollection([$this->createStub(OrderItemUnitInterface::class)]));
        $order->method('getShippingAddress')->willReturn($address);
        $order->method('getBillingAddress')->willReturn($address);
        $order->method('getCustomer')->willReturn($customer);

        $orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $orderRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?OrderInterface => ['tokenValue' => 'tok_123'] === $criteria ? $order : null,
        );

        return new ShopApiCartResolver($orderRepository, $this->channelContext(), $this->createMock(UserContextInterface::class));
    }

    private function channelContext(): ChannelContextInterface
    {
        $channelContext = $this->createMock(ChannelContextInterface::class);
        $channelContext->method('getChannel')->willReturn($this->channel);

        return $channelContext;
    }

    private function paymentMethodRepository(PaymentMethodInterface $paymentMethod): PaymentMethodRepositoryInterface
    {
        $repository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $repository->method('findOneEnabledByGatewayNameAndChannel')->willReturn($paymentMethod);

        return $repository;
    }

    private function oneyMethod(): PaymentMethod
    {
        return self::paymentMethod(OneyGatewayFactory::FACTORY_NAME, self::plantedSecrets() + ['fees_for' => 'client']);
    }

    private function scalapayMethod(): PaymentMethod
    {
        return self::paymentMethod(ScalapayGatewayFactory::FACTORY_NAME, self::plantedSecrets() + [
            'payment_method' => [
                'enabled' => true,
                'default_amount' => ['min' => 500, 'max' => 200000],
                'live' => true,
                'refreshed_at' => '2026-11-19T09:00:00+00:00',
                'merchant_token' => self::SCALAPAY_MERCHANT_TOKEN,
                'api_secret' => 'SENTINEL_PPRO_EXTRA',
            ],
            'scalapay_widget' => [
                'product' => ['enabled' => true, 'amount_selector' => '.price', 'secret' => 'SENTINEL_WIDGET_EXTRA'],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function plantedSecrets(): array
    {
        return [
            'live' => true,
            'live_client' => ['client_id' => 'SENTINEL_CLIENT_ID', 'client_secret' => 'SENTINEL_CLIENT_SECRET'],
            'test_client' => ['client_id' => 'SENTINEL_CLIENT_ID', 'client_secret' => 'SENTINEL_TEST_SECRET'],
            'access_token' => 'SENTINEL_TOKEN',
            'secretKey' => 'SENTINEL_TOKEN',
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function paymentMethod(string $factoryName, array $config): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factoryName);
        $gatewayConfig->setGatewayName($factoryName);
        $gatewayConfig->setConfig($config);
        $paymentMethod = new PaymentMethod();
        $paymentMethod->setCode($factoryName);
        $paymentMethod->setGatewayConfig($gatewayConfig);

        return $paymentMethod;
    }

    /**
     * @return array<string, mixed>
     */
    private function call(\Closure $controller, string $tokenValue = 'tok_123'): array
    {
        $response = $controller($tokenValue);
        self::assertInstanceOf(JsonResponse::class, $response);

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $json
     */
    private function assertNoSentinel(array $json): void
    {
        $encoded = json_encode($json, \JSON_THROW_ON_ERROR);
        foreach (self::SENTINELS as $sentinel) {
            self::assertStringNotContainsString($sentinel, $encoded);
        }
    }
}
