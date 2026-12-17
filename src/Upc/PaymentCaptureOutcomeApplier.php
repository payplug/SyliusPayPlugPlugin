<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Upc;

use PayPlug\SyliusPayPlugPlugin\Command\PaymentCaptureFlow;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Output\PaymentOutput;
use PayplugUnifiedCore\Utilities\Helpers\ExecCodeMapper;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * Shared by CaptureHostedPaymentRequestHandler and CaptureAliasPaymentRequestHandler, the two
 * sibling capture paths that fail or apply the outcome of a Unified API payment creation call the
 * same way, differing only in what precedes it.
 */
final class PaymentCaptureOutcomeApplier
{
    // Deliberately generic, and deliberately NOT the caught exception's own message: that text
    // comes straight from the Unified API and routinely describes our own infrastructure or the
    // merchant's account configuration (a 403 reads "The IP address "10.x.x.x" is not allowed to
    // access this account."). The detail stays in the log and in the PaymentRequest's
    // response_data; the shopper only needs to know the payment didn't go through and their card
    // wasn't charged. Not the legacy error.transaction_failed_1click key, whose wording is
    // identical but whose name only fits the one-click flow — this applier serves both capture
    // paths.
    private const SHOPPER_ERROR_FLASH_KEY = 'payplug_sylius_payplug_plugin.error.transaction_failed';

    public function __construct(
        private LoggerInterface $logger,
        private StateMachineInterface $stateMachine,
        private IOrderStateMutator $orderStateMutator,
        private CheckoutSessionReader $checkoutSession,
    ) {
    }

    public function failPaymentRequest(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        \Throwable $e,
        PaymentCaptureFlow $flow,
    ): void {
        if ($e instanceof InvalidPaymentRequestPayloadException) {
            $this->logger->warning(\sprintf('[PayPlug][UPC] %s payment refused: invalid payment request payload.', $flow->value), [
                'sylius_payment_id' => $payment->getId(),
                'codes' => array_column($e->getViolations(), 'code'),
            ]);
            $paymentRequest->setResponseData($e->toResponseData());
        } else {
            $this->logger->error(\sprintf('[PayPlug][UPC] %s payment creation failed.', $flow->value), [
                'sylius_payment_id' => $payment->getId(),
                'error' => $e->getMessage(),
            ]);
            $paymentRequest->setResponseData(['error' => $e->getMessage()]);
        }
        $this->notifyShopper();
        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);
    }

    public function rejectFrontUrl(
        PaymentRequestInterface $paymentRequest,
        InvalidFrontUrlException $exception,
        PaymentCaptureFlow $flow,
    ): void {
        $this->logger->warning(\sprintf('[PayPlug][UPC] %s payment not created: front return URL rejected.', $flow->value), $exception->toLogContext());
        $paymentRequest->setResponseData($exception->toResponseData());
        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);
    }

    /**
     * Without this the capture failure is entirely silent to the customer: the Payment stays
     * "new" and the order "awaiting_payment" (both intentional — the payment is still
     * retryable), so they are simply redirected to the order summary with no indication that
     * anything went wrong.
     *
     * A missing session is not an error to report: this runs from the CLI
     * (UpdatePaymentStateCommand), from worker contexts and on the stateless Shop API too, where
     * the session cannot be used. There is no shopper to tell in those cases, and a failed
     * payment must not turn into a 500 because there was nowhere to put the message.
     */
    private function notifyShopper(): void
    {
        $session = $this->checkoutSession->session();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return;
        }

        $session->getFlashBag()->add('error', self::SHOPPER_ERROR_FLASH_KEY);
    }

    /**
     * Refunds are keyed by the payment's top-level id, so a creation response without one leaves
     * the payment unrefundable from the back office. Ids only: the response body carries customer
     * data.
     *
     * @param array{hosted_fields_payment_id?: string, hosted_fields_operation_id?: string} $hostedFieldsIds
     */
    public function warnWhenPaymentIdMissing(
        PaymentInterface $payment,
        PaymentCaptureFlow $flow,
        array $hostedFieldsIds,
    ): void {
        if (isset($hostedFieldsIds['hosted_fields_payment_id'])) {
            return;
        }

        $this->logger->warning('[PayPlug][UPC] Payment created but the response carried no payment id; it cannot be refunded from the back office until PayPlug returns a payment id.', [
            'sylius_payment_id' => $payment->getId(),
            'flow' => $flow->value,
            'hosted_fields_operation_id' => $hostedFieldsIds['hosted_fields_operation_id'] ?? null,
        ]);
    }

    public function applyOutcome(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        PaymentOutput $output,
    ): void {
        if (null !== $output->redirectHtml) {
            // The "recommended for web" 3DS-pending shape — an auto-submitting HTML form the
            // browser must render directly (see CaptureHttpResponseProvider). This is what the
            // Unified API actually returns by default; redirectUrl only appears when the request
            // explicitly set card.threeDSecure.displayMode=raw, which this plugin never does.
            $paymentRequest->setResponseData(['redirect_html' => $output->redirectHtml]);

            return;
        }

        if (null !== $output->redirectUrl) {
            $paymentRequest->setResponseData(['redirect_url' => $output->redirectUrl]);

            return;
        }

        // No 3DS redirect means the outcome is already known synchronously — apply it to the
        // actual Sylius Payment right away instead of waiting on the async webhook, which may
        // be delayed or, in this test environment, never arrive at all. SyliusOrderStateMutator
        // is idempotent (checks the state machine before transitioning), so it's safe to also
        // run again if/when the webhook (e.g. NotifyHostedPaymentRequestHandler) eventually shows up.
        $responseBody = \json_decode($output->body, true);
        $execCode = \is_array($responseBody) ? ($responseBody['execCode'] ?? null) : null;
        if (!\is_array($responseBody) || !\is_string($execCode)) {
            $paymentRequest->setResponseData(['status' => $output->status]);

            return;
        }

        // An authorization-only payment's success is "authorized", not "paid" — see
        // AuthorizationDetails::resolveCreationOutcome().
        $outcome = AuthorizationDetails::fromDetails($payment->getDetails())->resolveCreationOutcome(ExecCodeMapper::toPaymentOutcome($execCode));

        $responseData = ['status' => $output->status, 'outcome' => $outcome, 'exec_code' => $execCode];
        if (PaymentOutcome::FAILED === $outcome) {
            $responseData['decline'] = PaymentDeclineDetails::fromResponse($execCode, $responseBody)->toArray();
            $this->logFailureOtherThanIssuerRefusal($payment, $execCode, $responseBody);
        }
        $paymentRequest->setResponseData($responseData);

        $this->orderStateMutator->apply(ResourceIdentifier::toString($payment->getId()), $outcome);
    }

    /**
     * Ids, exec code and message only: the response body carries customer data.
     *
     * @param array<mixed> $responseBody
     */
    private function logFailureOtherThanIssuerRefusal(
        PaymentInterface $payment,
        string $execCode,
        array $responseBody,
    ): void {
        if (PaymentDeclineDetails::isIssuerRefusal($execCode)) {
            return;
        }

        $details = $payment->getDetails();
        $message = $responseBody['message'] ?? null;

        $this->logger->warning('[PayPlug][UPC] Payment not accepted for a reason other than a card issuer refusal.', [
            'sylius_payment_id' => $payment->getId(),
            'hosted_fields_payment_id' => $details['hosted_fields_payment_id'] ?? null,
            'hosted_fields_operation_id' => $details['hosted_fields_operation_id'] ?? null,
            'exec_code' => $execCode,
            'message' => \is_string($message) ? $message : null,
        ]);
    }
}
