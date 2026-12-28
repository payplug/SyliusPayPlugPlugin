<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Handler;

use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationLockKey;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationWebhookBody;
use PayPlug\SyliusPayPlugPlugin\Upc\CardDataFromPaymentMethodExtractor;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentOrderIdResolver;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentUpdateLock;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\RefundDetailsLockKey;
use PayPlug\SyliusPayPlugPlugin\Upc\ResourceIdentifier;
use PayPlug\SyliusPayPlugPlugin\Upc\ScopedConfigurationRepositoryInterface;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\Contracts\IPaymentRepository;
use PayplugUnifiedCore\DataValues\OperationData;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Exceptions\InvalidNotificationException;
use PayplugUnifiedCore\Utilities\Helpers\WebhookNotificationHelper;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;

/**
 * Verifies and applies a Unified API (Hosted Fields) webhook notification against a Payment
 * already resolved by UnifiedApiIpnAction, via PaymentRepositoryInterface::findOneByPayPlugPaymentId() —
 * which matches the webhook's own id against the PayPlug ids recorded in Payment::details,
 * including the "hosted_fields_payment_id" key CaptureHostedPaymentRequestHandler stores there.
 *
 * The static, per-account IPN receiver counterpart to NotifyHostedPaymentRequestHandler, which
 * instead resolves its target Payment via a per-request PaymentRequest hash and passes treat() the
 * operation read back from the API.
 *
 * Two entry points: treatReceivedNotification() for a body received from outside, which only tells
 * which operation to read back from PayPlug, and treat() for a body already read from PayPlug.
 * Either way, orderId and amount are cross-checked against the resolved Payment.
 *
 * treat() is called directly by NotifyHostedPaymentRequestHandler and StatusHostedPaymentRequestHandler's
 * GET polling fallback (same webhook-shaped payload, fetched instead of received) — the lock below
 * is keyed by operationId rather than by a caller-specific value so all callers serialize against
 * each other: without it, a poll and a genuinely concurrent webhook delivery for the same operation
 * could both pass isTreated() before either reaches markTreated().
 */
class HostedFieldsWebhookNotificationHandler
{
    // No admin field or other mechanism currently writes this key, so $expectedHeader below
    // always resolves empty and WebhookNotificationHelper::verifySignature() accepts every
    // notification unverified — see that method's docblock for why that's intentional here, not
    // a gap. Kept (rather than dropped) so a real secret, if one ever becomes configurable, is
    // still enforced without further changes on this end.
    private const CONFIG_KEY_WEBHOOK_AUTHORIZATION_HEADER = 'payplug_webhook_authorization_header';

    private const LOCK_KEY_PREFIX = 'payplug_upc_treat_';

    public function __construct(
        private IPaymentRepository $paymentRepository,
        private IOrderStateMutator $orderStateMutator,
        private ScopedConfigurationRepositoryInterface $configurationRepository,
        private PaymentUpdateLock $lock,
        private LoggerInterface $logger,
        private PayplugCardPersister $cardPersister,
        private OperationStatusFetcherInterface $operationStatusFetcher,
    ) {
    }

    /**
     * For a body received from outside: once verified, only its id is used, to select which of the
     * payment's recorded operations to read back from PayPlug. What is applied comes from that read.
     *
     * @param array<string, string> $headers
     *
     * @throws InvalidNotificationException if the received notification fails signature
     *                                       verification or parsing
     * @throws ApiException if the operation cannot be read back; nothing has been applied
     */
    public function treatReceivedNotification(PaymentInterface $payment, string $rawBody, array $headers): void
    {
        $method = self::resolveMethod($payment);
        $receivedId = $this->parseNotification($method, $rawBody, $headers)->operationId;

        $operationId = self::resolveOperationIdToRead($payment, $receivedId);
        if (null === $operationId) {
            $this->logger->critical('[PayPlug][UPC] Webhook notification not applied: no PayPlug operation id is stored on the payment.', [
                'sylius_payment_id' => $payment->getId(),
            ]);

            return;
        }

        // Only spares the API read for a repeated notification: applyLocked() checks again under
        // the lock, which is what guards against concurrent deliveries. An operation's outcome is
        // assumed final once treated: a later, different one for the same operation is not read.
        if ($this->paymentRepository->isTreated($operationId)) {
            return;
        }

        $this->treatOperationReadBack($payment, $method, $operationId, $headers);
    }

