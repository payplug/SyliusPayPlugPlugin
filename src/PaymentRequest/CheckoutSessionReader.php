<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentRequest;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Reads the shopper's choices that the Twig checkout keeps in the session. There is no session to
 * read in a messenger worker, on the CLI or on a stateless firewall such as the Shop API: the
 * default is returned there instead of throwing or opening a session.
 */
final class CheckoutSessionReader
{
    public function __construct(
        private RequestStack $requestStack,
        private ?Security $security = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return null !== $this->sessionRequest();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->session()?->get($key, $default) ?? $default;
    }

    public function session(): ?SessionInterface
    {
        return $this->sessionRequest()?->getSession();
    }

    private function sessionRequest(): ?Request
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->hasSession() || true === $request->attributes->get('_stateless')) {
            return null;
        }

        if (true === $this->security?->getFirewallConfig($request)?->isStateless()) {
            return null;
        }

        return $request;
    }
}
