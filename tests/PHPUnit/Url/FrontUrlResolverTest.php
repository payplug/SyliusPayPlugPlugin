<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;

final class FrontUrlResolverTest extends TestCase
{
    private const RETURN_URL = 'http://localhost:3010/retour.html?result=return';

    private const CANCEL_URL = 'http://localhost:3010/retour.html?result=cancel';

    private FrontUrlResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new FrontUrlResolver(new FrontUrlValidator([
            'WEB_FR' => ['http://localhost:3010/'],
        ]));
    }

    public function testNoPayloadMeansNoFrontUrl(): void
    {
        self::assertTrue($this->resolver->resolve($this->paymentRequest(null))->isEmpty());
    }

    public function testAPayloadWithoutTheKeysMeansNoFrontUrl(): void
    {
        $urls = $this->resolver->resolve($this->paymentRequest(['something' => 'else']));

        self::assertTrue($urls->isEmpty());
        self::assertSame([], $urls->toPayload());
    }

    public function testANonArrayPayloadMeansNoFrontUrl(): void
    {
        self::assertTrue($this->resolver->resolve($this->paymentRequest('return_url'))->isEmpty());
    }

    public function testBothUrlsAreRead(): void
    {
        $urls = $this->resolver->resolve($this->paymentRequest([
            'return_url' => self::RETURN_URL,
            'cancel_url' => self::CANCEL_URL,
        ]));

        self::assertSame(self::RETURN_URL, $urls->returnUrl);
        self::assertSame(self::CANCEL_URL, $urls->cancelUrl);
        self::assertSame(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL], $urls->toPayload());
    }

    public function testTheCancelUrlIsOptional(): void
    {
        $urls = $this->resolver->resolve($this->paymentRequest(['return_url' => self::RETURN_URL]));

        self::assertSame(self::RETURN_URL, $urls->returnUrl);
        self::assertNull($urls->cancelUrl);
        self::assertSame(['return_url' => self::RETURN_URL], $urls->toPayload());
    }

    /**
     * @dataProvider payloadsWithNullUrls
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $expectedPayload
     */
    public function testANullUrlIsTreatedAsAbsent(array $payload, array $expectedPayload): void
    {
        $urls = $this->resolver->resolve($this->paymentRequest($payload, 'WEB_US'));

        self::assertSame($expectedPayload, $urls->toPayload());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, string>}>
     */
    public static function payloadsWithNullUrls(): iterable
    {
        yield 'null return URL' => [['return_url' => null], []];
        yield 'null cancel URL' => [['cancel_url' => null], []];
        yield 'both null' => [['return_url' => null, 'cancel_url' => null], []];
    }

    public function testANullCancelUrlKeepsTheReturnUrl(): void
    {
        $urls = $this->resolver->resolve($this->paymentRequest(['return_url' => self::RETURN_URL, 'cancel_url' => null]));

        self::assertSame(['return_url' => self::RETURN_URL], $urls->toPayload());
    }

    public function testACancelUrlWithoutAReturnUrlIsRejected(): void
    {
        $this->expectExceptionObject(new InvalidFrontUrlException('return_url', InvalidFrontUrlException::REASON_MISSING));

        $this->resolver->resolve($this->paymentRequest(['cancel_url' => self::CANCEL_URL]));
    }

    /**
     * @dataProvider invalidPayloads
     *
     * @param array<string, mixed> $payload
     */
    public function testAnInvalidValueIsRejectedWithItsField(array $payload, string $field, string $reason): void
    {
        try {
            $this->resolver->resolve($this->paymentRequest($payload));
            self::fail('The payload should have been rejected.');
        } catch (InvalidFrontUrlException $exception) {
            self::assertSame($field, $exception->getField());
            self::assertSame($reason, $exception->getReason());
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidPayloads(): iterable
    {
        yield 'empty return URL' => [['return_url' => ''], 'return_url', 'invalid_url'];
        yield 'null return URL with a cancel URL' => [['return_url' => null, 'cancel_url' => self::CANCEL_URL], 'return_url', 'missing'];
        yield 'numeric return URL' => [['return_url' => 42], 'return_url', 'not_a_string'];
        yield 'off-allowlist return URL' => [['return_url' => 'https://example.org/'], 'return_url', 'not_allowed'];
        yield 'off-allowlist cancel URL' => [['return_url' => self::RETURN_URL, 'cancel_url' => 'https://example.org/'], 'cancel_url', 'not_allowed'];
        yield 'relative cancel URL' => [['return_url' => self::RETURN_URL, 'cancel_url' => '/retour.html'], 'cancel_url', 'invalid_url'];
    }

    public function testAUrlIsRejectedWhenTheOrderChannelHasNoAllowlist(): void
    {
        $this->expectExceptionObject(new InvalidFrontUrlException('return_url', InvalidFrontUrlException::REASON_NO_ALLOWLIST));

        $this->resolver->resolve($this->paymentRequest(['return_url' => self::RETURN_URL], 'WEB_US'));
    }

    public function testValuesAreResolvedForAChannelCode(): void
    {
        $urls = $this->resolver->resolveValues(['return_url' => self::RETURN_URL, 'other' => 'x'], 'WEB_FR');

        self::assertSame(self::RETURN_URL, $urls->returnUrl);
    }

    private function paymentRequest(mixed $payload, string $channelCode = 'WEB_FR'): PaymentRequest
    {
        $channel = new Channel();
        $channel->setCode($channelCode);
        $order = new Order();
        $order->setChannel($channel);
        $payment = new Payment();
        $payment->setOrder($order);

        $paymentRequest = new PaymentRequest($payment, new PaymentMethod());
        $paymentRequest->setPayload($payload);

        return $paymentRequest;
    }
}