    /**
     * @param array<string, string> $headers
     *
     * @throws InvalidNotificationException if the notification fails signature verification or
     *                                       parsing — the caller is expected to catch this, same
     *                                       as it already does for the legacy SDK's PayplugException.
     */
    public function treat(PaymentInterface $payment, string $rawBody, array $headers): void
    {
        $operationData = $this->parseNotification(self::resolveMethod($payment), $rawBody, $headers);

        if (PaymentOutcome::THREE_DS_PENDING === $operationData->outcome) {
            // Not a final outcome — leave the payment as-is and, crucially, do not touch
            // isTreated()/markTreated(): a later, final notification for this same operation
            // must still be free to apply once it arrives. The 0001-is-pending knowledge itself
            // now lives in payplug/unified-plugin-core's ExecCodeMapper (see its docblock for the
            // full execcode-catalog reasoning), not duplicated here. Must run before any refund
            // matching below: a 3DS-pending notification is never a refund confirmation, and
            // classifying it as one this early would be wrong regardless of whether its
            // operationId also happens to match a recorded refund.
            return;
        }

        // A notification whose operation id matches one RefundPaymentProcessor already recorded
        // under $details['refunds'] (for both full and partial UHF refunds) confirms a refund
        // operation, not the payment's own outcome — ExecCodeMapper's "0000" => PAID mapping is
        // payment-shaped and would otherwise misreport a successful refund as the payment being
        // paid. UPC has no "refund" concept in its execCode/outcome vocabulary to lean on here
        // (see ExecCodeMapper), so this classification is made locally, from ids this plugin
        // itself generated and already knows the meaning of.
        $refundAmount = self::findMatchingRefundAmount($payment, $operationData->operationId);

        // Same local classification for a deferred-capture payment's captures/cancellations:
        // AuthorizedPaymentOperationProcessor recorded each one's operation id when it triggered
        // it, and already applied its effect on the payment state synchronously — the webhook
        // only confirms it.
        $authorizationOperation = null === $refundAmount
            ? AuthorizationDetails::fromDetails($payment->getDetails())->findOperation($operationData->operationId)
            : null;
        if (null !== $authorizationOperation) {
            $this->treatAuthorizationOperation($payment, $rawBody, $operationData, $authorizationOperation);

            return;
        }

        if (null === $refundAmount) {
            $this->resolveAuthorizationOutcome($payment, $rawBody, $operationData);
        }

        $this->applyConfirmation($payment, $rawBody, $operationData, $refundAmount);
    }

    /**
     * The id of the refund, capture or cancellation the notification confirms, otherwise the one of
     * the operation that created the payment (null when none is stored).
     */
    private static function resolveOperationIdToRead(PaymentInterface $payment, string $receivedId): ?string
    {
        if (self::isRecordedConfirmation($payment, $receivedId)) {
            return $receivedId;
        }

        $operationId = $payment->getDetails()['hosted_fields_operation_id'] ?? null;

        return \is_string($operationId) && '' !== $operationId ? $operationId : null;
    }

    private static function isRecordedConfirmation(PaymentInterface $payment, string $operationId): bool
    {
        return self::isRecordedRefund($payment, $operationId) ||
            null !== AuthorizationDetails::fromDetails($payment->getDetails())->findOperation($operationId);
    }

    /**
     * Exact id match only: the fallback findMatchingRefundIndex() makes to a refund recorded
     * without an id would also match the PayPlug payment id, which is not an operation to read.
     */
    private static function isRecordedRefund(PaymentInterface $payment, string $operationId): bool
    {
        $refunds = self::resolveOwnRefunds($payment, $operationId) ?? [];
        $index = self::findMatchingRefundIndex($refunds, $operationId);
        $refund = null === $index ? null : $refunds[$index];

        return \is_array($refund) && $operationId === ($refund['id'] ?? null);
    }

