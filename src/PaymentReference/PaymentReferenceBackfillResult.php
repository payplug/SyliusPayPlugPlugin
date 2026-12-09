<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentReference;

final class PaymentReferenceBackfillResult
{
    /**
     * @param int $skippedPayments the payments whose details are not a JSON object, or with at least
     *                             one reference already recorded for another payment
     */
    public function __construct(
        public readonly int $insertedReferences,
        public readonly int $skippedPayments,
    ) {
    }
}
