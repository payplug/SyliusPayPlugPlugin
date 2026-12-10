<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentReference;

final class PaymentReferenceSyncResult
{
    /**
     * @param int $skipped the references not recorded because another payment already owns them
     */
    public function __construct(
        public readonly int $inserted,
        public readonly int $skipped,
    ) {
    }
}
