<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentReference;

use Psr\Log\LoggerInterface;

/**
 * The id comes from an unauthenticated notification body, read before any signature check, so
 * only its first characters are logged.
 */
final class PaymentReferenceLookupMissLogger
{
    public const LOGGED_ID_MAX_LENGTH = 64;

    public static function log(LoggerInterface $logger, string $payplugId): void
    {
        $logger->warning(
            '[PayPlug] Notification for a PayPlug id matching no payment; if the payment predates the plugin upgrade, run bin/console payplug:payment-references:rebuild.',
            ['payplug_id' => \mb_substr($payplugId, 0, self::LOGGED_ID_MAX_LENGTH)],
        );
    }
}
