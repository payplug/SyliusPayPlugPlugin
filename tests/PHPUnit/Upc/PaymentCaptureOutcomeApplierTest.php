<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Upc;

use PayPlug\SyliusPayPlugPlugin\Command\PaymentCaptureFlow;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentCaptureOutcomeApplier;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Output\PaymentOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PaymentCaptureOutcomeApplierTest extends TestCase
{
    private const SHOPPER_ERROR_FLASH_KEY = 'payplug_sylius_payplug_plugin.error.transaction_failed';

    private LoggerInterface&MockObject $logger;

    private StateMachineInterface&MockObject $stateMachine;

    private IOrderStateMutator&MockObject $orderStateMutator;

    private RequestStack $requestStack;

    private Session $session;

    private PaymentCaptureOutcomeApplier $applier;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->orderStateMutator = $this->createMock(IOrderStateMutator::class);

        // A real Session/FlashBag rather than a mock: the assertions below are about what the
        // shopper actually ends up seeing, which is the flash bag's contents.
        $this->session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($this->session);
        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);

        $this->applier = $this->createApplier($this->requestStack);
    }

    private function createApplier(RequestStack $requestStack, ?Security $security = null): PaymentCaptureOutcomeApplier
    {
        return new PaymentCaptureOutcomeApplier(
            $this->logger,
            $this->stateMachine,
            $this->orderStateMutator,
            new CheckoutSessionReader($requestStack, $security),
        );
    }

    public function testFailPaymentRequest_tellsTheShopperTheTransactionDidNotGoThrough(): void
    {
        $this->applier->failPaymentRequest(
            $this->createMock(PaymentRequestInterface::class),
            $this->createMock(PaymentInterface::class),
            new \LogicException('boom'),
            PaymentCaptureFlow::Alias,
        );

        self::assertSame(
            [self::SHOPPER_ERROR_FLASH_KEY],
            $this->session->getFlashBag()->get('error'),
        );
    }

    public function testFailPaymentRequest_neverLeaksTheExceptionMessageToTheShopper(): void
    {
        // Real example from a UPC 403: the raw message names internal infrastructure and the
        // account's configuration, so it must stay in the log and out of the flash bag.
        $leaky = 'The IP address "10.204.92.13" is not allowed to access this account.';

        $this->applier->failPaymentRequest(
            $this->createMock(PaymentRequestInterface::class),
            $this->createMock(PaymentInterface::class),
            new \RuntimeException($leaky),
            PaymentCaptureFlow::Alias,
        );

        self::assertSame([self::SHOPPER_ERROR_FLASH_KEY], $this->session->getFlashBag()->get('error'));
    }

    public function testFailPaymentRequest_withoutASession_stillFailsThePaymentRequest(): void
    {
        // Reachable from the CLI (UpdatePaymentStateCommand) and from worker contexts, where
        // Request::getSession() would throw — a failed payment must not become a 500 because
        // there was nowhere to put a flash message.
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);

        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->createApplier($requestStack)->failPaymentRequest(
            $paymentRequest,
            $this->createMock(PaymentInterface::class),
            new \LogicException('boom'),
            PaymentCaptureFlow::Alias,
        );
    }

    public function testFailPaymentRequest_withNoRequestAtAll_stillFailsThePaymentRequest(): void
    {
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);

        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->createApplier(new RequestStack())->failPaymentRequest(
            $paymentRequest,
            $this->createMock(PaymentInterface::class),
            new \LogicException('boom'),
            PaymentCaptureFlow::Alias,
        );
    }

    /**
     * @dataProvider statelessRequests
     */
    public function testFailPaymentRequest_onAStatelessRequest_touchesNoSessionAndStillFailsThePaymentRequest(
        bool $statelessAttribute,
        bool $statelessFirewall,
    ): void {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage(), usageReporter: static function (): void {
            throw new \LogicException('Session used on a stateless request.');
        }));
        $request->attributes->set('_stateless', $statelessAttribute);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('api_shop', 'user_checker', stateless: $statelessFirewall));
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);

        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->createApplier($requestStack, $security)->failPaymentRequest(
            $paymentRequest,
            $this->createMock(PaymentInterface::class),
            InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE, 'payload.payplug_card_choice'),
            PaymentCaptureFlow::Alias,
        );
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool}>
     */
    public static function statelessRequests(): iterable
    {
        yield 'stateless firewall (api_shop)' => [false, true];
        yield 'request declared stateless' => [true, false];
    }

    public function testFailPaymentRequest_logsSetsResponseDataAndAppliesFailTransition(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);

        $this->logger->expects(self::once())->method('error')
            ->with(self::stringContains('Hosted payment creation failed.'), self::anything());
        $paymentRequest->expects(self::once())->method('setResponseData')->with(['error' => 'boom']);
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->applier->failPaymentRequest($paymentRequest, $payment, new \LogicException('boom'), PaymentCaptureFlow::Hosted);
    }

    public function testFailPaymentRequest_withAnInvalidPayload_recordsTheCodesAndLogsAWarningOnly(): void
    {
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->expects(self::once())->method('setResponseData')->with([
            'error' => 'payload.card_requires_customer',
            'violations' => [['code' => 'payload.card_requires_customer', 'path' => 'payload.payplug_card_choice']],
        ]);
        $this->logger->expects(self::never())->method('error');
        $this->logger->expects(self::once())->method('warning')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => ['payload.card_requires_customer'] === $context['codes']),
        );
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->applier->failPaymentRequest(
            $paymentRequest,
            $this->createMock(PaymentInterface::class),
            InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER, 'payload.payplug_card_choice'),
            PaymentCaptureFlow::Alias,
        );
    }

    public function testApplyOutcome_withRedirectHtml_storesItAndNeverAppliesOrderStateMutator(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $output = new PaymentOutput(201, '{"id":"pay_1","execCode":"0001"}', null, '<form>3ds</form>', null);

        $paymentRequest->expects(self::once())->method('setResponseData')->with(['redirect_html' => '<form>3ds</form>']);
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->applier->applyOutcome($paymentRequest, $payment, $output);
    }

    public function testApplyOutcome_withRedirectUrl_storesItAndNeverAppliesOrderStateMutator(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $output = new PaymentOutput(201, '{"id":"pay_1"}', 'https://example.com/3ds', null, null);

        $paymentRequest->expects(self::once())->method('setResponseData')->with(['redirect_url' => 'https://example.com/3ds']);
        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->applier->applyOutcome($paymentRequest, $payment, $output);
    }

    public function testApplyOutcome_withDirectSuccessExecCode_appliesPaidOutcomeToOrderStateMutator(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $output = new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null);

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->applier->applyOutcome($paymentRequest, $payment, $output);
    }

    public function testApplyOutcome_withDirectSuccessOnADeferredCapturePayment_appliesAuthorizedNotPaid(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getDetails')->willReturn([AuthorizationDetails::DEFERRED => true]);
        $output = new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null);

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::AUTHORIZED);

        $this->applier->applyOutcome($this->createMock(PaymentRequestInterface::class), $payment, $output);
    }

    public function testApplyOutcome_withNoExecCodeInResponseBody_neverAppliesOrderStateMutator(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $output = new PaymentOutput(201, '{"id":"pay_1"}', null, null, null);

        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->applier->applyOutcome($paymentRequest, $payment, $output);
    }

    public function testWarnWhenPaymentIdMissing_withNoPaymentId_logsAWarningWithIdsOnly(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);

        $this->logger->expects(self::once())->method('warning')->with(
            '[PayPlug][UPC] Payment created but the response carried no payment id; it cannot be refunded from the back office until PayPlug returns a payment id.',
            self::callback(static fn (array $context): bool => [
                'sylius_payment_id' => 42,
                'flow' => 'Hosted',
                'hosted_fields_operation_id' => 'op_1',
            ] === $context),
        );

        $this->applier->warnWhenPaymentIdMissing($payment, PaymentCaptureFlow::Hosted, ['hosted_fields_operation_id' => 'op_1']);
    }

    public function testWarnWhenPaymentIdMissing_withNeitherId_logsANullOperationId(): void
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);

        $this->logger->expects(self::once())->method('warning')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => 'Alias' === $context['flow'] &&
                \array_key_exists('hosted_fields_operation_id', $context) &&
                null === $context['hosted_fields_operation_id']),
        );

        $this->applier->warnWhenPaymentIdMissing($payment, PaymentCaptureFlow::Alias, []);
    }

    public function testWarnWhenPaymentIdMissing_withAPaymentId_logsNothing(): void
    {
        $this->logger->expects(self::never())->method('warning');

        $this->applier->warnWhenPaymentIdMissing(
            $this->createMock(PaymentInterface::class),
            PaymentCaptureFlow::Alias,
            ['hosted_fields_payment_id' => 'pay_1', 'hosted_fields_operation_id' => 'op_1'],
        );
    }
}
