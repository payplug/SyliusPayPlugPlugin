<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

use Sylius\Component\Payment\Model\PaymentInterface;

/**
 * The `payplug_status` hint added to the front URL the shopper is sent back to. A hint only: the
 * front reads the payment state from the Shop API.
 */
final class FrontReturnStatus
{
    public const QUERY_PARAMETER = 'payplug_status';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELED = 'canceled';

    public const PENDING = 'pending';

    public static function fromPaymentState(?string $state): string
    {
        return match ($state) {
            PaymentInterface::STATE_COMPLETED, PaymentInterface::STATE_AUTHORIZED => self::COMPLETED,
            PaymentInterface::STATE_FAILED => self::FAILED,
            PaymentInterface::STATE_CANCELLED => self::CANCELED,
            default => self::PENDING,
        };
    }
}
