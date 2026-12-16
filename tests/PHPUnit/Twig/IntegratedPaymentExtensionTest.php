<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Twig;

use PayPlug\SyliusPayPlugPlugin\Controller\IntegratedPaymentController;
use PayPlug\SyliusPayPlugPlugin\Twig\IntegratedPaymentExtension;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class IntegratedPaymentExtensionTest extends TestCase
{
    public function testTheTokenIsIssuedForTheOrderAloneEvenWithoutAnOrderTokenValue(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(3);
        $order->method('getTokenValue')->willReturn(null);

        $tokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $tokenManager->expects(self::once())->method('getToken')->with('payplug_integrated_payment_3')
            ->willReturn(new CsrfToken('payplug_integrated_payment_3', 'issued'));

        self::assertSame('payplug_integrated_payment_3', IntegratedPaymentController::csrfTokenId($order));
        self::assertSame('issued', (new IntegratedPaymentExtension($tokenManager))->csrfToken($order));
    }

    public function testNoTokenIsIssuedWhenTheApplicationHasNoTokenManager(): void
    {
        self::assertNull((new IntegratedPaymentExtension(null))->csrfToken($this->createMock(OrderInterface::class)));
    }
}
