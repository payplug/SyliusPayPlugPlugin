<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Scalapay;

use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfig;

final class ScalapayMerchantTokenReader
{
    /**
     * The token stored with the PayPlug limits, provided it was fetched in the environment (TEST
     * or LIVE) the gateway is in now.
     *
     * @param array<array-key, mixed> $config the whole gateway config
     */
    public static function read(array $config): ?string
    {
        $stored = PproConfig::fromArray($config[PproConfig::CONFIG_KEY] ?? null);

        if (null === $stored || '' === (string) $stored->merchantToken || !$stored->isFetchedInModeOf($config)) {
            return null;
        }

        return $stored->merchantToken;
    }
}
