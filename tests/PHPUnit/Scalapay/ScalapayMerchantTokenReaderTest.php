<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Scalapay;

use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayMerchantTokenReader;
use PHPUnit\Framework\TestCase;

final class ScalapayMerchantTokenReaderTest extends TestCase
{
    /**
     * @dataProvider modesProvider
     */
    public function testTheTokenFetchedInTheCurrentModeIsRead(bool $live): void
    {
        self::assertSame('TESTTOKEN1', ScalapayMerchantTokenReader::read([
            'live' => $live,
            'payment_method' => ['live' => $live, 'merchant_token' => 'TESTTOKEN1'],
        ]));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function modesProvider(): iterable
    {
        yield 'TEST' => [false];
        yield 'LIVE' => [true];
    }

    /**
     * @dataProvider configsWithoutUsableToken
     *
     * @param array<string, mixed> $config
     */
    public function testNoTokenIsReadWhenItIsNotUsable(array $config): void
    {
        self::assertNull(ScalapayMerchantTokenReader::read($config));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function configsWithoutUsableToken(): iterable
    {
        yield 'no PayPlug block' => [['live' => false]];
        yield 'block without token' => [['live' => false, 'payment_method' => ['live' => false]]];
        yield 'empty token' => [['live' => false, 'payment_method' => ['live' => false, 'merchant_token' => '']]];
        yield 'token fetched for LIVE while the gateway is in TEST' => [['live' => false, 'payment_method' => ['live' => true, 'merchant_token' => 'TOKEN']]];
        yield 'token fetched for TEST while the gateway is in LIVE' => [['live' => true, 'payment_method' => ['live' => false, 'merchant_token' => 'TOKEN']]];
        yield 'malformed block' => [['live' => false, 'payment_method' => ['merchant_token' => 42]]];
    }
}
