<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Oney;

/**
 * Wire codes of the reasons an order cannot be paid with Oney, returned by the Shop API.
 */
enum OneyIneligibilityReason: string
{
    case NOT_ENABLED = 'oney_not_enabled';
    case AMOUNT_BELOW_MINIMUM = 'oney_amount_below_minimum';
    case AMOUNT_ABOVE_MAXIMUM = 'oney_amount_above_maximum';
    case CURRENCY_NOT_SUPPORTED = 'oney_currency_not_supported';
    case TOO_MANY_ITEMS = 'oney_too_many_items';
    case ADDRESS_MISSING = 'oney_address_missing';
    case COUNTRY_NOT_ELIGIBLE = 'oney_country_not_eligible';
    case EMAIL_INVALID = 'oney_email_invalid';
    case SHIPPING_PHONE_INVALID = 'oney_shipping_phone_invalid';
    case BILLING_PHONE_INVALID = 'oney_billing_phone_invalid';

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
