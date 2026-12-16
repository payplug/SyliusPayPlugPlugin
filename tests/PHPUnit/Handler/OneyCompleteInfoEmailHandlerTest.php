<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Handler;

use PayPlug\SyliusPayPlugPlugin\Handler\OneyCompleteInfoEmailHandler;
use PayPlug\SyliusPayPlugPlugin\Handler\OneyCompleteInfoEmailResult;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\Repository\CustomerRepositoryInterface;
use Sylius\Component\User\Canonicalizer\Canonicalizer;

final class OneyCompleteInfoEmailHandlerTest extends TestCase
{
    /** @var list<CustomerInterface> */
    private array $customers = [];

    private OneyCompleteInfoEmailHandler $handler;

    protected function setUp(): void
    {
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('findOneBy')->willReturnCallback(function (array $criteria): ?CustomerInterface {
            self::assertSame(['emailCanonical'], \array_keys($criteria));
            foreach ($this->customers as $customer) {
                if ($customer->getEmailCanonical() === $criteria['emailCanonical']) {
                    return $customer;
                }
            }

            return null;
        });

        $this->handler = new OneyCompleteInfoEmailHandler($customerRepository, new Canonicalizer());
    }

    public function testFreeEmailIsWrittenOnTheGuestCustomerOfTheOrder(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'me@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::Updated, $result);
        self::assertSame($orderCustomer, $order->getCustomer());
        self::assertSame('me@mail.com', $orderCustomer->getEmail());
    }

    public function testFreeEmailIsWrittenOnTheCustomerWithAccountOfTheOrder(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com', withAccount: true);
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'me@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::Updated, $result);
        self::assertSame('me@mail.com', $orderCustomer->getEmail());
    }

    public function testFreeEmailIsWrittenWithoutSurroundingSpaces(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');

        $this->handler->handle($this->order($orderCustomer), '  me@mail.com ');

        self::assertSame('me@mail.com', $orderCustomer->getEmail());
    }

    public function testOwnEmailChangesNothing(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'ME+1@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::Unchanged, $result);
        self::assertSame($orderCustomer, $order->getCustomer());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    public function testEmailOfACustomerWithAccountIsRefusedForAGuestOrder(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $this->customer('other@mail.com', withAccount: true);
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'other@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::Taken, $result);
        $this->assertNothingWritten($order, $orderCustomer);
    }

    /**
     * @dataProvider emailVariants
     */
    public function testEmailOfACustomerWithAccountIsRefusedWhateverItsCaseOrSpaces(string $email): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $this->customer('other@mail.com', withAccount: true);
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, $email);

        self::assertSame(OneyCompleteInfoEmailResult::Taken, $result);
        $this->assertNothingWritten($order, $orderCustomer);
    }

    public static function emailVariants(): iterable
    {
        yield 'upper case' => ['Other@Mail.com'];
        yield 'surrounding spaces' => [' other@mail.com  '];
    }

    public function testEmailOfAnotherCustomerWithAccountIsRefusedForACustomerWithAccount(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com', withAccount: true);
        $this->customer('other@mail.com', withAccount: true);
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'other@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::Taken, $result);
        $this->assertNothingWritten($order, $orderCustomer);
    }

    public function testEmailOfAGuestCustomerIsRefusedForACustomerWithAccount(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com', withAccount: true);
        $this->customer('other@mail.com');
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'other@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::Taken, $result);
        $this->assertNothingWritten($order, $orderCustomer);
    }

    public function testEmailOfAGuestCustomerMovesAGuestOrderToThatCustomer(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $returningGuest = $this->customer('me@mail.com');
        $order = $this->order($orderCustomer);

        $result = $this->handler->handle($order, 'Me@mail.com');

        self::assertSame(OneyCompleteInfoEmailResult::GuestCustomerReused, $result);
        self::assertSame($returningGuest, $order->getCustomer());
        self::assertSame('me@mail.com', $returningGuest->getEmail());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    private function assertNothingWritten(OrderInterface $order, CustomerInterface $orderCustomer): void
    {
        self::assertSame($orderCustomer, $order->getCustomer());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    private function customer(string $email, bool $withAccount = false): CustomerInterface
    {
        $customer = new Customer();
        $customer->setEmail($email);
        $customer->setEmailCanonical(\mb_strtolower($email));
        if ($withAccount) {
            $customer->setUser(new ShopUser());
        }
        $this->customers[] = $customer;

        return $customer;
    }

    private function order(CustomerInterface $customer): OrderInterface
    {
        $order = new Order();
        $order->setCustomer($customer);

        return $order;
    }
}
