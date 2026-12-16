<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentRequest;

/**
 * The shopper's choices sent in the payment request payload, once validated by
 * PaymentRequestPayloadReader. A null (or false) property means the payload does not carry that
 * choice.
 */
final readonly class PaymentRequestPayload
{
    public function __construct(
        public ?string $oneyPaymentChoice = null,
        public ?string $payplugCardChoice = null,
        public bool $integratedPayment = false,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return null === $this->oneyPaymentChoice && null === $this->payplugCardChoice && !$this->integratedPayment;
    }
}
