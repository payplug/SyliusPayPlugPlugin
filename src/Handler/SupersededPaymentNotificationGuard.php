<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Handler;

use Payplug\Resource\APIResource;
use Payplug\Resource\IVerifiableAPIResource;
use Payplug\Resource\Payment;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\PayPlugPaymentDetails;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentInterface;

/**
 * Recognises the notification of a PayPlug payment that another one replaced on the same order
 * payment, once the order payment is locked and read again.
 */
final class SupersededPaymentNotificationGuard
{
    /** Order payment states that still await a payment. */
    private const OPEN_STATES = [PaymentInterface::STATE_NEW, PaymentInterface::STATE_PROCESSING];

    public function __construct(
        private OrderPaymentLocker $paymentLocker,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Locks the payment first: a capture that replaces the PayPlug payment meanwhile is read here, instead
     * of being overwritten by this notification.
     *
     * A replaced PayPlug payment that took money, on an order payment still new or processing, becomes its
     * PayPlug payment again: the notification is then applied, and refunds target it.
     */
    public function isSuperseded(PaymentInterface $payment, IVerifiableAPIResource $resource): bool
    {
        $this->paymentLocker->lock($payment);
        $storedId = $payment->getDetails()['payment_id'] ?? null;
        if (!$resource instanceof Payment || !\is_string($storedId) || '' === $storedId || $storedId === $resource->__get('id')) {
            return false;
        }

        $context = [
            'order_number' => $payment->getOrder()?->getNumber(),
            'notified_payplug_payment_id' => $resource->__get('id'),
            'current_payplug_payment_id' => $storedId,
        ];
        if ($this->isIgnored($payment, $resource, $context)) {
            return true;
        }

        $payment->setDetails([
            ...\array_diff_key($payment->getDetails(), PayPlugPaymentDetails::DESCRIBING_ONE_PAYMENT),
            'payment_id' => $resource->__get('id'),
        ]);

        return false;
    }

    /** @param array<string, mixed> $context */
    private function isIgnored(PaymentInterface $payment, Payment $resource, array $context): bool
    {
        if (!$this->tookMoney($resource)) {
            $this->logger->info('[PayPlug] Notification of a replaced PayPlug payment ignored.', $context);

            return true;
        }

        if (!\in_array($payment->getState(), self::OPEN_STATES, true)) {
            $this->logger->error('[PayPlug] A replaced PayPlug payment took money while the order payment no longer awaits a payment: it needs manual reconciliation.', [
                ...$context,
                'order_payment_state' => $payment->getState(),
            ]);

            return true;
        }

        $this->logger->error('[PayPlug] A replaced PayPlug payment took money: the order payment refers to it again and its notification is applied, check the order for reconciliation.', $context);

        return false;
    }

    private function tookMoney(Payment $resource): bool
    {
        return true === $this->read($resource, 'is_paid') ||
            null !== $this->read($this->read($resource, 'authorization'), 'expires_at');
    }

    private function read(mixed $resource, string $attribute): mixed
    {
        return $resource instanceof APIResource && $resource->__isset($attribute) ? $resource->__get($attribute) : null;
    }
}
