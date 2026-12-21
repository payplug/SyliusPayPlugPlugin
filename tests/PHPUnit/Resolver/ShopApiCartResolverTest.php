<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Resolver;

use PayPlug\SyliusPayPlugPlugin\Exception\ShopApiException;
use PayPlug\SyliusPayPlugPlugin\Resolver\ShopApiCartResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Channel\Context\ChannelNotFoundException;
use Sylius\Component\Core\Model\AdminUser;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;

final class ShopApiCartResolverTest extends TestCase
{
    /** @var OrderRepositoryInterface<OrderInterface>&MockObject */
    private OrderRepositoryInterface&MockObject $orderRepository;

    private ChannelContextInterface&MockObject $channelContext;

    private UserContextInterface&MockObject $userContext;

    private ShopApiCartResolver $resolver;

    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->channelContext = $this->createMock(ChannelContextInterface::class);
        $this->channelContext->method('getChannel')->willReturn(self::channel('WEB_FR'));
        $this->userContext = $this->createMock(UserContextInterface::class);
        $this->resolver = new ShopApiCartResolver($this->orderRepository, $this->channelContext, $this->userContext);
    }

    public function testACartOfTheRequestChannelIsReturned(): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $this->orderRepository->expects(self::once())->method('findOneBy')->with(['tokenValue' => 'tok_123'])->willReturn($order);

        self::assertSame($order, $this->resolver->resolve('tok_123'));
    }

    public function testAnUnknownTokenIsNotFound(): void
    {
        $this->orderRepository->method('findOneBy')->willReturn(null);

        $this->assertShopApiError(404, 'order_not_found', 'tok_unknown');
    }

    public function testAnOrderOfAnotherChannelIsNotFound(): void
    {
        $this->orderRepository->method('findOneBy')->willReturn(self::order('WEB_US', OrderInterface::STATE_CART));

        $this->assertShopApiError(404, 'order_not_found', 'tok_123');
    }

    public function testAnOrderWithoutChannelIsNotFound(): void
    {
        $order = new Order();
        $order->setState(OrderInterface::STATE_CART);
        $this->orderRepository->method('findOneBy')->willReturn($order);

        $this->assertShopApiError(404, 'order_not_found', 'tok_123');
    }

    public function testNoRequestChannelMeansNotFound(): void
    {
        $channelContext = $this->createMock(ChannelContextInterface::class);
        $channelContext->method('getChannel')->willThrowException(new ChannelNotFoundException());
        $this->orderRepository->method('findOneBy')->willReturn(self::order('WEB_FR', OrderInterface::STATE_CART));
        $this->resolver = new ShopApiCartResolver($this->orderRepository, $channelContext, $this->userContext);

        $this->assertShopApiError(404, 'order_not_found', 'tok_123');
    }

    public function testAVisitorReachesTheCartOfAGuestCustomer(): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $order->setCustomer(self::customer(withAccount: false));
        $this->orderRepository->method('findOneBy')->willReturn($order);
        $this->userContext->method('getUser')->willReturn(null);

        self::assertSame($order, $this->resolver->resolve('tok_123'));
    }

    public function testAVisitorReachesACartCreatedAsGuestByACustomerWithAnAccount(): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $order->setCustomer(self::customer(withAccount: true));
        $this->orderRepository->method('findOneBy')->willReturn($order);
        $this->userContext->method('getUser')->willReturn(null);

        self::assertSame($order, $this->resolver->resolve('tok_123'));
    }

    public function testAVisitorDoesNotReachTheCartOfACustomerWithAnAccount(): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $order->setCustomerWithAuthorization(self::customer(withAccount: true));
        $this->orderRepository->method('findOneBy')->willReturn($order);
        $this->userContext->method('getUser')->willReturn(null);

        $this->assertShopApiError(404, 'order_not_found', 'tok_123');
    }

    public function testAShopUserReachesTheirOwnCart(): void
    {
        $customer = self::customer(withAccount: true);
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $order->setCustomerWithAuthorization($customer);
        $this->orderRepository->method('findOneBy')->willReturn($order);
        $this->userContext->method('getUser')->willReturn($customer->getUser());

        self::assertSame($order, $this->resolver->resolve('tok_123'));
    }

    /**
     * @dataProvider cartsOfSomeoneElseProvider
     */
    public function testAShopUserDoesNotReachACartThatIsNotTheirs(?bool $otherCustomerHasAccount): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        if (null !== $otherCustomerHasAccount) {
            $order->setCustomer(self::customer(withAccount: $otherCustomerHasAccount));
        }
        $this->orderRepository->method('findOneBy')->willReturn($order);
        $this->userContext->method('getUser')->willReturn(self::customer(withAccount: true)->getUser());

        $this->assertShopApiError(404, 'order_not_found', 'tok_123');
    }

    /**
     * @return iterable<string, array{bool|null}>
     */
    public static function cartsOfSomeoneElseProvider(): iterable
    {
        yield 'cart of another customer with an account' => [true];
        yield 'cart of a guest customer' => [false];
        yield 'cart without customer' => [null];
    }

    public function testAnAdministratorIsNotRestricted(): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $order->setCustomerWithAuthorization(self::customer(withAccount: true));
        $this->orderRepository->method('findOneBy')->willReturn($order);
        $this->userContext->method('getUser')->willReturn(new AdminUser());

        self::assertSame($order, $this->resolver->resolve('tok_123'));
    }

    public function testARefusedCartAnswersLikeAnUnknownToken(): void
    {
        $order = self::order('WEB_FR', OrderInterface::STATE_CART);
        $order->setCustomerWithAuthorization(self::customer(withAccount: true));
        $this->orderRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?Order => ['tokenValue' => 'tok_123'] === $criteria ? $order : null,
        );
        $this->userContext->method('getUser')->willReturn(null);

        self::assertSame($this->errorBody('tok_unknown'), $this->errorBody('tok_123'));
    }

    /**
     * @dataProvider placedOrderStatesProvider
     */
    public function testAPlacedOrderIsAConflict(string $state): void
    {
        $this->orderRepository->method('findOneBy')->willReturn(self::order('WEB_FR', $state));

        $this->assertShopApiError(409, 'order_not_in_cart_state', 'tok_123');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function placedOrderStatesProvider(): iterable
    {
        yield 'new' => [OrderInterface::STATE_NEW];
        yield 'fulfilled' => [OrderInterface::STATE_FULFILLED];
        yield 'cancelled' => [OrderInterface::STATE_CANCELLED];
    }

    private function assertShopApiError(int $status, string $code, string $tokenValue): void
    {
        try {
            $this->resolver->resolve($tokenValue);
            self::fail('A ShopApiException was expected.');
        } catch (ShopApiException $exception) {
            $response = $exception->toResponse();
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($code, json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['code']);
        }
    }

    private function errorBody(string $tokenValue): string
    {
        try {
            $this->resolver->resolve($tokenValue);
        } catch (ShopApiException $exception) {
            $response = $exception->toResponse();

            return $response->getStatusCode() . ' ' . $response->getContent();
        }

        self::fail('A ShopApiException was expected.');
    }

    private static function customer(bool $withAccount): Customer
    {
        $customer = new Customer();
        $customer->setEmail('shopper@example.test');
        if ($withAccount) {
            $user = new ShopUser();
            $user->setCustomer($customer);
        }

        return $customer;
    }

    private static function order(string $channelCode, string $state): Order
    {
        $order = new Order();
        $order->setChannel(self::channel($channelCode));
        $order->setState($state);

        return $order;
    }

    private static function channel(string $code): Channel
    {
        $channel = new Channel();
        $channel->setCode($code);

        return $channel;
    }
}
