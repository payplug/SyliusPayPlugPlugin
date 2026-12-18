<?php

declare(strict_types=1);

/*
 * Inserts one card through CardInserter on a connection of its own, for the concurrency case of
 * Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database\CardInserterTest.
 *
 * Usage: php insert_card.php <customer id> <payment method id> <external id>
 * Prints "ready" right before the insert, then "true" (inserted) or "false" (already stored).
 */

use Doctrine\Persistence\ManagerRegistry;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserter;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\TestApplication\Kernel;

$root = dirname(__DIR__, 4);
require $root . '/vendor/autoload.php';
require $root . '/vendor/sylius/test-application/config/bootstrap.php';

[, $customerId, $paymentMethodId, $externalId] = $argv;

$kernel = new Kernel((string) $_SERVER['APP_ENV'], '1' === $_SERVER['APP_DEBUG']);
$kernel->boot();
$managerRegistry = $kernel->getContainer()->get('doctrine');
assert($managerRegistry instanceof ManagerRegistry);
$entityManager = $managerRegistry->getManagerForClass(Card::class);
assert(null !== $entityManager);
$customer = $entityManager->find(CustomerInterface::class, (int) $customerId);
assert($customer instanceof CustomerInterface);
$paymentMethod = $entityManager->find(PaymentMethodInterface::class, (int) $paymentMethodId);
assert($paymentMethod instanceof PaymentMethodInterface);

$card = (new Card())
    ->setExternalId($externalId)
    ->setLast4('0002')
    ->setCountryCode('FR')
    ->setExpirationMonth(1)
    ->setExpirationYear(2031)
    ->setBrand('MASTERCARD')
    ->setIsLive(false)
    ->setCustomer($customer)
    ->setPaymentMethod($paymentMethod);

echo "ready\n";
fflush(\STDOUT);

echo (new CardInserter($managerRegistry))->insertIfAbsent($card) ? "true\n" : "false\n";
