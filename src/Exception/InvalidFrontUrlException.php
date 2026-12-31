<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Exception;

final class InvalidFrontUrlException extends \RuntimeException
{
    public const MESSAGE = 'payplug_sylius_payplug_plugin.error.invalid_return_url';

    public const REASON_NOT_A_STRING = 'not_a_string';

    public const REASON_INVALID_URL = 'invalid_url';

    public const REASON_NO_ALLOWLIST = 'no_allowlist';

    public const REASON_NOT_ALLOWED = 'not_allowed';

    public const REASON_MISSING = 'missing';

    public function __construct(
        private string $field,
        private string $reason,
    ) {
        parent::__construct(self::MESSAGE);
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getReason(): string
    {
        return $this->reason;
    }

    /** @return array{field: string, reason: string} */
    public function toLogContext(): array
    {
        return ['field' => $this->field, 'reason' => $this->reason];
    }

    /** @return array{error: string, field: string} */
    public function toResponseData(): array
    {
        return ['error' => self::MESSAGE, 'field' => $this->field];
    }
}
