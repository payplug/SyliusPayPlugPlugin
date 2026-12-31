<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentRequest;

use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayload;
use PHPUnit\Framework\TestCase;

final class PaymentRequestPayloadTest extends TestCase
{
    public function testEmptyHasNoChoice(): void
    {
        $payload = PaymentRequestPayload::empty();

        self::assertNull($payload->oneyPaymentChoice);
        self::assertNull($payload->payplugCardChoice);
        self::assertFalse($payload->integratedPayment);
        self::assertTrue($payload->isEmpty());
    }

    public function testAChoiceMakesItNonEmpty(): void
    {
        self::assertFalse((new PaymentRequestPayload(payplugCardChoice: '7'))->isEmpty());
        self::assertFalse((new PaymentRequestPayload(oneyPaymentChoice: 'oney_x4_with_fees'))->isEmpty());
        self::assertFalse((new PaymentRequestPayload(integratedPayment: true))->isEmpty());
    }
}
