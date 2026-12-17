<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentRequest;

use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class CheckoutSessionReaderTest extends TestCase
{
    public function testGetReturnsDefaultWhenThereIsNoRequest(): void
    {
        $reader = new CheckoutSessionReader(new RequestStack());

        self::assertFalse($reader->isAvailable());
        self::assertSame('fallback', $reader->get('oney_payment_method', 'fallback'));
    }

    public function testGetReturnsDefaultWhenTheRequestHasNoSession(): void
    {
        $reader = new CheckoutSessionReader($this->requestStack(new Request()));

        self::assertFalse($reader->isAvailable());
        self::assertNull($reader->get('oney_payment_method'));
    }

    public function testGetIgnoresTheSessionOfARequestDeclaredStateless(): void
    {
        $request = $this->requestWithSession(['oney_payment_method' => 'oney_x4_with_fees']);
        $request->attributes->set('_stateless', true);

        $reader = new CheckoutSessionReader($this->requestStack($request));

        self::assertFalse($reader->isAvailable());
        self::assertNull($reader->get('oney_payment_method'));
        self::assertFalse($request->getSession()->isStarted());
    }

    public function testGetIgnoresTheSessionOnAStatelessFirewall(): void
    {
        $request = $this->requestWithSession(['oney_payment_method' => 'oney_x4_with_fees']);
        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->with($request)->willReturn(new FirewallConfig('api_shop', 'user_checker', stateless: true));

        $reader = new CheckoutSessionReader($this->requestStack($request), $security);

        self::assertFalse($reader->isAvailable());
        self::assertNull($reader->session());
        self::assertNull($reader->get('oney_payment_method'));
        self::assertFalse($request->getSession()->isStarted());
    }

    public function testGetReadsTheSessionOnAStatefulFirewall(): void
    {
        $request = $this->requestWithSession(['oney_payment_method' => 'oney_x4_with_fees']);
        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('shop', 'user_checker'));

        $reader = new CheckoutSessionReader($this->requestStack($request), $security);

        self::assertTrue($reader->isAvailable());
        self::assertSame($request->getSession(), $reader->session());
        self::assertSame('oney_x4_with_fees', $reader->get('oney_payment_method'));
    }

    public function testGetReadsTheSessionOutsideAnyFirewall(): void
    {
        $request = $this->requestWithSession(['payplug_payment_method' => '12']);
        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->willReturn(null);

        $reader = new CheckoutSessionReader($this->requestStack($request), $security);

        self::assertTrue($reader->isAvailable());
        self::assertSame('12', $reader->get('payplug_payment_method'));
    }

    public function testGetReturnsDefaultForAMissingKeyOfAnAvailableSession(): void
    {
        $reader = new CheckoutSessionReader($this->requestStack($this->requestWithSession([])));

        self::assertTrue($reader->isAvailable());
        self::assertSame('oney_x3_with_fees', $reader->get('oney_payment_method', 'oney_x3_with_fees'));
    }

    private function requestStack(Request $request): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return $requestStack;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function requestWithSession(array $values): Request
    {
        $storage = new MockArraySessionStorage();
        $storage->setSessionData(['_sf2_attributes' => $values]);

        $request = new Request();
        $request->setSession(new Session($storage));

        return $request;
    }
}
