<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Url;

use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnStatus;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnUrls;
use PayPlug\SyliusPayPlugPlugin\Url\UrlQuery;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Payment\Model\PaymentInterface;

final class FrontReturnUrlsTest extends TestCase
{
    public function testNoTargetWithoutAReturnUrl(): void
    {
        self::assertNull((new FrontReturnUrls())->targetFor(FrontReturnStatus::COMPLETED));
    }

    public function testTheReturnUrlCarriesTheStatusHint(): void
    {
        $urls = new FrontReturnUrls('https://front.test/return', 'https://front.test/cancel');

        self::assertSame('https://front.test/return?payplug_status=completed', $urls->targetFor(FrontReturnStatus::COMPLETED));
        self::assertSame('https://front.test/return?payplug_status=failed', $urls->targetFor(FrontReturnStatus::FAILED));
        self::assertSame('https://front.test/return?payplug_status=pending', $urls->targetFor(FrontReturnStatus::PENDING));
    }

    public function testACanceledPaymentGoesToTheCancelUrl(): void
    {
        $urls = new FrontReturnUrls('https://front.test/return', 'https://front.test/cancel');

        self::assertSame('https://front.test/cancel?payplug_status=canceled', $urls->targetFor(FrontReturnStatus::CANCELED));
    }

    public function testACanceledPaymentGoesToTheReturnUrlWithoutACancelUrl(): void
    {
        $urls = new FrontReturnUrls('https://front.test/return');

        self::assertSame('https://front.test/return?payplug_status=canceled', $urls->targetFor(FrontReturnStatus::CANCELED));
    }

    public function testTheCancelTargetPrefersTheCancelUrl(): void
    {
        $urls = new FrontReturnUrls('https://front.test/return', 'https://front.test/cancel');

        self::assertSame('https://front.test/cancel?payplug_status=failed', $urls->cancelTargetFor(FrontReturnStatus::FAILED));
        self::assertNull((new FrontReturnUrls())->cancelTargetFor(FrontReturnStatus::FAILED));
        self::assertSame(
            'https://front.test/return?payplug_status=failed',
            (new FrontReturnUrls('https://front.test/return'))->cancelTargetFor(FrontReturnStatus::FAILED),
        );
    }

    /**
     * @dataProvider urlsToExtend
     *
     * @param array<string, string> $parameters
     */
    public function testQueryParametersAreAppended(string $url, array $parameters, string $expected): void
    {
        self::assertSame($expected, UrlQuery::append($url, $parameters));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: string}>
     */
    public static function urlsToExtend(): iterable
    {
        yield 'no query' => ['https://a.test/x', ['status' => 'canceled'], 'https://a.test/x?status=canceled'];
        yield 'existing query' => ['https://a.test/x?result=cancel', ['status' => 'canceled'], 'https://a.test/x?result=cancel&status=canceled'];
        yield 'trailing question mark' => ['https://a.test/x?', ['status' => 'canceled'], 'https://a.test/x?status=canceled'];
        yield 'fragment kept last' => ['https://a.test/x?a=1#/done', ['payplug_status' => 'completed'], 'https://a.test/x?a=1&payplug_status=completed#/done'];
        yield 'value encoded' => ['https://a.test/x', ['k' => 'a b&c'], 'https://a.test/x?k=a+b%26c'];
    }

    /**
     * @dataProvider paymentStates
     */
    public function testTheHintFollowsThePaymentState(string $state, string $expected): void
    {
        self::assertSame($expected, FrontReturnStatus::fromPaymentState($state));
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function paymentStates(): iterable
    {
        yield 'completed' => [PaymentInterface::STATE_COMPLETED, FrontReturnStatus::COMPLETED];
        yield 'authorized (deferred capture)' => [PaymentInterface::STATE_AUTHORIZED, FrontReturnStatus::COMPLETED];
        yield 'failed' => [PaymentInterface::STATE_FAILED, FrontReturnStatus::FAILED];
        yield 'cancelled' => [PaymentInterface::STATE_CANCELLED, FrontReturnStatus::CANCELED];
        yield 'new (webhook not applied yet)' => [PaymentInterface::STATE_NEW, FrontReturnStatus::PENDING];
        yield 'processing' => [PaymentInterface::STATE_PROCESSING, FrontReturnStatus::PENDING];
        yield 'unknown state' => ['something_new', FrontReturnStatus::PENDING];
    }
}