    /**
     * The received headers are passed on to treat() so that a configured secret still verifies.
     *
     * @param array<string, string> $headers
     *
     * @throws ApiException
     */
    private function treatOperationReadBack(
        PaymentInterface $payment,
        PaymentMethodInterface $method,
        string $operationId,
        array $headers,
    ): void {
        try {
            $body = $this->operationStatusFetcher->getOperation($operationId, $method)['body'];
            if (
                self::isRecordedConfirmation($payment, $operationId) &&
                $operationId !== $this->parseNotification($method, $body, $headers)->operationId
            ) {
                // treat() classifies a confirmation by its id: another one would be taken for a
                // different operation of the payment.
                throw new ApiException('PayPlug returned another operation.');
            }

            $this->treat($payment, $body, $headers);
        } catch (ApiException | InvalidNotificationException $exception) {
            throw new ApiException(
                \sprintf('Reading back PayPlug operation "%s" failed: %s', $operationId, $exception->getMessage()),
                $exception->getCode(),
                $exception,
            );
        }
    }

    private static function resolveMethod(PaymentInterface $payment): PaymentMethodInterface
    {
        $method = $payment->getMethod();
        if (!$method instanceof PaymentMethodInterface) {
            throw new \LogicException('The payment has no payment method, so no webhook secret can be resolved for it.');
        }

        return $method;
    }

    /**
     * The shared secret the notification is verified against is stored per gateway config, so it
     * has to be read from the account this payment was created on — another channel's header would
     * reject a legitimate webhook (or, worse, accept a foreign one).
     *
     * @param array<string, string> $headers
     *
     * @throws InvalidNotificationException
     */
    private function parseNotification(PaymentMethodInterface $method, string $rawBody, array $headers): OperationData
    {
        $expectedHeader = $this->configurationRepository->forPaymentMethod($method)->get(self::CONFIG_KEY_WEBHOOK_AUTHORIZATION_HEADER) ?? '';

        return WebhookNotificationHelper::parse($headers, $rawBody, $expectedHeader);
    }

    // Split out of treat() to keep its own return count within SonarCloud's limit (php:S1142).
    // $refundAmount is non-null when the notification confirms one of the payment's recorded refunds.
    // A successful one is only tracked: RefundPaymentProcessor created the refund before recording
    // it, and it listens to the payment's "refund" transition to refund the whole remaining amount,
    // so applying REFUNDED here would create a second refund.
    private function applyConfirmation(
        PaymentInterface $payment,
        string $rawBody,
        OperationData $operationData,
        ?int $refundAmount,
    ): void {
        if (!$this->matchesPayment($payment, $operationData, $refundAmount ?? $payment->getAmount())) {
            return;
        }

        if (null === $refundAmount) {
            $this->applyLocked($payment, $rawBody, $operationData);

            return;
        }

        if (PaymentOutcome::PAID === $operationData->outcome) {
            $operationData->outcome = PaymentOutcome::REFUNDED;
            $this->applyLocked($payment, $rawBody, $operationData, applyOutcome: false);

            return;
        }

        $this->treatFailedRefund($payment, $rawBody, $operationData);
    }

    // The refund itself failed (or is still pending) per its own execCode — this must never be
    // forced into REFUNDED (the money never moved), nor forwarded as-is to the payment's own state
    // machine: PaymentOutcome::FAILED maps to TRANSITION_FAIL (see SyliusOrderStateMutator), which
    // means "this PAYMENT failed," not "this refund attempt failed" — the underlying payment
    // already succeeded, only the refund didn't. Track/log only, so this notification stops being
    // redelivered without ever touching the Payment's own state.
    private function treatFailedRefund(PaymentInterface $payment, string $rawBody, OperationData $operationData): void
    {
        $this->logger->error('[PayPlug][UPC] Refund confirmation reports a non-success outcome.', [
            'sylius_payment_id' => $payment->getId(),
            'operation_id' => $operationData->operationId,
            'outcome' => $operationData->outcome,
            'exec_code' => $operationData->execCode,
        ]);

        if (!$this->markMatchedRefundAsFailedLocked($payment, $operationData->operationId)) {
            // Couldn't acquire the lock guarding this payment's $details['refunds'] —
            // RefundPaymentProcessor is creating a refund for it right now (see
            // markMatchedRefundAsFailedLocked()'s own docblock). Return without calling
            // applyLocked(): isTreated()/markTreated() are never touched, so this notification
            // stays free to be redelivered and retried once that refund creation has released the
            // lock, instead of being marked treated without its 'failed' flag ever being recorded.
            return;
        }

        $this->applyLocked($payment, $rawBody, $operationData, applyOutcome: false);
    }

