<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

/**
 * The front URLs a payment request carries in its payload, already checked against the allowlist
 * of the order's channel.
 */
final class FrontReturnUrls
{
    public const RETURN_URL = 'return_url';

    public const CANCEL_URL = 'cancel_url';

    public function __construct(
        public readonly ?string $returnUrl = null,
        public readonly ?string $cancelUrl = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return null === $this->returnUrl;
    }

    public function targetFor(string $status): ?string
    {
        if (FrontReturnStatus::CANCELED === $status) {
            return $this->cancelTargetFor($status);
        }

        return $this->withStatus($this->returnUrl, $status);
    }

    public function cancelTargetFor(string $status): ?string
    {
        return $this->withStatus($this->cancelUrl ?? $this->returnUrl, $status);
    }

    /** @return array<string, string> */
    public function toPayload(): array
    {
        return array_filter(
            [self::RETURN_URL => $this->returnUrl, self::CANCEL_URL => $this->cancelUrl],
            static fn (?string $url): bool => null !== $url,
        );
    }

    private function withStatus(?string $url, string $status): ?string
    {
        return null === $url ? null : UrlQuery::append($url, [FrontReturnStatus::QUERY_PARAMETER => $status]);
    }
}
