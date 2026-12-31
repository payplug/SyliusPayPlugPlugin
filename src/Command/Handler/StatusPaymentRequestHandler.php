<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use Payplug\Resource\Payment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\StatusPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Handler\PaymentNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\PaymentTransitionApplier;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class StatusPaymentRequestHandler
{
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private StateMachineInterface $stateMachine,
        private PayPlugApiClientFactoryInterface $apiClientFactory,
        private PaymentNotificationHandler $paymentNotificationHandler,
        private PaymentTransitionApplier $paymentTransitionApplier,
        private LoggerInterface $logger,
        private OrderPaymentLocker $paymentLocker,
    ) {}

    public function __invoke(StatusPaymentRequest $statusPaymentRequest): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($statusPaymentRequest);
        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $this->paymentLocker->lock($payment);
        // The `status` query parameter of a return URL can be set by anyone opening it: a cancel is
        // only applied when PayPlug does not report the payment paid or authorized, and every
        // other outcome is read from PayPlug.
        if (PayPlugApiClientInterface::STATUS_CANCELED === $statusPaymentRequest->getForcedStatus()) {
            $this->handleForcedCancel($paymentRequest, $payment);

            return;
        }
        $client = $this->createClient($payment);
        /** @var string|null $payplugPaymentId */
        $payplugPaymentId = $payment->getDetails()['payment_id'] ?? null;
        if (null === $payplugPaymentId) {
            $this->logger->warning('No PayPlug payment ID found in payment details.', ['payment_id' => $payment->getId(), 'order_id' => $payment->getOrder()?->getId()]);
            $payment->setDetails(['status' => PayPlugApiClientInterface::FAILED]);
            $this->paymentTransitionApplier->apply($payment);

            return;
        }

        $payplugPayment = $client->retrieve($payplugPaymentId);
        $details = $this->readPayplugOutcome($payment, $payplugPayment);

        $this->applyPayplugOutcome($paymentRequest, $payment, $payplugPayment, $details);
    }

    private function handleForcedCancel(PaymentRequestInterface $paymentRequest, PaymentInterface $payment): void
    {
        $payplugPaymentId = $payment->getDetails()['payment_id'] ?? null;
        if (\is_string($payplugPaymentId)) {
            $payplugPayment = $this->createClient($payment)->retrieve($payplugPaymentId);
            $details = $this->readPayplugOutcome($payment, $payplugPayment);

            if (\in_array($details['status'] ?? null, [PayPlugApiClientInterface::STATUS_CAPTURED, PayPlugApiClientInterface::STATUS_AUTHORIZED], true)) {
                $this->applyPayplugOutcome($paymentRequest, $payment, $payplugPayment, $details);

                return;
            }
        }

        $previousDetails = $payment->getDetails();
        $payment->setDetails([
            ...$previousDetails,
            'status' => PayPlugApiClientInterface::STATUS_CANCELED,
        ]);

        if (!$this->paymentTransitionApplier->apply($payment)) {
            $payment->setDetails($previousDetails);
        }

        $this->completePaymentRequest($paymentRequest);
    }

    /**
     * treat() reads the payment again without a lock. On MySQL and MariaDB, that read can return the
     * payment as it was before another request changed it, so what was read under the lock is put back
     * for the decisions that follow.
     *
     * @return \ArrayObject<array-key, mixed>
     */
    private function readPayplugOutcome(PaymentInterface $payment, Payment $payplugPayment): \ArrayObject
    {
        /** @var string $lockedState */
        $lockedState = $payment->getState();
        $lockedDetails = $payment->getDetails();

        $details = new \ArrayObject($lockedDetails);
        $this->paymentNotificationHandler->treat($payment, $payplugPayment, $details);

        $payment->setState($lockedState);
        $payment->setDetails($lockedDetails);

        return $details;
    }

    /**
     * @param \ArrayObject<array-key, mixed> $details
     */
    private function applyPayplugOutcome(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        Payment $payplugPayment,
        \ArrayObject $details,
    ): void {
        $paymentRequest->setResponseData((array) $payplugPayment);
        $payment->setDetails($details->getArrayCopy());
        if ($payment->getState() !== PaymentInterface::STATE_COMPLETED) {
            // If is already completed, do not try to update it again (updated by notification)
            $this->paymentTransitionApplier->apply($payment);
        }

        $this->completePaymentRequest($paymentRequest);
    }

    private function createClient(PaymentInterface $payment): PayPlugApiClientInterface
    {
        $method = $payment->getMethod();
        if (null === $method) {
            throw new \LogicException('Payment method is not set for the payment.');
        }

        return $this->apiClientFactory->createForPaymentMethod($method);
    }

    private function completePaymentRequest(PaymentRequestInterface $paymentRequest): void
    {
        $this->stateMachine->apply(
            $paymentRequest,
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_COMPLETE,
        );
    }
}
