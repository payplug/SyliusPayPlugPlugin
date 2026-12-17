<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Handler;

use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Repository\CustomerRepositoryInterface;
use Sylius\Component\User\Canonicalizer\CanonicalizerInterface;
use Webmozart\Assert\Assert;

/**
 * Applies the email entered in the Oney complete-info popin to an order the caller owns, as checked
 * by OneyCompleteInfoOwnershipChecker.
 */
final class OneyCompleteInfoEmailHandler
{
    /**
     * @param CustomerRepositoryInterface<CustomerInterface> $customerRepository
     */
    public function __construct(
        private CustomerRepositoryInterface $customerRepository,
        private CanonicalizerInterface $canonicalizer,
    ) {
    }

    public function handle(OrderInterface $order, string $email): OneyCompleteInfoEmailResult
    {
        $email = \trim($email);
        $orderCustomer = $order->getCustomer();
        Assert::isInstanceOf($orderCustomer, CustomerInterface::class);

        $existingCustomer = $this->customerRepository->findOneBy(['emailCanonical' => $this->canonicalizer->canonicalize($email)]);
        if (!$existingCustomer instanceof CustomerInterface) {
            $orderCustomer->setEmail($email);

            return OneyCompleteInfoEmailResult::Updated;
        }

        return $this->attachExistingCustomer($order, $orderCustomer, $existingCustomer);
    }

    private function attachExistingCustomer(
        OrderInterface $order,
        CustomerInterface $orderCustomer,
        CustomerInterface $existingCustomer,
    ): OneyCompleteInfoEmailResult {
        if ($existingCustomer === $orderCustomer) {
            return OneyCompleteInfoEmailResult::Unchanged;
        }

        if (null !== $existingCustomer->getUser() || null !== $orderCustomer->getUser()) {
            return OneyCompleteInfoEmailResult::Taken;
        }

        $order->setCustomer($existingCustomer);

        return OneyCompleteInfoEmailResult::GuestCustomerReused;
    }
}