    /**
     * For an authorization-only payment, the confirmation of its own creation reads "authorized",
     * never "paid" (see AuthorizationDetails::resolveCreationOutcome()) — and, after a 3DS
     * challenge, is also the first place its capture deadline shows up. Any other operation id
     * reaching here on such a payment is one Sylius never triggered: mapping it to AUTHORIZED
     * too keeps it from ever completing the payment on a guess.
     */
    private function resolveAuthorizationOutcome(
        PaymentInterface $payment,
        string $rawBody,
        OperationData $operationData,
    ): void {
        $authorization = AuthorizationDetails::fromDetails($payment->getDetails());
        if (!$authorization->isDeferred()) {
            return;
        }

        $operationData->outcome = $authorization->resolveCreationOutcome($operationData->outcome);
        if (PaymentOutcome::AUTHORIZED === $operationData->outcome) {
            $payment->setDetails(AuthorizationWebhookBody::withMaxCaptureDate($payment->getDetails(), $rawBody));
        }
    }

    /**
     * A success confirms what the payment state already reflects, so it is only tracked as
     * treated. A failure means an operation accepted synchronously did not actually go through:
     * its entry is flagged failed (so the remaining capturable amount counts it back in) and, since
     * the payment may already have moved on to "completed"/"cancelled" on the strength of it,
     * logged critically for the merchant to reconcile — no automatic transition can undo those.
     *
     * @param array{operation: string, amount: int} $authorizationOperation
     */
    private function treatAuthorizationOperation(
        PaymentInterface $payment,
        string $rawBody,
        OperationData $operationData,
        array $authorizationOperation,
    ): void {
        if (!$this->matchesPayment($payment, $operationData, $authorizationOperation['amount'])) {
            return;
        }

        if (PaymentOutcome::PAID !== $operationData->outcome) {
            $this->logger->critical('[PayPlug][UPC] An authorization operation accepted earlier is reported as not completed; the payment needs manual reconciliation.', [
                'sylius_payment_id' => $payment->getId(),
                'payment_state' => $payment->getState(),
                'operation' => $authorizationOperation['operation'],
                'operation_id' => $operationData->operationId,
                'outcome' => $operationData->outcome,
                'exec_code' => $operationData->execCode,
            ]);

            $flagged = $this->lock->updatePayment(
                $payment,
                AuthorizationLockKey::forPaymentId($payment->getId()),
                static fn () => $payment->setDetails(AuthorizationDetails::withOperationFailed($payment->getDetails(), $authorizationOperation['operation'], $operationData->operationId)),
            );
            if (!$flagged) {
                // An operation on this payment is in progress; leave this notification untreated
                // so its redelivery flags the entry once the lock is free.
                return;
            }
        }

        $this->applyLocked($payment, $rawBody, $operationData, applyOutcome: false);
    }

    // Split out of treat() to keep its own return count within SonarCloud's limit (php:S1142) —
    // same rationale as matchesPayment() below: this is its own self-contained "acquire, check
    // idempotency, apply" unit, not a fragment that needs to share treat()'s return budget.
    // $applyOutcome false skips the orderStateMutator call while still tracking the notification
    // as treated — used when the resolved $operationData->outcome must not reach the Payment's
    // own state machine at all: refund, capture and cancellation confirmations, successful or not
    // (see applyConfirmation(), treatFailedRefund() and treatAuthorizationOperation() above). None
    // of them reaches maybeSaveCard(), which only runs alongside an outcome being applied.
    private function applyLocked(
        PaymentInterface $payment,
        string $rawBody,
        OperationData $operationData,
        bool $applyOutcome = true,
    ): void {
        // Not run when another delivery/poll for the same operation is already being processed —
        // whichever holds the lock applies the outcome, nothing more to do here.
        $this->lock->run(self::LOCK_KEY_PREFIX . $operationData->operationId, function () use ($payment, $rawBody, $operationData, $applyOutcome): void {
            if ($this->paymentRepository->isTreated($operationData->operationId)) {
                return;
            }

            $this->paymentRepository->save($operationData);
            if ($applyOutcome) {
                $this->orderStateMutator->apply(ResourceIdentifier::toString($payment->getId()), $operationData->outcome);
            }
            $this->paymentRepository->markTreated($operationData->operationId);

            // AUTHORIZED too: a deferred-capture payment's card is saved once its authorization
            // is confirmed, exactly like an immediate one's once it is paid. Never for a
            // notification only tracked ($applyOutcome false) — a capture/cancellation
            // confirmation also reads PAID, and has no card to save.
            if ($applyOutcome && \in_array($operationData->outcome, [PaymentOutcome::PAID, PaymentOutcome::AUTHORIZED], true)) {
                $this->maybeSaveCard($payment, $rawBody);
            }
        });
    }

