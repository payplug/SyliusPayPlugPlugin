<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Exception;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PHPUnit\Framework\TestCase;

final class InvalidPaymentRequestPayloadExceptionTest extends TestCase
{
    public function testSingleExposesOneViolationAndItsCode(): void
    {
        $exception = InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::UNKNOWN_KEY, 'payload.foo');

        self::assertSame('payload.unknown_key', $exception->getViolationCode());
        self::assertSame([['code' => 'payload.unknown_key', 'path' => 'payload.foo']], $exception->getViolations());
    }

    public function testFromViolationsKeepsEveryViolationAndReportsTheFirstCode(): void
    {
        $exception = InvalidPaymentRequestPayloadException::fromViolations([
            ['code' => InvalidPaymentRequestPayloadException::TOO_LONG, 'path' => 'payload.payplug_card_choice'],
            ['code' => InvalidPaymentRequestPayloadException::UNKNOWN_KEY, 'path' => 'payload.foo'],
        ]);

        self::assertSame('payload.too_long', $exception->getViolationCode());
        self::assertCount(2, $exception->getViolations());
    }

    public function testResponseDataCarriesTheCodesForTheClient(): void
    {
        $exception = InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE, 'payload.payplug_card_choice');

        self::assertSame([
            'error' => 'payload.card_not_available',
            'violations' => [['code' => 'payload.card_not_available', 'path' => 'payload.payplug_card_choice']],
        ], $exception->toResponseData());
    }

    public function testTheMessageNamesTheCodesOnly(): void
    {
        $exception = InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::INVALID_VALUE, 'payload.oney_payment_choice');

        self::assertSame('Invalid payment request payload: payload.invalid_value.', $exception->getMessage());
    }

    public function testEveryCodeHasATranslationKey(): void
    {
        self::assertSame(
            'payplug_sylius_payplug_plugin.payload.card_requires_customer',
            InvalidPaymentRequestPayloadException::translationKey(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER),
        );
        self::assertCount(7, InvalidPaymentRequestPayloadException::CODES);
    }
}
