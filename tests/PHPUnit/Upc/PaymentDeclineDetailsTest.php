<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Upc;

use PayPlug\SyliusPayPlugPlugin\Upc\PaymentDeclineDetails;
use PHPUnit\Framework\TestCase;

final class PaymentDeclineDetailsTest extends TestCase
{
    private const DECLINED_BODY = '{"id":"pay_test_123","execCode":"4001","message":"Transaction refused.","advice":{"action":"DO_NOT_RETRY"},"operationIds":["op_test_1"],"customer":{"email":"shopper@example.com"}}';

    public function testFromBody_readsCodeReasonAndRetryAdvice(): void
    {
        self::assertSame(
            ['code' => '4001', 'reason' => 'Transaction refused.', 'retry_advice' => 'DO_NOT_RETRY'],
            PaymentDeclineDetails::fromBody(self::DECLINED_BODY)->toArray(),
        );
    }

    public function testFromBody_withARetryBlock_readsOnlyTheAdviceAction(): void
    {
        $body = '{"execCode":"4001","advice":{"action":"RETRY","retry":{"retryAfter":"2026-12-15T10:00:00Z"}}}';

        self::assertSame('RETRY', PaymentDeclineDetails::fromBody($body)->toArray()['retry_advice']);
    }

    public function testFromBody_withMissingFields_returnsNulls(): void
    {
        self::assertSame(
            ['code' => null, 'reason' => null, 'retry_advice' => null],
            PaymentDeclineDetails::fromBody('{"id":"pay_test_123"}')->toArray(),
        );
    }

    /**
     * @dataProvider malformedBodyProvider
     */
    public function testFromBody_withMalformedJson_returnsNulls(string $body): void
    {
        self::assertSame(
            ['code' => null, 'reason' => null, 'retry_advice' => null],
            PaymentDeclineDetails::fromBody($body)->toArray(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedBodyProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'not json' => ['not json'];
        yield 'truncated' => ['{"execCode":"4001","message":'];
        yield 'json scalar' => ['"4001"'];
        yield 'json null' => ['null'];
    }

    public function testFromBody_ignoresNonStringValues(): void
    {
        $body = '{"execCode":4001,"message":{"text":"Transaction refused."},"advice":"DO_NOT_RETRY"}';

        self::assertSame(
            ['code' => null, 'reason' => null, 'retry_advice' => null],
            PaymentDeclineDetails::fromBody($body)->toArray(),
        );
    }

    public function testFromBody_withANonStringAdviceAction_returnsANullRetryAdvice(): void
    {
        self::assertNull(PaymentDeclineDetails::fromBody('{"advice":{"action":7}}')->toArray()['retry_advice']);
    }

    public function testFromBody_neverCopiesOtherBodyKeys(): void
    {
        $details = PaymentDeclineDetails::fromBody(self::DECLINED_BODY)->toArray();

        self::assertSame(['code', 'reason', 'retry_advice'], \array_keys($details));
        self::assertStringNotContainsString('shopper@example.com', (string) \json_encode($details));
    }
}
