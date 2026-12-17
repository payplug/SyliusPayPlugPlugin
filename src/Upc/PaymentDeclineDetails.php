<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Upc;

/**
 * Decline details of a Unified API payment creation response, read from a whitelist of its keys:
 * the rest of the body carries customer data. The reason is only read for a card issuer refusal
 * (a 4xxx exec code); the message of any other failure (technical, functional or fraud check) is
 * not meant for the storefront and stays in the server logs.
 */
final class PaymentDeclineDetails
{
    private const ISSUER_REFUSAL_EXEC_CODE_PATTERN = '/\A4[0-9]{3}\z/';

    private const REASON_KEY = 'message';

    private const ADVICE_KEY = 'advice';

    private const ADVICE_ACTION_KEY = 'action';

    private function __construct(
        private ?string $reason,
        private ?string $retryAdvice,
    ) {
    }

    /**
     * @param array<mixed> $response the decoded payment creation response body
     */
    public static function fromResponse(string $execCode, array $response): self
    {
        $advice = $response[self::ADVICE_KEY] ?? null;

        return new self(
            self::isIssuerRefusal($execCode) ? self::stringOrNull($response[self::REASON_KEY] ?? null) : null,
            self::stringOrNull(\is_array($advice) ? ($advice[self::ADVICE_ACTION_KEY] ?? null) : null),
        );
    }

    public static function isIssuerRefusal(string $execCode): bool
    {
        return 1 === \preg_match(self::ISSUER_REFUSAL_EXEC_CODE_PATTERN, $execCode);
    }

    /**
     * @return array{reason: ?string, retry_advice: ?string}
     */
    public function toArray(): array
    {
        return [
            'reason' => $this->reason,
            'retry_advice' => $this->retryAdvice,
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
