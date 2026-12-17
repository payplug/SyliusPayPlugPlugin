<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Checker;

use PayPlug\SyliusPayPlugPlugin\Checker\OneyCompleteInfoOwnershipChecker;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\AdminUser;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\OrderPaymentStates;

final class OneyCompleteInfoOwnershipCheckerTest extends TestCase
{
    private OneyCompleteInfoOwnershipChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new OneyCompleteInfoOwnershipChecker();
    }

    public function testGuestOwnsTheOrderWhenItIsTheSessionCart(): void
    {
        $order = $this->order(new Customer());

        self::assertTrue($this->checker->isOwner($order, $order, null));
    }

    public function testGuestDoesNotOwnTheOrderWhenTheSessionCartIsAnotherOrder(): void
    {
        $order = $this->order(new Customer());

        self::assertFalse($this->checker->isOwner($order, $this->order(new Customer()), null));
    }

    public function testGuestDoesNotOwnTheOrderWithoutSessionCart(): void
    {
        self::assertFalse($this->checker->isOwner($this->order(new Customer()), null, null));
    }

    public function testLoggedInCustomerOwnsTheOrderOfTheirCustomer(): void
    {
        $user = $this->shopUser();
        $order = $this->order($user->getCustomer());

        self::assertTrue($this->checker->isOwner($order, $order, $user));
    }

    public function testLoggedInCustomerOwnsTheOrderOfTheirCustomerWhateverTheSessionCart(): void
    {
        $user = $this->shopUser();

        self::assertTrue($this->checker->isOwner($this->order($user->getCustomer()), null, $user));
    }

    public function testAnotherLoggedInCustomerDoesNotOwnTheOrder(): void
    {
        $order = $this->order($this->shopUser()->getCustomer());

        self::assertFalse($this->checker->isOwner($order, $order, $this->shopUser()));
    }

    public function testAnonymousCallerDoesNotOwnTheOrderOfACustomerWithAccountEvenAsSessionCart(): void
    {
        $order = $this->order($this->shopUser()->getCustomer());

        self::assertFalse($this->checker->isOwner($order, $order, null));
    }

    public function testUserOtherThanAShopUserDoesNotOwnTheOrderOfACustomerWithAccount(): void
    {
        $order = $this->order($this->shopUser()->getCustomer());

        self::assertFalse($this->checker->isOwner($order, $order, new AdminUser()));
    }

    public function testLoggedInCustomerDoesNotOwnAGuestOrderOutsideTheSessionCart(): void
    {
        $order = $this->order(new Customer());

        self::assertFalse($this->checker->isOwner($order, null, $this->shopUser()));
    }

    public function testNobodyOwnsAnOrderWithoutCustomer(): void
    {
        $order = new Order();

        self::assertFalse($this->checker->isOwner($order, $order, null));
    }

    /**
     * @dataProvider paymentStatesOfAPlacedOrder
     */
    public function testGuestDoesNotOwnAPlacedGuestOrderOutsideTheSessionCart(string $paymentState): void
    {
        $order = $this->order(new Customer());
        $order->setState(OrderInterface::STATE_NEW);
        $order->setPaymentState($paymentState);

        self::assertFalse($this->checker->isOwner($order, $this->order(new Customer()), null));
        self::assertFalse($this->checker->isOwner($order, null, null));
    }

    public static function paymentStatesOfAPlacedOrder(): iterable
    {
        yield OrderPaymentStates::STATE_AWAITING_PAYMENT => [OrderPaymentStates::STATE_AWAITING_PAYMENT];
        yield OrderPaymentStates::STATE_PAID => [OrderPaymentStates::STATE_PAID];
    }

    private function order(?CustomerInterface $customer): OrderInterface
    {
        $order = new Order();
        $order->setCustomer($customer);

        return $order;
    }

    private function shopUser(): ShopUserInterface
    {
        $user = new ShopUser();
        $user->setCustomer(new Customer());

        return $user;
    }
}
