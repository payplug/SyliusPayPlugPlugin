<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PHPUnit\Framework\TestCase;

final class FrontUrlValidatorTest extends TestCase
{
    private FrontUrlValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new FrontUrlValidator([
            'WEB_FR' => ['https://shop.example.fr/checkout/return', 'https://front.example.com/'],
            'WEB-US' => ['https://shop.example.com:8443/pay'],
            'LOCAL' => ['http://localhost:3010/'],
            'BROKEN' => ['http://shop.example.org/', 'not a url', 'https://shop.example.net/?x=1'],
            'EMPTY' => [],
            'IDN' => ['https://xn--shp-tna.example.fr/'],
        ]);
    }

    /**
     * @dataProvider allowedUrls
     */
    public function testAllowedUrlIsReturnedUnchanged(string $channelCode, string $url): void
    {
        self::assertSame($url, $this->validator->assertAllowed($url, $channelCode, 'return_url'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function allowedUrls(): iterable
    {
        yield 'exact base' => ['WEB_FR', 'https://shop.example.fr/checkout/return'];
        yield 'base with a trailing slash' => ['WEB_FR', 'https://shop.example.fr/checkout/return/'];
        yield 'sub-path of the base' => ['WEB_FR', 'https://shop.example.fr/checkout/return/done'];
        yield 'query and fragment of the front' => ['WEB_FR', 'https://shop.example.fr/checkout/return?order=42#top'];
        yield 'uppercase host' => ['WEB_FR', 'https://SHOP.Example.FR/checkout/return'];
        yield 'uppercase scheme' => ['WEB_FR', 'HTTPS://shop.example.fr/checkout/return'];
        yield 'second base of the channel' => ['WEB_FR', 'https://front.example.com/anything'];
        yield 'origin-only base and no path' => ['WEB_FR', 'https://front.example.com'];
        yield 'explicit default port' => ['WEB_FR', 'https://front.example.com:443/x'];
        yield 'explicit port of the base' => ['WEB-US', 'https://shop.example.com:8443/pay/ok'];
        yield 'channel code with a dash' => ['WEB-US', 'https://shop.example.com:8443/pay'];
        yield 'http on localhost when the base is http' => ['LOCAL', 'http://localhost:3010/retour.html?result=return'];
        yield 'unicode host matching its punycode base' => ['IDN', 'https://shöp.example.fr/retour'];
    }

    /**
     * @dataProvider rejectedUrls
     */
    public function testRejectedUrlThrows(string $channelCode, mixed $url, string $reason): void
    {
        try {
            $this->validator->assertAllowed($url, $channelCode, 'return_url');
            self::fail('The URL should have been rejected.');
        } catch (InvalidFrontUrlException $exception) {
            self::assertSame('return_url', $exception->getField());
            self::assertSame($reason, $exception->getReason());
            self::assertSame('payplug_sylius_payplug_plugin.error.invalid_return_url', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function rejectedUrls(): iterable
    {
        yield 'off-allowlist host' => ['WEB_FR', 'https://example.org/', 'not_allowed'];
        yield 'near subdomain suffix' => ['WEB_FR', 'https://shop.example.fr.evil.com/checkout/return', 'not_allowed'];
        yield 'near subdomain prefix' => ['WEB_FR', 'https://evilshop.example.fr/checkout/return', 'not_allowed'];
        yield 'sub-subdomain' => ['WEB_FR', 'https://a.shop.example.fr/checkout/return', 'not_allowed'];
        yield 'host with extra characters' => ['WEB_FR', 'https://shop.example.frx/checkout/return', 'not_allowed'];
        yield 'host with a trailing dot' => ['WEB_FR', 'https://shop.example.fr./checkout/return', 'not_allowed'];
        yield 'path sharing a prefix but not a segment' => ['WEB_FR', 'https://shop.example.fr/checkout/return-evil', 'not_allowed'];
        yield 'path outside the base' => ['WEB_FR', 'https://shop.example.fr/account', 'not_allowed'];
        yield 'http downgrade' => ['WEB_FR', 'http://shop.example.fr/checkout/return', 'not_allowed'];
        yield 'wrong port' => ['WEB_FR', 'https://shop.example.fr:8443/checkout/return', 'not_allowed'];
        yield 'missing port of the base' => ['WEB-US', 'https://shop.example.com/pay', 'not_allowed'];
        yield 'https on an http base' => ['LOCAL', 'https://localhost:3010/', 'not_allowed'];
        yield 'javascript scheme' => ['WEB_FR', 'javascript:alert(1)', 'invalid_url'];
        yield 'data scheme' => ['WEB_FR', 'data:text/html,<script>alert(1)</script>', 'invalid_url'];
        yield 'relative path' => ['WEB_FR', '/retour.html', 'invalid_url'];
        yield 'protocol-relative URL' => ['WEB_FR', '//shop.example.fr/checkout/return', 'invalid_url'];
        yield 'scheme without slashes' => ['WEB_FR', 'https:shop.example.fr/checkout/return', 'invalid_url'];
        yield 'userinfo' => ['WEB_FR', 'https://shop.example.fr@evil.com/checkout/return', 'invalid_url'];
        yield 'userinfo before the allowed host' => ['WEB_FR', 'https://evil.com@shop.example.fr/checkout/return', 'invalid_url'];
        yield 'backslash' => ['WEB_FR', 'https://shop.example.fr\\@evil.com/checkout/return', 'invalid_url'];
        yield 'backslash in the path' => ['WEB_FR', 'https://shop.example.fr/checkout/return/..\\..\\x', 'invalid_url'];
        yield 'whitespace' => ['WEB_FR', 'https://shop.example.fr/checkout/return x', 'invalid_url'];
        yield 'leading whitespace' => ['WEB_FR', ' https://shop.example.fr/checkout/return', 'invalid_url'];
        yield 'control character' => ['WEB_FR', "https://shop.example.fr/checkout/return\n", 'invalid_url'];
        yield 'dot-dot segment' => ['WEB_FR', 'https://shop.example.fr/checkout/return/../../account', 'invalid_url'];
        yield 'encoded dot-dot segment' => ['WEB_FR', 'https://shop.example.fr/checkout/return/%2e%2e/%2E%2E/account', 'invalid_url'];
        yield 'encoded slash' => ['WEB_FR', 'https://shop.example.fr/checkout/return%2F..%2Faccount', 'invalid_url'];
        yield 'empty string' => ['WEB_FR', '', 'invalid_url'];
        yield 'too long' => ['WEB_FR', 'https://shop.example.fr/checkout/return/' . str_repeat('a', 2048), 'invalid_url'];
        yield 'not a string' => ['WEB_FR', ['https://shop.example.fr/checkout/return'], 'not_a_string'];
        yield 'null' => ['WEB_FR', null, 'not_a_string'];
        yield 'unknown channel' => ['OTHER', 'https://shop.example.fr/checkout/return', 'no_allowlist'];
        yield 'channel with an empty allowlist' => ['EMPTY', 'https://shop.example.fr/checkout/return', 'no_allowlist'];
        yield 'http base on a public host is ignored' => ['BROKEN', 'http://shop.example.org/', 'not_allowed'];
        yield 'punycode lookalike of another host' => ['IDN', 'https://shop.example.fr/retour', 'not_allowed'];
        yield 'base carrying a query is ignored' => ['BROKEN', 'https://shop.example.net/', 'not_allowed'];
    }

    public function testNoChannelMeansNoAllowlist(): void
    {
        $this->expectException(InvalidFrontUrlException::class);

        $this->validator->assertAllowed('https://shop.example.fr/checkout/return', null, 'cancel_url');
    }

    public function testTheRejectedFieldIsReported(): void
    {
        try {
            $this->validator->assertAllowed('https://example.org/', 'WEB_FR', 'cancel_url');
            self::fail('The URL should have been rejected.');
        } catch (InvalidFrontUrlException $exception) {
            self::assertSame('cancel_url', $exception->getField());
            self::assertSame(
                ['error' => 'payplug_sylius_payplug_plugin.error.invalid_return_url', 'field' => 'cancel_url'],
                $exception->toResponseData(),
            );
        }
    }
}
