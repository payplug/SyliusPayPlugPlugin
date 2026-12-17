<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use PayPlug\SyliusPayPlugPlugin\Exception\ShopApiException;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Channel\Context\ChannelNotFoundException;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;

/**
 * The cart a Shop API request designates by its token, within the channel of the request and
 * readable by the request user under the rule the Sylius Shop API applies to orders.
 */
final class ShopApiCartResolver
{
    /**
     * @param OrderRepositoryInterface<OrderInterface> $orderRepository
     */
    public function __construct(
        private OrderRepositoryInterface $orderRepository,
        private ChannelContextInterface $channelContext,
        private UserContextInterface $userContext,
    ) {
    }

    /**
     * @throws ShopApiException when no order of the request channel readable by the request user has this token (404) or the order is no longer a cart (409)
     */
    public function resolve(string $tokenValue): OrderInterface
    {
        $order = $this->orderRepository->findOneBy(['tokenValue' => $tokenValue]);
        if (!$order instanceof OrderInterface || !$this->isInRequestChannel($order) || !$this->isReadableByRequestUser($order)) {
            throw ShopApiException::orderNotFound();
        }

        if (OrderInterface::STATE_CART !== $order->getState()) {
            throw ShopApiException::orderNotInCartState();
        }

        return $order;
    }

    private function isInRequestChannel(OrderInterface $order): bool
    {
        try {
            $channelCode = $this->channelContext->getChannel()->getCode();
        } catch (ChannelNotFoundException) {
            return false;
        }

        return null !== $channelCode && $channelCode === $order->getChannel()?->getCode();
    }

    /**
     * A shop user reads their own orders only; a visitor reads the orders of a customer without
     * account and the orders placed as guest.
     */
    private function isReadableByRequestUser(OrderInterface $order): bool
    {
        $user = $this->userContext->getUser();
        $customer = $order->getCustomer();

        if ($user instanceof ShopUserInterface) {
            return null !== $customer && $customer === $user->getCustomer();
        }

        return null !== $user || !$customer instanceof CustomerInterface || null === $customer->getUser() || $order->isCreatedByGuest();
    }
}
