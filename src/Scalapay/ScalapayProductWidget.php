<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Scalapay;

/**
 * The widget of a product page and what the browser needs to show it for the quantity picked: the
 * unit price of the variant and the amount range, in EUR cents. A null side of the range is not
 * compared.
 */
final class ScalapayProductWidget
{
    public function __construct(
        public readonly ScalapayWidget $widget,
        public readonly int $unitAmount,
        public readonly ?int $minAmount,
        public readonly ?int $maxAmount,
    ) {
    }
}
