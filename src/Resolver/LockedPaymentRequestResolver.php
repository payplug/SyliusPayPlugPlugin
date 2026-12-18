<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use Sylius\Bundle\PaymentBundle\Checker\FinalizedPaymentRequestCheckerInterface;
use Sylius\Bundle\PaymentBundle\Command\PaymentRequestHashAwareInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

/**
 * Resolves the payment request of a capture that creates a PayPlug payment, with its order and its
 * payment locked, and the payment read again.
 *
 * The row locks are held until the transaction of the payment request bus commits: a concurrent capture
 * waits, then reads the PayPlug payment stored by this one. A lock released by the handler would let
 * it in before the commit, and charge the order twice.
 */
final class LockedPaymentRequestResolver
{
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private FinalizedPaymentRequestCheckerInterface $finalizedPaymentRequestChecker,
        private OrderPaymentLocker $paymentLocker,
    ) {
    }

    /**
     * @return PaymentRequestInterface|null null when the request was already handled, which happens
     *                                      when Messenger delivers its message again
     */
    public function resolve(PaymentRequestHashAwareInterface $command): ?PaymentRequestInterface
    {
        $paymentRequest = $this->paymentRequestProvider->provide($command);
        if ($this->finalizedPaymentRequestChecker->isFinal($paymentRequest)) {
            return null;
        }

        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $this->paymentLocker->lock($payment);

        return $paymentRequest;
    }
}
