<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Handler;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserterInterface;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Handler\HostedFieldsWebhookNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentUpdateLock;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\ScopedConfigurationRepositoryInterface;
use PayplugUnifiedCore\Contracts\ILock;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\Contracts\IPaymentRepository;
use PayplugUnifiedCore\DataValues\OperationData;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Exceptions\InvalidNotificationException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\Payment as BasePayment;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;

final class HostedFieldsWebhookNotificationHandlerTest extends TestCase
{
    private IPaymentRepository&MockObject $paymentRepository;

    private IOrderStateMutator&MockObject $orderStateMutator;

    private ScopedConfigurationRepositoryInterface&MockObject $configurationRepository;

    private ILock&MockObject $lock;

    private EntityManagerInterface&MockObject $entityManager;

    private LoggerInterface&MockObject $logger;

    private FactoryInterface&MockObject $payplugCardFactory;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private CardInserterInterface&MockObject $cardInserter;

    private OperationStatusFetcherInterface&MockObject $operationStatusFetcher;

    private HostedFieldsWebhookNotificationHandler $handler;

    protected function setUp(): void
    {
        $this->paymentRepository = $this->createMock(IPaymentRepository::class);
        $this->orderStateMutator = $this->createMock(IOrderStateMutator::class);
        $this->configurationRepository = $this->createMock(ScopedConfigurationRepositoryInterface::class);
        // The handler scopes before reading; these tests stub one account, so it scopes to itself.
        $this->configurationRepository->method('forPaymentMethod')->willReturnSelf();
        $this->lock = $this->createMock(ILock::class);
        $this->lock->method('acquire')->willReturn(true);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('wrapInTransaction')->willReturnCallback(function (callable $operation): void {
            $operation($this->entityManager);
            $this->entityManager->flush();
        });
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->payplugCardFactory = $this->createMock(FactoryInterface::class);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);
        $this->cardInserter = $this->createMock(CardInserterInterface::class);
        $this->operationStatusFetcher = $this->createMock(OperationStatusFetcherInterface::class);

