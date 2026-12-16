<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Upc;

use PayPlug\SyliusPayPlugPlugin\Upc\LogRedactor;
use PHPUnit\Framework\TestCase;

final class LogRedactorTest extends TestCase
{
    public function testRedactsKnownSecretKeysAtAnyDepthCaseInsensitively(): void
    {
        self::assertSame(
            [
                'headers' => ['Authorization' => '[REDACTED]', 'Accept' => 'application/json'],
                'json' => [
                    'hfToken' => '[REDACTED]',
                    'amount' => 1000,
                    'paymentMethod' => ['HFTOKEN' => '[REDACTED]', 'details' => ['fullName' => 'A B']],
                ],
            ],
            LogRedactor::redact([
                'headers' => ['Authorization' => 'Bearer abc', 'Accept' => 'application/json'],
                'json' => [
                    'hfToken' => 'hf_1',
                    'amount' => 1000,
                    'paymentMethod' => ['HFTOKEN' => 'hf_1', 'details' => ['fullName' => 'A B']],
                ],
            ]),
        );
    }

    /** @dataProvider provideSecretKeys */
    public function testRedactsEverySecretKey(string $key): void
    {
        self::assertSame([$key => '[REDACTED]'], LogRedactor::redact([$key => 'value']));
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideSecretKeys(): iterable
    {
        foreach (['hfToken', 'authorization', 'access_token', 'refresh_token', 'client_secret', 'secret_key', 'password'] as $key) {
            yield $key => [$key];
        }
    }

    public function testLeavesScalarsAndListsUntouched(): void
    {
        $context = ['status' => 200, 'live' => false, 'none' => null, 'ids' => ['op_1', 'op_2']];

        self::assertSame($context, LogRedactor::redact($context));
    }

    public function testRedactsAKeyInsideAListOfObjectsAndAnArrayValue(): void
    {
        self::assertSame(
            ['items' => [['hfToken' => '[REDACTED]'], ['id' => 1]], 'password' => '[REDACTED]'],
            LogRedactor::redact(['items' => [['hfToken' => 'hf_1'], ['id' => 1]], 'password' => ['nested' => 'x']]),
        );
    }

    public function testMasksTheSecretValuesOfARequestInAText(): void
    {
        $request = ['headers' => ['Authorization' => 'Bearer jwt/secret'], 'json' => ['paymentMethod' => ['hfToken' => 'hf/secret']]];

        self::assertSame(
            '{"message":"[REDACTED] not found","echo":"[REDACTED]","auth":"Bearer [REDACTED]","id":"pay_1"}',
            LogRedactor::maskValuesOf($request, '{"message":"hf/secret not found","echo":"hf\/secret","auth":"Bearer jwt/secret","id":"pay_1"}'),
        );
    }

    public function testMaskingIgnoresEmptySecrets(): void
    {
        self::assertSame('body', LogRedactor::maskValuesOf(['json' => ['hfToken' => '']], 'body'));
    }
}
