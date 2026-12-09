<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Entity;

use PayPlug\SyliusPayPlugPlugin\Entity\PayPlugPaymentReference;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Payment;

final class PayPlugPaymentReferenceTest extends TestCase
{
    public function testConstruct_holdsThePaymentAndTheReference(): void
    {
        $payment = new Payment();

        $reference = new PayPlugPaymentReference($payment, 'pay_abc');

        self::assertSame($payment, $reference->getPayment());
        self::assertSame('pay_abc', $reference->getReference());
        self::assertNull($reference->getId());
    }
}
