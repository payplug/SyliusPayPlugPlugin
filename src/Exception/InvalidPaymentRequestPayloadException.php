<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Exception;

/**
 * The payment request payload breaks its contract. The codes are stable: an API client reads them
 * from the 422 violations or from the response data of the failed payment request.
 */
final class InvalidPaymentRequestPayloadException extends \InvalidArgumentException
{
    public const INVALID_TYPE = 'payload.invalid_type';

    public const UNKNOWN_KEY = 'payload.unknown_key';

    public const INVALID_VALUE = 'payload.invalid_value';

    public const TOO_LONG = 'payload.too_long';

    public const ONEY_CHOICE_REQUIRED = 'payload.oney_choice_required';

    public const CARD_NOT_AVAILABLE = 'payload.card_not_available';

    public const CARD_REQUIRES_CUSTOMER = 'payload.card_requires_customer';

    public const CODES = [
        self::INVALID_TYPE,
        self::UNKNOWN_KEY,
        self::INVALID_VALUE,
        self::TOO_LONG,
        self::ONEY_CHOICE_REQUIRED,
        self::CARD_NOT_AVAILABLE,
        self::CARD_REQUIRES_CUSTOMER,
    ];

    private const TRANSLATION_PREFIX = 'payplug_sylius_payplug_plugin.';

    /**
     * @param non-empty-list<array{code: string, path: string}> $violations
     */
    private function __construct(private array $violations)
    {
        $codes = array_unique(array_column($violations, 'code'));

        parent::__construct(sprintf('Invalid payment request payload: %s.', implode(', ', $codes)));
    }

    public static function single(string $code, string $path): self
    {
        return new self([['code' => $code, 'path' => $path]]);
    }

    /**
     * @param non-empty-list<array{code: string, path: string}> $violations
     */
    public static function fromViolations(array $violations): self
    {
        return new self($violations);
    }

    public static function translationKey(string $code): string
    {
        return self::TRANSLATION_PREFIX . $code;
    }

    /**
     * @return non-empty-list<array{code: string, path: string}>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }

    public function getViolationCode(): string
    {
        return $this->violations[0]['code'];
    }

    /**
     * @return array{error: string, violations: non-empty-list<array{code: string, path: string}>}
     */
    public function toResponseData(): array
    {
        return [
            'error' => $this->getViolationCode(),
            'violations' => $this->violations,
        ];
    }
}
