<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;

/**
 * The PayPlug ids recorded in a payment's details that a notification may carry to identify it:
 * the payment id, the Unified API creation operation id, and the id of every refund, capture and
 * cancellation operation triggered on it.
 */
final class PaymentReferencesResolver
{
    private const ID_KEYS = ['payment_id', 'hosted_fields_payment_id', 'hosted_fields_operation_id'];

    private const OPERATION_LIST_KEYS = ['refunds', AuthorizationDetails::CAPTURES, AuthorizationDetails::CANCELLATIONS];

    /**
     * @param array<array-key, mixed> $details
     *
     * @return list<string>
     */
    public function fromDetails(array $details): array
    {
        $candidates = [];
        foreach (self::ID_KEYS as $key) {
            $candidates[] = $details[$key] ?? null;
        }

        foreach (self::OPERATION_LIST_KEYS as $key) {
            $operations = $details[$key] ?? null;
            if (!\is_array($operations)) {
                continue;
            }

            foreach ($operations as $operation) {
                $candidates[] = \is_array($operation) ? ($operation['id'] ?? null) : null;
            }
        }

        $references = \array_filter(
            $candidates,
            static fn (mixed $candidate): bool => \is_string($candidate) && '' !== $candidate,
        );

        return \array_values(\array_unique($references));
    }
}
