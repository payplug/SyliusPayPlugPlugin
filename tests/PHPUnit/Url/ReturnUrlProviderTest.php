<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\FinalUrlProviderInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

final class ReturnUrlProviderTest extends TestCase
{
    private const AFTER_PAY_URL = 'https://shop.test/fr_FR/order/after-pay/0198c0de-0000-7000-8000-000000000001';

    private const PLUGIN_RETURN_URL = 'https://shop.test/payplug/payment-requests/0198c0de-0000-7000-8000-000000000001/return';

    private UrlGeneratorInterface&MockObject $urlGenerator;

    private UrlProviderInterface&MockObject $afterPayUrlProvider;

    private FinalUrlProviderInterface&MockObject $finalUrlProvider;

    private FrontUrlResolver $frontUrlResolver;

    protected function setUp(): void
    {
        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator->method('generate')->willReturn(self::PLUGIN_RETURN_URL);
        $this->afterPayUrlProvider = $this->createMock(UrlProviderInterface::class);
        $this->afterPayUrlProvider->method('getUrl')->willReturn(self::AFTER_PAY_URL);
        $this->finalUrlProvider = $this->createMock(FinalUrlProviderInterface::class);
        $this->frontUrlResolver = new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['https://front.test/']]));
    }

    /**
     * Same strings as the handlers built from the Shop after-pay URL before, except the cancel URL
     * of the redirect methods: `?status=canceled` instead of `?&status=canceled`, which PHP parses
     * the same way.
     */
    public function testWithoutAFrontUrlTheShopAfterPayUrlIsKept(): void
    {
        $paymentRequest = $this->paymentRequest(null);
        $this->afterPayUrlProvider->expects(self::atLeastOnce())->method('getUrl')->with($paymentRequest, UrlGeneratorInterface::ABSOLUTE_URL);
        $this->urlGenerator->expects(self::never())->method('generate');

        $provider = $this->provider();

        self::assertSame(self::AFTER_PAY_URL, $provider->getReturnUrl($paymentRequest));
        self::assertSame(self::AFTER_PAY_URL . '?status=canceled', $provider->getCancelUrl($paymentRequest));
    }

    public function testWithAFrontUrlPayplugReturnsToThePluginRoute(): void
    {
        $paymentRequest = $this->paymentRequest(['return_url' => 'https://front.test/return']);
        $this->urlGenerator->expects(self::atLeastOnce())->method('generate')->with(
            'payplug_payment_request_return',
            ['hash' => '0198c0de-0000-7000-8000-000000000001'],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
        $this->afterPayUrlProvider->expects(self::never())->method('getUrl');

        $provider = $this->provider();

        self::assertSame(self::PLUGIN_RETURN_URL, $provider->getReturnUrl($paymentRequest));
        self::assertSame(self::PLUGIN_RETURN_URL . '?status=canceled', $provider->getCancelUrl($paymentRequest));
    }

    public function testWithAFrontUrlAndNoShopBundleThePluginRouteIsUsed(): void
    {
        $provider = $this->provider(withShop: false);

        self::assertSame(self::PLUGIN_RETURN_URL, $provider->getReturnUrl($this->paymentRequest(['return_url' => 'https://front.test/return'])));
    }

    public function testAnOffAllowlistFrontUrlIsRejected(): void
    {
        $this->urlGenerator->expects(self::never())->method('generate');
        $this->afterPayUrlProvider->expects(self::never())->method('getUrl');

        $this->expectException(InvalidFrontUrlException::class);

        $this->provider()->getReturnUrl($this->paymentRequest(['return_url' => 'https://front.test.evil.com/return']));
    }

    public function testWithoutAFrontUrlAndNoShopBundleThereIsNoReturnUrl(): void
    {
        $this->expectExceptionObject(new InvalidFrontUrlException('return_url', InvalidFrontUrlException::REASON_MISSING));

        $this->provider(withShop: false)->getReturnUrl($this->paymentRequest(null));
    }

    public function testTheFinalUrlComesFromTheShop(): void
    {
        $payment = new Payment();
        $this->finalUrlProvider->expects(self::once())->method('getUrl')->with($payment, UrlGeneratorInterface::ABSOLUTE_URL)->willReturn('https://shop.test/order/token');

        self::assertSame('https://shop.test/order/token', $this->provider()->getFinalUrl($payment));
    }

    public function testThereIsNoFinalUrlWithoutTheShopBundle(): void
    {
        self::assertNull($this->provider(withShop: false)->getFinalUrl(new Payment()));
    }

    private function provider(bool $withShop = true): ReturnUrlProvider
    {
        return new ReturnUrlProvider(
            $this->frontUrlResolver,
            $this->urlGenerator,
            $withShop ? $this->afterPayUrlProvider : null,
            $withShop ? $this->finalUrlProvider : null,
        );
    }

    private function paymentRequest(mixed $payload): PaymentRequest
    {
        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $order = new Order();
        $order->setChannel($channel);
        $payment = new Payment();
        $payment->setOrder($order);

        $paymentRequest = new PaymentRequest($payment, new PaymentMethod());
        $paymentRequest->setPayload($payload);
        (new \ReflectionProperty(PaymentRequest::class, 'hash'))->setValue($paymentRequest, Uuid::fromString('0198c0de-0000-7000-8000-000000000001'));

        return $paymentRequest;
    }
}
