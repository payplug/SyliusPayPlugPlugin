<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentProcessing;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidHostedFieldsSubmissionException;

/**
 * Reads and validates the card fields of a Hosted Fields submission, whether it comes from the
 * checkout form or from the Shop API.
 */
final class HostedFieldsCaptureDataFactory
{
    /**
     * @param array<string, string> $fields indexed by the HostedFieldsFormFields names
     *
     * @throws InvalidHostedFieldsSubmissionException
     */
    public function fromFields(array $fields, bool $unknownBrandAllowed = false): HostedFieldsCaptureData
    {
        $token = $fields[HostedFieldsFormFields::TOKEN] ?? '';
        if ('' === $token) {
            throw new InvalidHostedFieldsSubmissionException('Hosted Fields token is missing.', HostedFieldsFormFields::TOKEN);
        }

        return new HostedFieldsCaptureData(
            $token,
            $fields[HostedFieldsFormFields::SELECTED_BRAND] ?? '',
            'true' === ($fields[HostedFieldsFormFields::SAVE_CARD] ?? 'false'),
            new HostedFieldsCardDetails(
                $fields[HostedFieldsFormFields::LAST4] ?? '',
                $this->optionalInt($fields[HostedFieldsFormFields::EXP_MONTH] ?? ''),
                $this->optionalInt($fields[HostedFieldsFormFields::EXP_YEAR] ?? ''),
                $fields[HostedFieldsFormFields::COUNTRY] ?? '',
            ),
            $fields[HostedFieldsFormFields::CARD_HOLDER_NAME] ?? '',
            $unknownBrandAllowed,
        );
    }

    /**
     * Distinguishes a genuinely absent field from a legitimately-fetched 0, unlike a plain
     * (int) cast on the empty-string default, which would collapse both to the same value.
     */
    private function optionalInt(string $value): ?int
    {
        return '' === $value ? null : (int) $value;
    }
}
