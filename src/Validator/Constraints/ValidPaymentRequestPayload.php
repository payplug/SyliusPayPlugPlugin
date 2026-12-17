<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * On the Shop API AddPaymentRequest and UpdatePaymentRequest commands: the payload must follow the
 * contract of the PayPlug payment method, so that an invalid choice is refused with a 422 before
 * any payment request is created.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ValidPaymentRequestPayload extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
