<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Upc;

/**
 * Decline details of a Unified API payment creation response, read from a whitelist of its keys:
 * the rest of the body carries customer data.
 */
final class PaymentDeclineDetails
{
    private const CODE_KEY = 'execCode';

    private const REASON_KEY = 'message';

    private const ADVICE_KEY = 'advice';

    private const ADVICE_ACTION_KEY = 'action';

    private function __construct(
        private ?string $code,
        private ?string $reason,
        private ?string $retryAdvice,
    ) {
    }

    public static function fromBody(string $body): self
    {
        $data = \json_decode($body, true);
        if (!\is_array($data)) {
            return new self(null, null, null);
        }

        $advice = $data[self::ADVICE_KEY] ?? null;

        return new self(
            self::stringOrNull($data[self::CODE_KEY] ?? null),
            self::stringOrNull($data[self::REASON_KEY] ?? null),
            self::stringOrNull(\is_array($advice) ? ($advice[self::ADVICE_ACTION_KEY] ?? null) : null),
        );
    }

    /**
     * @return array{code: ?string, reason: ?string, retry_advice: ?string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'reason' => $this->reason,
            'retry_advice' => $this->retryAdvice,
        ];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return \is_string($value) ? $value : null;
    }
}
