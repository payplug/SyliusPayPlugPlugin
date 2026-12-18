<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentProcessing;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidHostedFieldsSubmissionException;

/**
 * Reads the card fields a decoupled front sends in the payload of a Shop API payment request.
 */
final class HostedFieldsPayloadReader
{
    private const STRING_FIELDS = [
        HostedFieldsFormFields::TOKEN,
        HostedFieldsFormFields::SELECTED_BRAND,
        HostedFieldsFormFields::LAST4,
        HostedFieldsFormFields::COUNTRY,
        HostedFieldsFormFields::CARD_HOLDER_NAME,
    ];

    private const INTEGER_FIELDS = [
        HostedFieldsFormFields::EXP_MONTH,
        HostedFieldsFormFields::EXP_YEAR,
    ];

    public function __construct(private HostedFieldsCaptureDataFactory $captureDataFactory)
    {
    }

    /** @phpstan-assert-if-true array<array-key, mixed> $payload */
    public function hasCardFields(mixed $payload): bool
    {
        return \is_array($payload) && [] !== $this->cardFields($payload);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    public function withoutCardFields(array $payload): array
    {
        return \array_diff_key($payload, $this->cardFields($payload));
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @throws InvalidHostedFieldsSubmissionException
     */
    public function read(#[\SensitiveParameter] array $payload): HostedFieldsCaptureData
    {
        $fields = [];
        foreach ($this->cardFields($payload) as $field => $value) {
            $fields[$field] = $this->toFormValue($field, $value)
                ?? throw new InvalidHostedFieldsSubmissionException('Hosted Fields payload field is unknown or has an invalid type.', $field);
        }

        return $this->captureDataFactory->fromFields($fields, true);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function cardFields(array $payload): array
    {
        $cardFields = [];
        foreach ($payload as $key => $value) {
            if (\is_string($key) && \str_starts_with($key, HostedFieldsFormFields::PREFIX)) {
                $cardFields[$key] = $value;
            }
        }

        return $cardFields;
    }

    private function toFormValue(string $field, mixed $value): ?string
    {
        return match (true) {
            HostedFieldsFormFields::TOKEN === $field && \is_string($value) && '' === \trim($value) => null,
            \in_array($field, self::STRING_FIELDS, true) => \is_string($value) ? $value : null,
            \in_array($field, self::INTEGER_FIELDS, true) => $this->digits($value),
            HostedFieldsFormFields::SAVE_CARD === $field => $this->boolean($value),
            default => null,
        };
    }

    private function digits(mixed $value): ?string
    {
        $digits = \is_int($value) || \is_string($value) ? (string) $value : null;

        return null !== $digits && 1 === \preg_match('/^\d{0,4}$/D', $digits) ? $digits : null;
    }

    private function boolean(mixed $value): ?string
    {
        return match ($value) {
            true, 'true' => 'true',
            false, 'false' => 'false',
            default => null,
        };
    }
}