        $this->handler = $this->createHandler();
    }

    private function createHandler(): HostedFieldsWebhookNotificationHandler
    {
        return new HostedFieldsWebhookNotificationHandler(
            $this->paymentRepository,
            $this->orderStateMutator,
            $this->configurationRepository,
            new PaymentUpdateLock($this->lock, $this->entityManager),
            $this->logger,
            new PayplugCardPersister($this->payplugCardFactory, $this->payplugCardRepository, $this->cardInserter),
            $this->operationStatusFetcher,
        );
    }

    /**
     * @param mixed[] $details
     */
    private function payment(
        int $id = 42,
        int $amount = 1000,
        ?string $orderNumber = null,
        array $details = [],
        ?PaymentMethodInterface $method = null,
        ?CustomerInterface $customer = null,
    ): PaymentInterface&MockObject {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn($id);
        $payment->method('getAmount')->willReturn($amount);
        $payment->method('getDetails')->willReturn($details);
        // A UHF payment always has a method — treat() resolves the webhook secret from its gateway
        // config — so the tests that don't care which one still get one.
        $payment->method('getMethod')->willReturn($method ?? $this->createMock(PaymentMethodInterface::class));

        if (null !== $orderNumber || null !== $customer) {
            $order = $this->createMock(OrderInterface::class);
            $order->method('getNumber')->willReturn($orderNumber);
            $order->method('getCustomer')->willReturn($customer);
            $payment->method('getOrder')->willReturn($order);
        } else {
            $payment->method('getOrder')->willReturn(null);
        }

        return $payment;
    }

    public function testTreat_onValidNotification_savesTreatsAndAppliesTheOutcomeAgainstTheResolvedPayment(): void
    {
        // orderId here ("42") matches the payment id fallback used when the payment has no order
        // yet — the same fallback CaptureHostedPaymentRequestHandler uses when sending orderId to
        // PayPlug at creation time (order number if present, else the payment id).
        $body = \json_encode(['id' => 'op_123', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000]);

        $this->configurationRepository->method('get')->with('payplug_webhook_authorization_header')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_123')->willReturn(false);

        $this->lock->expects(self::once())->method('acquire')->with('payplug_upc_treat_op_123', 30)->willReturn(true);
        $this->lock->expects(self::once())->method('release')->with('payplug_upc_treat_op_123');
        $this->paymentRepository->expects(self::once())->method('save');
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_123');
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treat($this->payment(42, 1000), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * Guards the race StatusHostedPaymentRequestHandler's GET polling fallback can create: if a
     * genuine webhook delivery for the same operation is already inside treat() (lock held), a
     * concurrent caller must back off rather than double-apply.
     */
    public function testTreat_whenLockCannotBeAcquired_doesNothingAndReturnsSilently(): void
    {
        $body = \json_encode(['id' => 'op_123', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        // A fresh mock rather than reconfiguring $this->lock: setUp()'s unconditional
        // ->method('acquire')->willReturn(true) stub would otherwise still win over this one.
        $this->lock = $this->createMock(ILock::class);
        $this->lock->method('acquire')->willReturn(false);
        $this->handler = $this->createHandler();

        $this->paymentRepository->expects(self::never())->method('isTreated');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->paymentRepository->expects(self::never())->method('markTreated');
        $this->orderStateMutator->expects(self::never())->method('apply');
        $this->lock->expects(self::never())->method('release');

        $this->handler->treat($this->payment(42, 1000), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onPendingThreeDsExecCode_doesNothingAndReturnsSilently(): void
    {
        $body = \json_encode(['id' => 'op_123', 'execCode' => '0001', 'orderId' => '42', 'amount' => 1000]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');

        $this->lock->expects(self::never())->method('acquire');
        $this->paymentRepository->expects(self::never())->method('isTreated');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->paymentRepository->expects(self::never())->method('markTreated');
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->handler->treat($this->payment(42, 1000), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * Regression for the live incident on 2026-08-21 (order 000000074): the notifier fired a
     * webhook mid-3DS-challenge (execCode 0001) before the real, final one (execCode 0000). The
     * premature call must not consume isTreated()'s dedupe slot, or the later, correct
     * notification has nothing left to do — the payment ends up permanently stuck instead of paid.
     */
    public function testTreat_onPendingExecCodeFollowedByFinalExecCode_appliesOnlyTheFinalOutcome(): void
    {
        $pendingBody = \json_encode(['id' => 'op_123', 'execCode' => '0001', 'orderId' => '42', 'amount' => 1000]);
        $finalBody = \json_encode(['id' => 'op_123', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_123')->willReturn(false);

        $this->handler->treat($this->payment(42, 1000), $pendingBody, ['Authorization' => 'Bearer shared-secret']);

        $this->paymentRepository->expects(self::once())->method('save');
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_123');
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treat($this->payment(42, 1000), $finalBody, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onRealPlatformShapedNotification_stillParsesTheFourFieldsWebhookNotificationHelperNeeds(): void
    {
        // Captured from Datadog (staging notifier webhook attempts): the platform sends a much
        // richer, nested payload than the {id, execCode, orderId, amount} shape our own tests
        // otherwise use. WebhookNotificationHelper::parse() only reads those four top-level
        // fields and ignores everything else, so this locks in that the extra nesting (customer,
        // authentication, paymentMethod, account...) and sibling fields (paymentId, stan,
        // descriptor...) never break parsing.
        $body = \json_encode([
            'operationType' => 'PAYMENT',
            'customer' => ['id' => '130', 'email' => 'test-client@example.com'],
            'authentication' => ['status' => 'Y', 'globalStatus' => 'OK', 'mode' => 'FRICTIONLESS', 'preference' => 'NO_PREF', 'version' => '2', 'enrolledCard' => 'Y'],
            'paymentMethod' => ['card' => ['bank' => 'EXAMPLE BANK', 'country' => 'GB', 'usage' => 'debit', 'code6x4' => '446421XXXXXX0000', 'type' => 'VISA', 'network' => 'VISA'], 'details' => ['validityDate' => '2030-12', 'selectedBrand' => 'VISA']],
            'account' => ['id' => 'PLUGINS_UHF_QA'],
            'additionalData' => 'Playful Paradise Cap',
            'currency' => 'EUR',
            'amount' => 7400,
            'descriptor' => 'PPG',
            'authorizationCode' => '452743',
            'bankResponse' => '00',
            'schemeTransactionId' => 'G8N6XKPB07CO5JT',
            'execCode' => '0000',
            'message' => 'Successful operation',
            'orderId' => '000000065',
            'stan' => '333446',
            'id' => 'e4d04233-a15d-4815-af91-698c3eb61c36',
            'paymentId' => 'b1dde7ce-d069-43dd-b49d-9f2f1cd9d671',
        ]);

        $this->configurationRepository->method('get')->with('payplug_webhook_authorization_header')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('e4d04233-a15d-4815-af91-698c3eb61c36')->willReturn(false);

        $this->paymentRepository->expects(self::once())->method('save');
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('e4d04233-a15d-4815-af91-698c3eb61c36');
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treat($this->payment(42, 7400, '000000065'), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_whenAlreadyTreated_isIdempotentAndDoesNotReapply(): void
    {
        $body = \json_encode(['id' => 'op_123', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_123')->willReturn(true);

        $this->paymentRepository->expects(self::never())->method('save');
        $this->orderStateMutator->expects(self::never())->method('apply');
        $this->lock->expects(self::once())->method('release')->with('payplug_upc_treat_op_123');

        $this->handler->treat($this->payment(42, 1000), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onInvalidSignature_throwsInvalidNotificationExceptionWithoutApplyingTheOutcome(): void
    {
        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');

        $this->paymentRepository->expects(self::never())->method('save');
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->expectException(InvalidNotificationException::class);

        $this->handler->treat($this->payment(), '{}', ['Authorization' => 'Bearer wrong-secret']);
    }

    public function testTreat_onOrderIdMismatch_logsAndSkipsWithoutApplyingTheOutcome(): void
    {
        // Now that no Authorization header is required (see WebhookNotificationHelper), this
        // orderId/amount cross-check is the only remaining protection against a notification
        // being applied to the wrong payment on the static, per-account IPN receiver.
        $body = \json_encode(['id' => 'op_123', 'execCode' => '0000', 'orderId' => 'some-other-order', 'amount' => 1000]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');

        $this->logger->expects(self::once())->method('error');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->paymentRepository->expects(self::never())->method('markTreated');
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->handler->treat($this->payment(42, 1000), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onAmountMismatch_logsAndSkipsWithoutApplyingTheOutcome(): void
    {
        $body = \json_encode(['id' => 'op_123', 'execCode' => '0000', 'orderId' => '42', 'amount' => 999]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');

        $this->logger->expects(self::once())->method('error');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->handler->treat($this->payment(42, 1000), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * A 3DS-challenge capture never gets an alias back synchronously — this handler, reached once
     * the challenge is validated, is the only place a 3DS payment's card ever gets saved. The
     * alias/card metadata is already in the operation body treat() is given: same
     * paymentMethod.{id, card, details} shape as the operation resource
     * CaptureHostedPaymentRequestHandler fetches separately for a frictionless payment.
     */
    public function testTreat_onPaidOutcomeWithSaveCardRequested_persistsANewCard(): void
    {
        $body = \json_encode([
            'id' => 'op_123',
            'execCode' => '0000',
            'orderId' => '42',
            'amount' => 1000,
            'paymentMethod' => [
                'id' => 'card_new_1',
                'card' => ['network' => 'VISA', 'code6x4' => '424242XXXXXX4242'],
                'details' => ['selectedBrand' => 'VISA', 'validityDate' => '2030-12'],
            ],
        ]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->willReturn(false);

        $method = $this->createMock(PaymentMethodInterface::class);
        $customer = $this->createMock(CustomerInterface::class);
        $payment = $this->payment(42, 1000, details: ['hosted_fields_save_card' => true], method: $method, customer: $customer);

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);

        self::assertSame('card_new_1', $card->getExternalId());
        self::assertSame('VISA', $card->getBrand());
        self::assertSame('4242', $card->getLast4());
        self::assertSame(12, $card->getExpirationMonth());
        self::assertSame(2030, $card->getExpirationYear());
    }

    public function testTreat_onPaidOutcomeWithSaveCardRequestedAndAliasInStoredId_persistsANewCard(): void
    {
        // Shape of a real staging webhook: the alias is in paymentMethod.storedId and there is no
        // paymentMethod.id. The card is masked and the ids are fixtures.
        $body = \json_encode([
            'operationType' => 'PAYMENT',
            'customer' => ['id' => '130', 'email' => 'test-client@example.com'],
            'authentication' => ['status' => 'Y', 'globalStatus' => 'OK', 'mode' => 'FRICTIONLESS', 'version' => '2'],
            'paymentMethod' => [
                'storedId' => 'card_new_1',
                'card' => ['network' => 'VISA', 'type' => 'VISA', 'code6x4' => '446421XXXXXX0000'],
                'details' => ['fullName' => 'John Doe', 'validityDate' => '2030-12', 'selectedBrand' => 'VISA'],
            ],
            'account' => ['id' => 'PLUGINS_UHF_QA'],
            'currency' => 'EUR',
            'amount' => 1000,
            'execCode' => '0000',
            'message' => 'Successful operation',
            'orderId' => '42',
            'id' => 'op_715ac841',
        ]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->willReturn(false);

        $method = $this->createMock(PaymentMethodInterface::class);
        $customer = $this->createMock(CustomerInterface::class);
        $payment = $this->payment(42, 1000, '42', ['hosted_fields_save_card' => true], $method, $customer);

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);
        $this->logger->expects(self::never())->method('error');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);

        self::assertSame('card_new_1', $card->getExternalId());
        self::assertSame('VISA', $card->getBrand());
        self::assertSame('0000', $card->getLast4());
        self::assertSame(12, $card->getExpirationMonth());
        self::assertSame(2030, $card->getExpirationYear());
    }

    public function testTreat_onPaidOutcomeWithoutSaveCardRequested_doesNotPersistACard(): void
    {
        $body = \json_encode([
            'id' => 'op_123',
            'execCode' => '0000',
            'orderId' => '42',
            'amount' => 1000,
            'paymentMethod' => ['id' => 'card_new_1', 'card' => ['network' => 'VISA', 'code6x4' => '424242XXXXXX4242']],
        ]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->willReturn(false);

        $payment = $this->payment(42, 1000, details: ['hosted_fields_save_card' => false]);

        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onPaidOutcomeWithSaveCardRequestedButNoAliasInPayload_logsAndDoesNotPersistACard(): void
    {
        $body = \json_encode([
            'id' => 'op_123',
            'execCode' => '0000',
            'orderId' => '42',
            'amount' => 1000,
            // No paymentMethod.id — e.g. this operation never involved an alias at all.
            'paymentMethod' => ['card' => ['network' => 'VISA', 'code6x4' => '424242XXXXXX4242']],
        ]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->willReturn(false);

        $method = $this->createMock(PaymentMethodInterface::class);
        $customer = $this->createMock(CustomerInterface::class);
        $payment = $this->payment(42, 1000, details: ['hosted_fields_save_card' => true], method: $method, customer: $customer);

        $this->logger->expects(self::once())->method('error')
            ->with(self::stringContains('no alias id'), self::anything());
        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onNonPaidOutcome_doesNotAttemptToPersistACard(): void
    {
        // execCode "9999" maps to PaymentOutcome::FAILED (not PAID, not the 0001 pending case
        // already covered elsewhere) — the card-save branch must not even be attempted.
        $body = \json_encode([
            'id' => 'op_123',
            'execCode' => '9999',
            'orderId' => '42',
            'amount' => 1000,
            'paymentMethod' => ['id' => 'card_new_1', 'card' => ['network' => 'VISA', 'code6x4' => '424242XXXXXX4242']],
        ]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->willReturn(false);

        $payment = $this->payment(42, 1000, details: ['hosted_fields_save_card' => true]);

        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onPaidOutcomeWithSaveCardRequestedAndCardAlreadySaved_doesNotPersistADuplicate(): void
    {
        $body = \json_encode([
            'id' => 'op_123',
            'execCode' => '0000',
            'orderId' => '42',
            'amount' => 1000,
            'paymentMethod' => ['id' => 'card_existing_1', 'card' => ['network' => 'VISA', 'code6x4' => '424242XXXXXX4242']],
        ]);

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->willReturn(false);

        $method = $this->createMock(PaymentMethodInterface::class);
        $customer = $this->createMock(CustomerInterface::class);
        $payment = $this->payment(42, 1000, details: ['hosted_fields_save_card' => true], method: $method, customer: $customer);

        $this->payplugCardRepository->method('findOneBy')->with(['externalId' => 'card_existing_1', 'isLive' => false])->willReturn(new Card());
        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * When the notification's operation id matches one recorded under $details['refunds']
     * (RefundPaymentProcessor stores it there for both full and partial UHF refunds), this is a
     * refund confirmation, not the payment's own outcome — ExecCodeMapper's "0000" => PAID mapping
     * would otherwise misreport a successful refund as the payment being paid. The amount check
     * must use the refund's own recorded amount (500), not the payment's full amount (1000).
     * RefundPaymentProcessor already created the refund: nothing is left to apply to the payment.
     */
    public function testTreat_onAPartialRefundConfirmation_onlyTracksItAsRefundedWithoutTouchingThePaymentState(): void
    {
        $body = \json_encode(['id' => 'op_refund_1', 'execCode' => '0000', 'orderId' => '42', 'amount' => 500]);
        $details = ['refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => 500]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_refund_1')->willReturn(false);
        $this->expectOnlyTrackedAsRefunded('op_refund_1');

        $this->handler->treat($this->payment(42, 1000, null, $details), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * A refund confirmation is matched against its OWN recorded amount (500), not the payment's
     * full amount (1000) — the pre-fix behavior (comparing against the payment's full amount)
     * would reject every partial-refund confirmation, which is exactly the bug this feature fixes.
     */
    public function testTreat_onRefundNotificationAmountMismatch_logsAndSkipsWithoutApplyingTheOutcome(): void
    {
        $body = \json_encode(['id' => 'op_refund_1', 'execCode' => '0000', 'orderId' => '42', 'amount' => 400]);
        $details = ['refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => 500]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');

        $this->logger->expects(self::once())->method('error');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->handler->treat($this->payment(42, 1000, null, $details), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * A full UHF refund records its operation id with internal_id: null (RefundPaymentProcessor::
     * processHostedFields() has no Sylius $refundId to attach) — still resolvable and REFUNDED.
     */
    public function testTreat_onAFullRefundConfirmation_onlyTracksItAsRefundedWithoutTouchingThePaymentState(): void
    {
        $body = \json_encode(['id' => 'op_refund_full', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000]);
        $details = ['refunds' => [['internal_id' => null, 'id' => 'op_refund_full', 'amount' => 1000]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_refund_full')->willReturn(false);
        $this->expectOnlyTrackedAsRefunded('op_refund_full');

        $this->handler->treat($this->payment(42, 1000, null, $details), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * RefundPaymentProcessor's createRefund() call can return a 2xx response with no operationIds
     * (logged as an error there) — the refund entry it records then has id: null, so this
     * confirmation's own operationId ("op_refund_unresolved") can never match it by id. Falling
     * back to the unresolved entry's own recorded amount (500) is what still lets this be
     * classified as REFUNDED instead of being dropped or misapplied as a plain payment
     * confirmation.
     */
    public function testTreat_onNotificationForARefundWithNoCapturedOperationId_fallsBackToTheUnresolvedRefundEntry(): void
    {
        $body = \json_encode(['id' => 'op_refund_unresolved', 'execCode' => '0000', 'orderId' => '42', 'amount' => 500]);
        $details = ['refunds' => [['internal_id' => 77, 'id' => null, 'amount' => 500]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_refund_unresolved')->willReturn(false);
        $this->expectOnlyTrackedAsRefunded('op_refund_unresolved');

        $this->handler->treat($this->payment(42, 1000, null, $details), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * The refund's own execCode indicates failure (anything other than "0000") — the outcome
     * must never be forced to REFUNDED (money never moved), nor passed through as-is to the
     * Payment's own state machine: PaymentOutcome::FAILED maps to TRANSITION_FAIL (see
     * SyliusOrderStateMutator), which means "this PAYMENT failed," not "this refund attempt
     * failed" — the underlying payment already succeeded, only the refund didn't. Only logging +
     * idempotency tracking happen; orderStateMutator must never be called. The matched refund
     * entry is also flagged 'failed' => true on the Payment itself — see
     * RefundPaymentProcessor::sumRecordedRefunds(), which relies on this flag to exclude money
     * that was accepted synchronously but never actually moved from a later full refund's
     * remaining-balance calculation.
     */
    public function testTreat_onRefundNotificationWithFailureExecCode_neverTouchesThePaymentStateButStillMarksTreated(): void
    {
        $body = \json_encode(['id' => 'op_refund_1', 'execCode' => '9999', 'orderId' => '42', 'amount' => 500]);
        $details = ['refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => 500]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_refund_1')->willReturn(false);

        $payment = $this->payment(42, 1000, null, $details);
        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static function (array $details): bool {
                return [[
                    'internal_id' => 77,
                    'id' => 'op_refund_1',
                    'amount' => 500,
                    'failed' => true,
                ]] === $details['refunds'];
            },
        ));

        $this->paymentRepository->expects(self::once())->method('save');
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_refund_1');
        $this->orderStateMutator->expects(self::never())->method('apply');
        $this->logger->expects(self::once())->method('error');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * The 'failed' flag write goes through RefundDetailsLockKey — the same lock key
     * RefundPaymentProcessor::processHostedFields()/processHostedFieldsWithAmount() acquire
     * around their own (network-call-spanning) read-modify-write of this same
     * $details['refunds'] array — not the per-operation 'payplug_upc_treat_' lock applyLocked()
     * uses afterwards. Both locks are acquired/released here: the refund-details one first
     * (guarding the setDetails() write below), the treat one second (guarding
     * isTreated()/markTreated()/save()).
     */
    public function testTreat_onRefundNotificationWithFailureExecCode_acquiresTheSharedRefundDetailsLockKeyBeforeWritingTheFailedFlag(): void
    {
        $body = \json_encode(['id' => 'op_refund_1', 'execCode' => '9999', 'orderId' => '42', 'amount' => 500]);
        $details = ['refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => 500]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_refund_1')->willReturn(false);

        $acquiredKeys = [];
        $this->lock = $this->createMock(ILock::class);
        $this->lock->method('acquire')->willReturnCallback(static function (string $key, int $ttl) use (&$acquiredKeys): bool {
            $acquiredKeys[] = [$key, $ttl];

            return true;
        });
        $this->handler = $this->createHandler();

        $this->handler->treat($this->payment(42, 1000, null, $details), $body, ['Authorization' => 'Bearer shared-secret']);

        self::assertSame(
            [['payplug_upc_refund_details_42', 30], ['payplug_upc_treat_op_refund_1', 30]],
            $acquiredKeys,
        );
    }

    /**
     * A refund creation (RefundPaymentProcessor::processHostedFields()/
     * processHostedFieldsWithAmount()) is in progress for this payment right now, holding
     * RefundDetailsLockKey. The notification must NOT be marked treated in that case — returning
     * without ever calling applyLocked() leaves isTreated()/markTreated() untouched, so a later
     * redelivery of the same notification gets a fresh chance to record the 'failed' flag once
     * that refund creation has released the lock — instead of the flag being silently lost forever
     * because this delivery was marked treated without ever recording it.
     */
    public function testTreat_onRefundNotificationWithFailureExecCode_whenRefundDetailsLockCannotBeAcquired_doesNotMarkTreated(): void
    {
        $body = \json_encode(['id' => 'op_refund_1', 'execCode' => '9999', 'orderId' => '42', 'amount' => 500]);
        $details = ['refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => 500]]];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');

        $this->lock = $this->createMock(ILock::class);
        $this->lock->method('acquire')->willReturnCallback(
            static fn (string $key): bool => 'payplug_upc_refund_details_42' !== $key,
        );
        $this->handler = $this->createHandler();

        $payment = $this->payment(42, 1000, null, $details);
        $payment->expects(self::never())->method('setDetails');
        $this->paymentRepository->expects(self::never())->method('isTreated');
        $this->paymentRepository->expects(self::never())->method('save');
        $this->paymentRepository->expects(self::never())->method('markTreated');
        $this->orderStateMutator->expects(self::never())->method('apply');
        // Once for the "non-success outcome" log, once for the lock-contention log.
        $this->logger->expects(self::exactly(2))->method('error');

        $this->handler->treat($payment, $body, ['Authorization' => 'Bearer shared-secret']);
    }

    /**
     * A delayed/redelivered copy of the ORIGINAL payment-creation notification must never be
     * misclassified as a refund confirmation just because this payment also has an unresolved
     * (id: null) refund entry sitting in $details['refunds'] — the known payment-creation
     * operation id (hosted_fields_operation_id) excludes it from the unresolved-entry fallback.
     */
    public function testTreat_onRedeliveredPaymentNotification_isNotMisclassifiedAsTheUnresolvedRefund(): void
    {
        $body = \json_encode(['id' => 'op_payment_1', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000]);
        $details = [
            'hosted_fields_operation_id' => 'op_payment_1',
            'refunds' => [['internal_id' => 77, 'id' => null, 'amount' => 500]],
        ];

        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->method('isTreated')->with('op_payment_1')->willReturn(false);

        $this->paymentRepository->expects(self::once())->method('save');
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_payment_1');
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treat($this->payment(42, 1000, null, $details), $body, ['Authorization' => 'Bearer shared-secret']);
    }

    public function testTreat_onADeferredCapturePaymentsOwnConfirmation_appliesAuthorizedNotPaid(): void
    {
        $body = \json_encode(['id' => 'op_auth', 'execCode' => '0000', 'orderId' => '42', 'amount' => 1000, 'maxCaptureDate' => '2026-10-01T12:00:00+00:00']);
        $payment = $this->payment(42, 1000, null, [
            'hosted_fields_operation_id' => 'op_auth',
            AuthorizationDetails::DEFERRED => true,
            AuthorizationDetails::AUTHORIZED_AMOUNT => 1000,
        ]);

        $this->paymentRepository->method('isTreated')->willReturn(false);
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::AUTHORIZED);
        // A 3DS authorization only learns its capture deadline here.
        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => '2026-10-01T12:00:00+00:00' === $details[AuthorizationDetails::MAX_CAPTURE_DATE],
        ));

        $this->handler->treat($payment, (string) $body, []);
    }

    public function testTreat_onACaptureConfirmation_onlyTracksItWithoutTouchingThePaymentState(): void
    {
        $body = \json_encode(['id' => 'op_c1', 'execCode' => '0000', 'orderId' => '42', 'amount' => 300]);
        $payment = $this->payment(42, 1000, null, [
            AuthorizationDetails::DEFERRED => true,
            AuthorizationDetails::AUTHORIZED_AMOUNT => 1000,
            AuthorizationDetails::CAPTURES => [['id' => 'op_c1', 'amount' => 300]],
        ]);

        $this->paymentRepository->method('isTreated')->willReturn(false);
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_c1');
        // Its "0000" must never reach the payment as PAID: the capture's effect was already
        // applied synchronously, and a partial capture leaves the payment authorized.
        $this->orderStateMutator->expects(self::never())->method('apply');
        $payment->expects(self::never())->method('setDetails');

        $this->handler->treat($payment, (string) $body, []);
    }

    public function testTreat_onAFailedCaptureConfirmation_flagsTheCaptureFailedAndAlertsTheMerchant(): void
    {
        $body = \json_encode(['id' => 'op_c1', 'execCode' => '4001', 'orderId' => '42', 'amount' => 300]);
        $payment = $this->payment(42, 1000, null, [
            AuthorizationDetails::DEFERRED => true,
            AuthorizationDetails::AUTHORIZED_AMOUNT => 1000,
            AuthorizationDetails::CAPTURES => [['id' => 'op_c1', 'amount' => 300]],
        ]);

        $this->paymentRepository->method('isTreated')->willReturn(false);
        $this->orderStateMutator->expects(self::never())->method('apply');
        $this->logger->expects(self::once())->method('critical');
        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => true === $details[AuthorizationDetails::CAPTURES][0]['failed'],
        ));

        $this->handler->treat($payment, (string) $body, []);
    }

    public function testTreatReceivedNotification_readsTheStoredOperationIdNotTheNotificationOne(): void
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        $payment = $this->payment(details: ['hosted_fields_payment_id' => 'pay_1', 'hosted_fields_operation_id' => 'op_1'], method: $method);

        $this->operationStatusFetcher->expects(self::once())->method('getOperation')
            ->with('op_1', $method)
            ->willReturn(['status' => 200, 'body' => self::operation('op_1', '0000')]);
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_1');

        $this->handler->treatReceivedNotification($payment, self::operation('pay_1', '4001'), []);
    }

    public function testTreatReceivedNotification_whenTheReadFails_appliesNothingAndThrows(): void
    {
        $this->operationStatusFetcher->method('getOperation')->willThrowException(new ApiException('timeout'));
        $this->expectNothingApplied();

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('timeout');

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), []);
    }

    public function testTreatReceivedNotification_whenTheReadBodyIsUnusable_appliesNothingAndThrowsAnApiException(): void
    {
        $this->operationReadBackIs('{}');
        $this->expectNothingApplied();

        $this->expectException(ApiException::class);

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), []);
    }

    /** @return iterable<string, array{mixed[]}> */
    public static function detailsWithoutAnOperationId(): iterable
    {
        yield 'missing' => [['hosted_fields_payment_id' => 'pay_1']];
        yield 'empty' => [['hosted_fields_payment_id' => 'pay_1', 'hosted_fields_operation_id' => '']];
    }

    /**
     * @dataProvider detailsWithoutAnOperationId
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_withoutAStoredOperationId_logsAndAppliesNothing(array $details): void
    {
        $this->operationStatusFetcher->expects(self::never())->method('getOperation');
        $this->expectNothingApplied();
        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::once())->method('critical')->with(self::anything(), ['sylius_payment_id' => 42]);

        $this->handler->treatReceivedNotification($this->payment(details: $details), self::operation('pay_1', '0000'), []);
    }

    public function testTreatReceivedNotification_whenTheReadIsStillPending_leavesTheOperationUntreated(): void
    {
        $this->operationReadBackIs(self::operation('op_1', '0001'));
        $this->expectNothingApplied();

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), []);
    }

    public function testTreatReceivedNotification_whenTheReadDoesNotMatchThePayment_logsAndAppliesNothing(): void
    {
        $this->operationReadBackIs(self::operation('op_1', '0000', 999));
        $this->expectNothingApplied();
        $this->logger->expects(self::once())->method('error');

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), []);
    }

    public function testTreatReceivedNotification_whenTheOperationIsTreatedDuringTheRead_doesNotReapply(): void
    {
        $this->operationReadBackIs(self::operation('op_1', '0000'));
        $this->paymentRepository->expects(self::exactly(2))->method('isTreated')->with('op_1')->willReturnOnConsecutiveCalls(false, true);
        $this->expectNothingApplied();

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), []);
    }

    /** @return iterable<string, array{string, mixed[], string, string}> */
    public static function operationConfirmations(): iterable
    {
        $authorization = [AuthorizationDetails::DEFERRED => true, AuthorizationDetails::AUTHORIZED_AMOUNT => 1000];

        yield 'refund' => ['op_refund_1', ['refunds' => [['internal_id' => 77, 'id' => 'op_refund_1', 'amount' => 500]]], 'refunds', PaymentOutcome::REFUNDED];
        yield 'capture' => ['op_c1', [...$authorization, AuthorizationDetails::CAPTURES => [['id' => 'op_c1', 'amount' => 500]]], AuthorizationDetails::CAPTURES, PaymentOutcome::PAID];
        yield 'cancellation' => ['op_x1', [...$authorization, AuthorizationDetails::CANCELLATIONS => [['id' => 'op_x1', 'amount' => 500]]], AuthorizationDetails::CANCELLATIONS, PaymentOutcome::PAID];
    }

    /** @return iterable<string, array{string, mixed[]}> */
    public static function operationsToRead(): iterable
    {
        yield 'payment' => ['op_1', []];

        foreach (self::operationConfirmations() as $name => [$operationId, $details]) {
            yield $name => [$operationId, $details];
        }
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_onAnOperationConfirmation_appliesTheOperationReadBackNotTheReceivedBody(
        string $operationId,
        array $details,
        string $detailsKey,
        string $trackedOutcome,
    ): void {
        $payment = $this->paymentWithStoredOperation($details);

        $this->operationStatusFetcher->expects(self::once())->method('getOperation')
            ->with($operationId, $payment->getMethod())
            ->willReturn(['status' => 200, 'body' => self::operation($operationId, '0000', 500)]);
        $payment->expects(self::never())->method('setDetails');
        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::never())->method('critical');
        $this->expectOnlyTracked($operationId, $trackedOutcome);

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '4001', 500), []);
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenTheConfirmedOperationIsReadBackAsFailed_flagsItFailed(
        string $operationId,
        array $details,
        string $detailsKey,
    ): void {
        $payment = $this->paymentWithStoredOperation($details);

        $this->operationReadBackIs(self::operation($operationId, '4001', 500));
        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => true === $details[$detailsKey][0]['failed'],
        ));
        $this->expectOnlyTracked($operationId, PaymentOutcome::FAILED);

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '0000', 500), []);
    }

    /**
     * @dataProvider operationsToRead
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenAnOperationCannotBeRead_appliesNothingAndNamesItInTheException(
        string $operationId,
        array $details,
    ): void {
        $payment = $this->paymentWithStoredOperation($details);
        $failure = new ApiException('timeout', 504);

        $this->operationStatusFetcher->expects(self::once())->method('getOperation')->willThrowException($failure);
        $this->expectNothingApplied();
        $payment->expects(self::never())->method('setDetails');

        try {
            $this->handler->treatReceivedNotification($payment, self::operation($operationId, '0000', 500), []);
            self::fail('An ApiException was expected.');
        } catch (ApiException $exception) {
            self::assertStringContainsString(\sprintf('"%s"', $operationId), $exception->getMessage());
            self::assertSame(504, $exception->getCode());
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenTheConfirmedOperationReadBackIsUnusable_appliesNothingAndThrowsAnApiException(
        string $operationId,
        array $details,
    ): void {
        $payment = $this->paymentWithStoredOperation($details);

        $this->operationReadBackIs('{}');
        $this->expectNothingApplied();
        $payment->expects(self::never())->method('setDetails');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage($operationId);

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '0000', 500), []);
    }

    /**
     * @dataProvider operationsToRead
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenTheOperationIsAlreadyTreated_doesNotReadTheApi(
        string $operationId,
        array $details,
    ): void {
        $payment = $this->paymentWithStoredOperation($details);

        $this->paymentRepository->method('isTreated')->with($operationId)->willReturn(true);
        $this->operationStatusFetcher->expects(self::never())->method('getOperation');
        $this->expectNothingApplied();
        $payment->expects(self::never())->method('setDetails');

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '4001', 500), []);
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenAConfirmationReadsBackAnotherOperation_appliesNothingAndThrowsAnApiException(
        string $operationId,
        array $details,
    ): void {
        $payment = $this->paymentWithStoredOperation($details);

        $this->operationReadBackIs(self::operation('op_other', '0000'));
        $this->expectNothingApplied();
        $payment->expects(self::never())->method('setDetails');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage($operationId);

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '0000', 500), []);
    }

    public function testTreatReceivedNotification_onThePaymentOwnOperation_doesNotCompareTheIdReadBack(): void
    {
        $this->operationReadBackIs(self::operation('pay_1', '0000'));
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), []);
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenFlaggingAFailure_keepsWhatWasRecordedSinceThePaymentWasLoaded(
        string $operationId,
        array $details,
        string $detailsKey,
    ): void {
        $payment = $this->storedPayment($details);
        $recordedSince = ['internal_id' => 78, 'id' => 'op_since', 'amount' => 200];
        $this->entityManager->expects(self::once())->method('refresh')->with($payment)->willReturnCallback(
            static fn () => $payment->setDetails([...$payment->getDetails(), $detailsKey => [...$details[$detailsKey], $recordedSince]]),
        );
        $this->entityManager->expects(self::once())->method('flush');
        $this->operationReadBackIs(self::operation($operationId, '4001', 500));
        $this->expectOnlyTracked($operationId, PaymentOutcome::FAILED);

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '4001', 500), []);

        self::assertSame(
            [[...$details[$detailsKey][0], 'failed' => true], $recordedSince],
            $payment->getDetails()[$detailsKey],
        );
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenTheDetailsLockIsHeld_leavesTheFailureUntreated(
        string $operationId,
        array $details,
    ): void {
        $lock = $this->createMock(ILock::class);
        $lock->method('acquire')->willReturnCallback(static fn (string $key): bool => \str_starts_with($key, 'payplug_upc_treat_'));
        $this->lock = $lock;
        $this->handler = $this->createHandler();
        $payment = $this->storedPayment($details);
        $detailsBefore = $payment->getDetails();
        $this->operationReadBackIs(self::operation($operationId, '4001', 500));
        $this->entityManager->expects(self::never())->method('refresh');
        $this->entityManager->expects(self::never())->method('flush');
        $this->expectNothingApplied();

        $this->handler->treatReceivedNotification($payment, self::operation($operationId, '4001', 500), []);

        self::assertSame($detailsBefore, $payment->getDetails());
    }

    /**
     * @dataProvider operationConfirmations
     *
     * @param mixed[] $details
     */
    public function testTreatReceivedNotification_whenTheFailureFlagCannotBeSaved_leavesTheOperationUntreated(
        string $operationId,
        array $details,
    ): void {
        $this->operationReadBackIs(self::operation($operationId, '4001', 500));
        $this->entityManager->method('flush')->willThrowException(new \RuntimeException('database unavailable'));
        $this->lock->expects(self::once())->method('release');
        $this->expectNothingApplied();

        $this->expectExceptionMessage('database unavailable');

        $this->handler->treatReceivedNotification($this->storedPayment($details), self::operation($operationId, '4001', 500), []);
    }

    public function testTreatReceivedNotification_onThePaymentIdWithAnUnresolvedRefund_readsTheStoredOperation(): void
    {
        $payment = $this->paymentWithStoredOperation([
            'hosted_fields_payment_id' => 'pay_1',
            'refunds' => [['internal_id' => 77, 'id' => null, 'amount' => 500]],
        ]);

        $this->operationStatusFetcher->expects(self::once())->method('getOperation')
            ->with('op_1', $payment->getMethod())
            ->willReturn(['status' => 200, 'body' => self::operation('op_1', '0000')]);
        $payment->expects(self::never())->method('setDetails');
        $this->paymentRepository->expects(self::once())->method('markTreated')->with('op_1');
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treatReceivedNotification($payment, self::operation('pay_1', '0000'), []);
    }

    public function testTreatReceivedNotification_savesTheCardOfTheOperationReadBack(): void
    {
        $payment = $this->payment(
            details: ['hosted_fields_operation_id' => 'op_1', 'hosted_fields_save_card' => true],
            customer: $this->createMock(CustomerInterface::class),
            orderNumber: '42',
        );
        $this->operationReadBackIs(self::operation('op_1', '0000', extra: ['paymentMethod' => ['storedId' => 'card_read']]));

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);

        $this->handler->treatReceivedNotification(
            $payment,
            self::operation('op_1', '0000', extra: ['paymentMethod' => ['storedId' => 'card_received']]),
            [],
        );

        self::assertSame('card_read', $card->getExternalId());
    }

    public function testTreatReceivedNotification_onADeferredPayment_takesTheCaptureDeadlineFromTheOperationReadBack(): void
    {
        $payment = $this->paymentWithStoredOperation([
            AuthorizationDetails::DEFERRED => true,
            AuthorizationDetails::AUTHORIZED_AMOUNT => 1000,
        ]);
        $this->operationReadBackIs(self::operation('op_1', '0000', extra: ['maxCaptureDate' => '2026-10-01T12:00:00+00:00']));

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::AUTHORIZED);
        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => '2026-10-01T12:00:00+00:00' === $details[AuthorizationDetails::MAX_CAPTURE_DATE],
        ));

        $this->handler->treatReceivedNotification(
            $payment,
            self::operation('op_1', '0000', extra: ['maxCaptureDate' => '2099-01-01T00:00:00+00:00']),
            [],
        );
    }

    public function testTreatReceivedNotification_whenTheReceivedHeadersDoNotMatchTheSecret_throwsWithoutReadingTheApi(): void
    {
        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->paymentRepository->expects(self::never())->method('isTreated');
        $this->operationStatusFetcher->expects(self::never())->method('getOperation');
        $this->expectNothingApplied();

        $this->expectException(InvalidNotificationException::class);

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), ['Authorization' => 'Bearer other']);
    }

    public function testTreatReceivedNotification_whenTheReceivedHeadersMatchTheSecret_appliesTheOperationReadBack(): void
    {
        $this->configurationRepository->method('get')->willReturn('Bearer shared-secret');
        $this->operationReadBackIs(self::operation('op_1', '0000'));
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->treatReceivedNotification($this->paymentWithStoredOperation(), self::operation('op_1', '0000'), ['Authorization' => 'Bearer shared-secret']);
    }

    /** @param mixed[] $details */
    private function storedPayment(array $details): Payment
    {
        $order = new Order();
        $order->setNumber('42');

        $payment = new Payment();
        $payment->setOrder($order);
        (new \ReflectionProperty(BasePayment::class, 'id'))->setValue($payment, 42);
        $payment->setMethod($this->createMock(PaymentMethodInterface::class));
        $payment->setAmount(1000);
        $payment->setDetails(['hosted_fields_operation_id' => 'op_1', ...$details]);

        return $payment;
    }

    /** @param mixed[] $details */
    private function paymentWithStoredOperation(array $details = []): PaymentInterface&MockObject
    {
        return $this->payment(details: ['hosted_fields_operation_id' => 'op_1', ...$details]);
    }

    private function operationReadBackIs(string $body): void
    {
        $this->operationStatusFetcher->expects(self::once())->method('getOperation')->willReturn(['status' => 200, 'body' => $body]);
    }

    private function expectNothingApplied(): void
    {
        $this->paymentRepository->expects(self::never())->method('save');
        $this->paymentRepository->expects(self::never())->method('markTreated');
        $this->orderStateMutator->expects(self::never())->method('apply');
    }

    private function expectOnlyTrackedAsRefunded(string $operationId): void
    {
        $this->expectOnlyTracked($operationId, PaymentOutcome::REFUNDED);
    }

    private function expectOnlyTracked(string $operationId, string $outcome): void
    {
        $this->paymentRepository->expects(self::once())->method('save')->with(self::callback(
            static fn (OperationData $operationData): bool => $operationId === $operationData->operationId &&
                $outcome === $operationData->outcome,
        ));
        $this->paymentRepository->expects(self::once())->method('markTreated')->with($operationId);
        $this->orderStateMutator->expects(self::never())->method('apply');
    }

    /** @param mixed[] $extra */
    private static function operation(string $id, string $execCode, int $amount = 1000, array $extra = []): string
    {
        return (string) \json_encode(['id' => $id, 'execCode' => $execCode, 'orderId' => '42', 'amount' => $amount, ...$extra]);
    }
}
