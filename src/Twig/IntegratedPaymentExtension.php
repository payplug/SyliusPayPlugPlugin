<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Twig;

use PayPlug\SyliusPayPlugPlugin\Controller\IntegratedPaymentController;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class IntegratedPaymentExtension extends AbstractExtension
{
    public function __construct(
        private ?CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('payplug_integrated_payment_csrf_token', $this->csrfToken(...)),
        ];
    }

    /**
     * Null when CSRF protection is disabled in the application. Plays the part of
     * sylius_csrf_protection_enabled(), which only exists from Sylius 2.2.6.
     */
    public function csrfToken(OrderInterface $order): ?string
    {
        return $this->csrfTokenManager?->getToken(IntegratedPaymentController::csrfTokenId($order))->getValue();
    }
}
