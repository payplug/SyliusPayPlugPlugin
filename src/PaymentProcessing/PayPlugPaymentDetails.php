<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentProcessing;

/**
 * Keys of the payment details that describe one PayPlug payment besides its id, dropped when the order
 * payment changes to another PayPlug payment.
 */
final class PayPlugPaymentDetails
{
    public const DESCRIBING_ONE_PAYMENT = ['failure' => true, 'redirect_url' => true, 'payplug_response' => true];
}
