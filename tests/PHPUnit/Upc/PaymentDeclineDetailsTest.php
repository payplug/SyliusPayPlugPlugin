<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Upc;

use PayPlug\SyliusPayPlugPlugin\Upc\PaymentDeclineDetails;
use PHPUnit\Framework\TestCase;

final class PaymentDeclineDetailsTest extends TestCase
{
    private const DECLINED_RESPONSE = [
        'id' => 'pay_test_123',
        'execCode' => '4001',
        'message' => 'Transaction refused.',
        'advice' => ['action' => 'DO_NOT_RETRY'],
        'operationIds' => ['op_test_1'],
        'customer' => ['email' => 'shopper@example.com'],
    ];

    public function testFromResponse_onAnIssuerRefusal_readsReasonAndRetryAdvice(): void
    {
        self::assertSame(
            ['reason' => 'Transaction refused.', 'retry_advice' => 'DO_NOT_RETRY'],
            PaymentDeclineDetails::fromResponse('4001', self::DECLINED_RESPONSE)->toArray(),
        );
    }

    /**
     * @dataProvider issuerRefusalExecCodeProvider
     */
    public function testFromResponse_withAFourDigitCodeStartingWithFour_readsTheReason(string $execCode): void
    {
        self::assertSame(
            'Transaction refused.',
            PaymentDeclineDetails::fromResponse($execCode, ['message' => 'Transaction refused.'])->toArray()['reason'],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function issuerRefusalExecCodeProvider(): iterable
    {
        yield 'lowest' => ['4000'];
        yield 'common refusal' => ['4001'];
        yield 'highest' => ['4999'];
    }

    /**
     * @dataProvider otherThanIssuerRefusalExecCodeProvider
     */
    public function testFromResponse_withAnyOtherCode_leavesTheReasonNullAndKeepsTheRetryAdvice(string $execCode): void
    {
        $response = ['message' => 'Fraud suspected by the risk engine.', 'advice' => ['action' => 'DO_NOT_RETRY']];

        self::assertSame(
            ['reason' => null, 'retry_advice' => 'DO_NOT_RETRY'],
            PaymentDeclineDetails::fromResponse($execCode, $response)->toArray(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherThanIssuerRefusalExecCodeProvider(): iterable
    {
        yield 'technical 5xxx' => ['5001'];
        yield 'functional 2xxx' => ['2008'];
        yield 'fraud 6xxx' => ['6001'];
        yield 'mapped to failed 0002' => ['0002'];
        yield 'five digits' => ['40011'];
        yield 'three digits' => ['401'];
        yield 'non digit' => ['40a1'];
        yield 'leading space' => [' 4001'];
        yield 'trailing newline' => ["4001\n"];
        yield 'empty' => [''];
    }

    public function testFromResponse_withARetryBlock_readsOnlyTheAdviceAction(): void
    {
        $response = ['advice' => ['action' => 'RETRY', 'retry' => ['retryAfter' => '2026-12-15T10:00:00Z']]];

        self::assertSame('RETRY', PaymentDeclineDetails::fromResponse('4001', $response)->toArray()['retry_advice']);
    }

    public function testFromResponse_onAnIssuerRefusalWithoutMessageOrAdvice_returnsNulls(): void
    {
        self::assertSame(
            ['reason' => null, 'retry_advice' => null],
            PaymentDeclineDetails::fromResponse('4001', ['id' => 'pay_test_123'])->toArray(),
        );
    }

    public function testFromResponse_ignoresNonStringValues(): void
    {
        $response = ['message' => ['text' => 'Transaction refused.'], 'advice' => 'DO_NOT_RETRY'];

        self::assertSame(
            ['reason' => null, 'retry_advice' => null],
            PaymentDeclineDetails::fromResponse('4001', $response)->toArray(),
        );
    }

    public function testFromResponse_withANonStringAdviceAction_returnsANullRetryAdvice(): void
    {
        self::assertNull(PaymentDeclineDetails::fromResponse('4001', ['advice' => ['action' => 7]])->toArray()['retry_advice']);
    }

    public function testFromResponse_neverCopiesOtherResponseKeys(): void
    {
        $details = PaymentDeclineDetails::fromResponse('4001', self::DECLINED_RESPONSE)->toArray();

        self::assertSame(['reason', 'retry_advice'], \array_keys($details));
        self::assertStringNotContainsString('shopper@example.com', (string) \json_encode($details));
    }

    /**
     * @dataProvider issuerRefusalExecCodeProvider
     */
    public function testIsIssuerRefusal_withAFourDigitCodeStartingWithFour_isTrue(string $execCode): void
    {
        self::assertTrue(PaymentDeclineDetails::isIssuerRefusal($execCode));
    }

    /**
     * @dataProvider otherThanIssuerRefusalExecCodeProvider
     */
    public function testIsIssuerRefusal_withAnyOtherCode_isFalse(string $execCode): void
    {
        self::assertFalse(PaymentDeclineDetails::isIssuerRefusal($execCode));
    }
}
