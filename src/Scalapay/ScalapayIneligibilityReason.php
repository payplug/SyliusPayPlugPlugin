<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Scalapay;

/**
 * Wire codes of the reasons Scalapay is not offered for an order, returned by the Shop API.
 */
enum ScalapayIneligibilityReason: string
{
    case METHOD_NOT_ENABLED = 'scalapay_method_not_enabled';
    case CURRENCY_NOT_SUPPORTED = 'scalapay_currency_not_supported';
    case AMOUNT_BELOW_MINIMUM = 'scalapay_amount_below_minimum';
    case AMOUNT_ABOVE_MAXIMUM = 'scalapay_amount_above_maximum';
    case COUNTRY_NOT_ELIGIBLE = 'scalapay_country_not_eligible';
    case WIDGET_UNAVAILABLE = 'scalapay_widget_unavailable';

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    public function toArray(array $parameters = []): array
    {
        return ['code' => $this->value] + $parameters;
    }
}
