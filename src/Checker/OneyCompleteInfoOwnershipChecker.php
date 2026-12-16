<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Checker;

use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class OneyCompleteInfoOwnershipChecker
{
    /**
     * The order of a customer with an account belongs to that logged-in customer, the order of a
     * guest customer belongs to the visitor whose session cart it is.
     */
    public function isOwner(OrderInterface $order, ?OrderInterface $sessionCart, ?UserInterface $user): bool
    {
        $customer = $order->getCustomer();
        if (!$customer instanceof CustomerInterface) {
            return false;
        }

        if (null !== $customer->getUser()) {
            return $user instanceof ShopUserInterface && $user->getCustomer() === $customer;
        }

        return $sessionCart === $order;
    }
}
