<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use Sylius\Component\Core\Model\OrderInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads `return_url` and `cancel_url` from an Apple Pay request: JSON body, then form, then query.
 */
final class ApplePayReturnUrlResolver
{
    public function __construct(private FrontUrlResolver $frontUrlResolver)
    {
    }

    /**
     * @throws InvalidFrontUrlException
     */
    public function resolve(Request $request, OrderInterface $order): FrontReturnUrls
    {
        $values = [...$request->query->all(), ...$request->request->all(), ...$this->jsonBody($request)];

        return $this->frontUrlResolver->resolveValues($values, $order->getChannel()?->getCode());
    }

    /** @return array<mixed> */
    private function jsonBody(Request $request): array
    {
        $content = $request->getContent();
        if ('' === $content) {
            return [];
        }

        $decoded = json_decode($content, true);

        return \is_array($decoded) ? $decoded : [];
    }
}