    // A 3DS-challenge capture never gets an alias back synchronously (CaptureHostedPaymentRequestHandler
    // only sees one on a direct, frictionless success) — this handler, reached once the challenge is
    // validated, is the only place a 3DS payment's card ever gets saved. $rawBody is the operation
    // read back from PayPlug and already carries the alias and card metadata under paymentMethod,
    // so no extra API call is needed here.
    private function maybeSaveCard(PaymentInterface $payment, string $rawBody): void
    {
        $details = $payment->getDetails();
        if (true !== ($details['hosted_fields_save_card'] ?? false)) {
            return;
        }

        $method = $payment->getMethod();
        if (null === $method) {
            return;
        }

        $cardData = CardDataFromPaymentMethodExtractor::extractFromDecoded(\json_decode($rawBody, true));
        $aliasId = $cardData['aliasId'] ?? null;
        if (null === $aliasId) {
            $this->logger->error('[PayPlug][UPC] Save-card was requested but the operation carried no alias id.', [
                'sylius_payment_id' => $payment->getId(),
            ]);

            return;
        }

        $this->cardPersister->persist($aliasId, $payment, $method, $details, $cardData);
    }

    // Split out of treat() to keep its own return count within SonarCloud's limit (php:S1142) —
    // both branches here mean "nothing to apply," they just differ in whether that's expected
    // (still-pending) or a problem worth logging over (mismatch).
    private function matchesPayment(PaymentInterface $payment, OperationData $operationData, ?int $expectedAmount): bool
    {
        if (PaymentOutcome::THREE_DS_PENDING === $operationData->outcome) {
            // Not a final outcome — leave the payment as-is and, crucially, do not touch
            // isTreated()/markTreated(): a later, final notification for this same operation
            // must still be free to apply once it arrives. The 0001-is-pending knowledge itself
            // now lives in payplug/unified-plugin-core's ExecCodeMapper (see its docblock for the
            // full execcode-catalog reasoning), not duplicated here.
            return false;
        }

        $expectedOrderId = PaymentOrderIdResolver::resolve($payment->getOrder(), $payment->getId());
        if ($operationData->orderId !== $expectedOrderId || $operationData->amount !== $expectedAmount) {
            $this->logger->error('[PayPlug][UPC] Hosted Fields operation does not match the payment it was resolved against.', [
                'sylius_payment_id' => $payment->getId(),
                'expected_order_id' => $expectedOrderId,
                'received_order_id' => $operationData->orderId,
                'expected_amount' => $expectedAmount,
                'received_amount' => $operationData->amount,
            ]);

            return false;
        }

        return true;
    }

    // $details['refunds'] entries are RefundPaymentProcessor's own — see
    // processHostedFields()/processHostedFieldsWithAmount() — {internal_id, id, amount}, id being
    // the refund operation's own id (from createRefund()'s response operationIds[0]).
    private static function findMatchingRefundAmount(PaymentInterface $payment, string $operationId): ?int
    {
        $refunds = self::resolveOwnRefunds($payment, $operationId);
        if (null === $refunds) {
            return null;
        }

        $index = self::findMatchingRefundIndex($refunds, $operationId);
        if (null === $index) {
            return null;
        }

        $entry = $refunds[$index];
        $amount = \is_array($entry) ? ($entry['amount'] ?? null) : null;

        return \is_int($amount) ? $amount : null;
    }

