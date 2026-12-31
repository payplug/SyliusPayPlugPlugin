<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Url\ApplePayReturnUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Symfony\Component\HttpFoundation\Request;

final class ApplePayReturnUrlResolverTest extends TestCase
{
    private const RETURN_URL = 'https://front.test/apple-pay/return';

    private const CANCEL_URL = 'https://front.test/apple-pay/cancel';

    private ApplePayReturnUrlResolver $resolver;

    private Order $order;

    protected function setUp(): void
    {
        $this->resolver = new ApplePayReturnUrlResolver(new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['https://front.test/']])));
        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $this->order = new Order();
        $this->order->setChannel($channel);
    }

    public function testNothingSentMeansNoFrontUrl(): void
    {
        self::assertTrue($this->resolver->resolve(new Request(), $this->order)->isEmpty());
    }

    public function testTheUrlsAreReadFromAJsonBody(): void
    {
        $request = new Request(content: (string) json_encode([
            'token' => ['paymentData' => []],
            'return_url' => self::RETURN_URL,
            'cancel_url' => self::CANCEL_URL,
        ]));

        $urls = $this->resolver->resolve($request, $this->order);

        self::assertSame(self::RETURN_URL, $urls->returnUrl);
        self::assertSame(self::CANCEL_URL, $urls->cancelUrl);
    }

    public function testTheUrlsAreReadFromAForm(): void
    {
        $urls = $this->resolver->resolve(new Request(request: ['return_url' => self::RETURN_URL]), $this->order);

        self::assertSame(self::RETURN_URL, $urls->returnUrl);
    }

    public function testTheUrlsAreReadFromTheQuery(): void
    {
        $urls = $this->resolver->resolve(new Request(query: ['return_url' => self::RETURN_URL]), $this->order);

        self::assertSame(self::RETURN_URL, $urls->returnUrl);
    }

    public function testTheBodyWinsOverTheQuery(): void
    {
        $request = new Request(query: ['return_url' => 'https://example.org/'], content: (string) json_encode(['return_url' => self::RETURN_URL]));

        self::assertSame(self::RETURN_URL, $this->resolver->resolve($request, $this->order)->returnUrl);
    }

    public function testANonJsonBodyIsIgnored(): void
    {
        self::assertTrue($this->resolver->resolve(new Request(content: 'not json'), $this->order)->isEmpty());
    }

    /**
     * @dataProvider rejectedUrls
     */
    public function testAnOffAllowlistUrlIsRejected(string $url): void
    {
        $this->expectException(InvalidFrontUrlException::class);

        $this->resolver->resolve(new Request(content: (string) json_encode(['return_url' => $url])), $this->order);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function rejectedUrls(): iterable
    {
        yield 'other host' => ['https://example.org/'];
        yield 'near subdomain' => ['https://front.test.evil.com/'];
        yield 'javascript scheme' => ['javascript:alert(1)'];
        yield 'relative URL' => ['/retour.html'];
    }
}