    /**
     * Calls markMatchedRefundAsFailed() below under RefundDetailsLockKey, on details read again
     * once the lock is held and committed before its release, so this read-modify-write of
     * $details['refunds'] can't interleave with
     * RefundPaymentProcessor::processHostedFields()/processHostedFieldsWithAmount()'s own — which
     * acquire the very same key around their (network-call-spanning) read-modify-write of that
     * same array — and silently lose one of the two writes. Returns false, without calling
     * markMatchedRefundAsFailed() at all, when the lock is already held (a refund creation for
     * this payment is in progress right now): the caller must not proceed to mark this
     * notification treated in that case, so it stays free to be redelivered and retried once the
     * lock is free.
     */
    private function markMatchedRefundAsFailedLocked(PaymentInterface $payment, string $operationId): bool
    {
        $flagged = $this->lock->updatePayment(
            $payment,
            RefundDetailsLockKey::forPaymentId($payment->getId()),
            static fn () => self::markMatchedRefundAsFailed($payment, $operationId),
        );
        if (!$flagged) {
            $this->logger->error('[PayPlug][UPC] Could not acquire the refund-details lock to flag a failed refund; a refund creation is likely in progress for this payment.', [
                'sylius_payment_id' => $payment->getId(),
                'operation_id' => $operationId,
            ]);
        }

        return $flagged;
    }

    /**
     * Neutralizes the matched refund entry's 'amount' contribution — flags it 'failed' => true —
     * so a later RefundPaymentProcessor::processHostedFields() full-refund call (which sums every
     * $details['refunds'] entry to derive the remaining balance still owed) doesn't count money
     * that was accepted synchronously by createRefund() but never actually moved, per this same
     * notification's own non-success outcome. The entry itself (id/amount) is kept, not removed,
     * as an audit trail of the failed attempt. Only ever called while holding RefundDetailsLockKey
     * — see markMatchedRefundAsFailedLocked() above, its only caller.
     */
    private static function markMatchedRefundAsFailed(PaymentInterface $payment, string $operationId): void
    {
        $refunds = self::resolveOwnRefunds($payment, $operationId);
        if (null === $refunds) {
            return;
        }

        $index = self::findMatchingRefundIndex($refunds, $operationId);
        if (null === $index || !\is_array($refunds[$index])) {
            return;
        }

        $refunds[$index]['failed'] = true;
        $details = $payment->getDetails();
        $details['refunds'] = $refunds;
        $payment->setDetails($details);
    }

    /**
     * @return mixed[]|null $details['refunds'] as an array, or null when $operationId is either
     *      the known payment-creation operation id (never a refund — see the inline comment
     *      below) or $details['refunds'] itself isn't a usable array.
     */
    private static function resolveOwnRefunds(PaymentInterface $payment, string $operationId): ?array
    {
        $details = $payment->getDetails();

        // The original payment-creation notification always carries the exact operation id
        // CaptureHostedPaymentRequestHandler recorded under hosted_fields_operation_id at
        // creation time — never a refund. The unresolved-entry fallback in
        // findMatchingRefundIndex() must not misclassify a delayed/redelivered copy of THAT
        // notification as an unrelated refund just because a refund with no captured id also
        // happens to exist on this payment.
        $paymentOperationId = $details['hosted_fields_operation_id'] ?? null;
        if (\is_string($paymentOperationId) && $paymentOperationId === $operationId) {
            return null;
        }

        $refunds = $details['refunds'] ?? null;

        return \is_array($refunds) ? $refunds : null;
    }

    /**
     * @param mixed[] $refunds
     *
     * A refund entry with a null id means RefundPaymentProcessor's own createRefund() call
     * returned a 2xx response whose body carried no operationIds (logged there as an error at
     * the time) — treat() falls back to the most recent such unresolved entry rather than letting
     * the confirmation fall through unmatched and get misapplied as a plain payment one. A
     * received notification never selects a refund this way (see isRecordedRefund()). Ambiguous
     * only if more than one refund for the same payment independently hit that same
     * malformed-response edge case, which the upstream error log already flags as needing manual
     * attention.
     */
    private static function findMatchingRefundIndex(array $refunds, string $operationId): ?int
    {
        $unresolvedIndex = null;

        foreach ($refunds as $index => $refund) {
            if (!\is_int($index) || !\is_array($refund) || !\is_int($refund['amount'] ?? null)) {
                continue;
            }

            $refundOperationId = $refund['id'] ?? null;
            if ($refundOperationId === $operationId) {
                return $index;
            }

            if (null === $refundOperationId) {
                $unresolvedIndex = $index;
            }
        }

        return $unresolvedIndex;
    }
}
