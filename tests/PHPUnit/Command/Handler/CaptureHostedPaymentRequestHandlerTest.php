<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Card\CardInserterInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\CaptureHostedPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\Resolver\LockedPaymentRequestResolver;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\OrderAddressDtoCreator;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentCaptureContextBuilder;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentCaptureOutcomeApplier;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\UnifiedApiPaymentCreatorInterface;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProvider;
use PayplugUnifiedCore\Contracts\IOrderStateMutator;
use PayplugUnifiedCore\DataValues\PaymentOutcome;
use PayplugUnifiedCore\Dto\HostedFieldDto;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Exceptions\InvalidHostedFieldException;
use PayplugUnifiedCore\Output\PaymentOutput;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Bundle\PaymentBundle\Checker\FinalizedPaymentRequestCheckerInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface as BasePaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Resource\Factory\FactoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class CaptureHostedPaymentRequestHandlerTest extends TestCase
{
    private PaymentRequestProviderInterface&MockObject $paymentRequestProvider;

    private FinalizedPaymentRequestCheckerInterface&MockObject $finalizedChecker;

    private EntityManagerInterface&MockObject $entityManager;

    private StateMachineInterface&MockObject $stateMachine;

    private UnifiedApiPaymentCreatorInterface&MockObject $unifiedApiPaymentCreator;

    private OperationStatusFetcherInterface&MockObject $operationStatusFetcher;

    private UrlProviderInterface&MockObject $afterPayUrlProvider;

    private UrlGeneratorInterface&MockObject $urlGenerator;

    private LoggerInterface&MockObject $logger;

    private RequestStack&MockObject $requestStack;

    private IOrderStateMutator&MockObject $orderStateMutator;

    private FactoryInterface&MockObject $payplugCardFactory;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private CardInserterInterface&MockObject $cardInserter;

    private CaptureHostedPaymentRequestHandler $handler;

    /** @var array<string, mixed>|null */
    private ?array $storedDetails = null;

    protected function setUp(): void
    {
        $this->paymentRequestProvider = $this->createMock(PaymentRequestProviderInterface::class);
        $this->finalizedChecker = $this->createMock(FinalizedPaymentRequestCheckerInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->unifiedApiPaymentCreator = $this->createMock(UnifiedApiPaymentCreatorInterface::class);
        $this->operationStatusFetcher = $this->createMock(OperationStatusFetcherInterface::class);
        $this->afterPayUrlProvider = $this->createMock(UrlProviderInterface::class);
        $this->afterPayUrlProvider->method('getUrl')->willReturn('https://shop.test/order/00000042/pay');
        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->requestStack = $this->createMock(RequestStack::class);
        $this->orderStateMutator = $this->createMock(IOrderStateMutator::class);
        $this->payplugCardFactory = $this->createMock(FactoryInterface::class);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);
        $this->cardInserter = $this->createMock(CardInserterInterface::class);

        $this->handler = $this->handler($this->logger);
    }

    private function handler(LoggerInterface $logger): CaptureHostedPaymentRequestHandler
    {
        return new CaptureHostedPaymentRequestHandler(
            new LockedPaymentRequestResolver($this->paymentRequestProvider, $this->finalizedChecker, new OrderPaymentLocker($this->entityManager)),
            $this->stateMachine,
            $this->unifiedApiPaymentCreator,
            $this->operationStatusFetcher,
            new PaymentCaptureContextBuilder(
                $this->urlGenerator,
                new ReturnUrlProvider($this->urlGenerator, $this->afterPayUrlProvider),
                new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['https://front.test/']])),
                new OrderAddressDtoCreator(),
                $this->requestStack,
            ),
            new PaymentCaptureOutcomeApplier($logger, $this->stateMachine, $this->orderStateMutator, new CheckoutSessionReader($this->requestStack)),
            new PayplugCardPersister($this->payplugCardFactory, $this->payplugCardRepository, $this->cardInserter),
            $logger,
        );
    }

    private function paymentRequestWithPayment(
        array $details,
        int $amount = 1000,
        string $currency = 'EUR',
        ?array $gatewayConfig = ['hfIdentifier' => 'acct_123'],
        ?AddressInterface $billingAddress = null,
        mixed $payload = null,
    ): PaymentRequestInterface&MockObject
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        if (null !== $gatewayConfig) {
            $config = $this->createMock(GatewayConfigInterface::class);
            $config->method('getConfig')->willReturn($gatewayConfig);
            $method->method('getGatewayConfig')->willReturn($config);
        }

        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(7);
        $customer->method('getEmail')->willReturn('customer@example.com');

        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn('WEB_FR');
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($customer);
        $order->method('getChannel')->willReturn($channel);
        $order->method('getBillingAddress')->willReturn($billingAddress);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getDetails')->willReturn($details);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAmount')->willReturn($amount);
        $payment->method('getCurrencyCode')->willReturn($currency);

        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $paymentRequest->method('getPayload')->willReturn($payload);
        $paymentRequest->method('getHash')->willReturn(Uuid::v4());

        $this->paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        return $paymentRequest;
    }

    public function testInvoke_onDirectSuccess_completesThePaymentRequestWithoutARedirect(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'VISA',
        ]);

        $this->unifiedApiPaymentCreator->method('createPayment')->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(self::callback(static fn (array $data): bool => !isset($data['redirect_url'])));
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new CaptureHostedPaymentRequest($paymentRequest->getId()));
    }

    public function testInvoke_whenNoHostedFieldsTokenStored_failsThePaymentRequestInsteadOfCrashing(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment([]);

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(self::callback(static fn (array $data): bool => isset($data['error'])));
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenGatewayConfigIsMissingAccountOrSubmerchantId_failsThePaymentRequestInsteadOfCrashing(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc'], gatewayConfig: null);

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(self::callback(static fn (array $data): bool => isset($data['error'])));
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onApiException_failsThePaymentRequest(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')->willThrowException(new ApiException('boom'));

        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenCustomerEmailIsMissing_failsThePaymentRequestInsteadOfCallingUnifiedApiPaymentCreator(): void
    {
        $method = $this->createMock(PaymentMethodInterface::class);
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getConfig')->willReturn(['hfIdentifier' => 'acct_123']);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getEmail')->willReturn(null);
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($customer);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getDetails')->willReturn(['hosted_fields_token' => 'hf_token_abc']);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAmount')->willReturn(1000);
        $payment->method('getCurrencyCode')->willReturn('EUR');
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $paymentRequest->method('getHash')->willReturn(Uuid::v4());
        $this->paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(self::callback(static fn (array $data): bool => isset($data['error'])));
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onDirectSuccessWithoutExecCode_neverAppliesOrderStateMutator(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->orderStateMutator->expects(self::never())->method('apply');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onDirectSuccessWithSuccessExecCode_appliesPaidOutcomeToOrderStateMutator(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null));

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onDirectSuccessWithFailureExecCode_appliesFailedOutcomeToOrderStateMutator(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"9999"}', null, null, null));

        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::FAILED);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onBankDecline_reportsTheDeclineAndStillCompletesThePaymentRequest(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')->willReturn(new PaymentOutput(
            200,
            '{"id":"pay_1","execCode":"4001","message":"Transaction refused.","advice":{"action":"DO_NOT_RETRY"},"operationIds":["op_1"]}',
            null,
            null,
            null,
        ));

        $paymentRequest->expects(self::once())->method('setResponseData')->with([
            'status' => 200,
            'outcome' => 'failed',
            'exec_code' => '4001',
            'decline' => ['reason' => 'Transaction refused.', 'retry_advice' => 'DO_NOT_RETRY'],
        ]);
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::FAILED);
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onDirectSuccessWithSuccessExecCode_reportsThePaidOutcomeAlongsideTheStatus(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null));

        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(['status' => 201, 'outcome' => 'paid', 'exec_code' => '0000']);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onRedirectOutcome_neverAppliesOrderStateMutator(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', 'https://example.com/3ds', null, null));

        $this->orderStateMutator->expects(self::never())->method('apply');
        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(['redirect_url' => 'https://example.com/3ds']);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onPending3ds_storesTheUnifiedApiPaymentAndOperationIdsOnThePaymentDetails(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);
        $payment = $paymentRequest->getPayment();

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(200, '{"id":"pay_1","execCode":"0001","operationIds":["op_1"]}', 'https://example.com/3ds', null, null));

        $payment->expects(self::once())->method('setDetails')
            ->with(self::callback(static fn (array $details): bool => 'pay_1' === $details['hosted_fields_payment_id'] &&
                'op_1' === $details['hosted_fields_operation_id']));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenResponseBodyHasNoId_neverStoresAHostedFieldsPaymentOrOperationId(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);
        $payment = $paymentRequest->getPayment();

        $this->unifiedApiPaymentCreator->method('createPayment')->willReturn(new PaymentOutput(201, '{}', null, null, null));

        $payment->expects(self::once())->method('setDetails')
            ->with(self::callback(static fn (array $details): bool => !isset($details['hosted_fields_payment_id']) &&
                !isset($details['hosted_fields_operation_id'])));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenResponseHasNoPaymentId_stillCompletesAndLogsAWarning(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"execCode":"0000","operationIds":["op_1"]}', null, null, null));

        $this->logger->expects(self::once())->method('warning')
            ->with(self::stringContains('carried no payment id'), self::anything());
        $this->orderStateMutator->expects(self::once())->method('apply')->with('42', PaymentOutcome::PAID);
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenResponseHasAPaymentId_logsNoWarning(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000","operationIds":["op_1"]}', null, null, null));

        $this->logger->expects(self::never())->method('warning');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_onRedirectHtmlOutcome_storesRedirectHtmlAndNeverAppliesOrderStateMutator(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0001"}', null, '<form>3ds</form>', null));

        $this->orderStateMutator->expects(self::never())->method('apply');
        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(['redirect_html' => '<form>3ds</form>']);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_setsSuccessAndCancelUrlOnTheUnifiedApiRequest(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc']);

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertSame('https://shop.test/order/00000042/pay', $dto->common->successUrl);
                self::assertSame('https://shop.test/order/00000042/pay?status=canceled', $dto->common->cancelUrl);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_withABillingAddress_sendsItsFullNameAlongsideSelectedBrand(): void
    {
        $billingAddress = $this->createMock(AddressInterface::class);
        $billingAddress->method('getFullName')->willReturn('John Doe');

        $this->paymentRequestWithPayment(
            ['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_selected_brand' => 'VISA'],
            billingAddress: $billingAddress,
        );

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertIsArray($dto->paymentMethod);
                self::assertSame('John Doe', $dto->paymentMethod['details']['fullName'] ?? null);
                self::assertSame('VISA', $dto->paymentMethod['details']['selectedBrand'] ?? null);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_withACardHolderNameInDetails_sendsItAsFullNameInsteadOfTheBillingName(): void
    {
        $billingAddress = $this->createMock(AddressInterface::class);
        $billingAddress->method('getFullName')->willReturn('John Doe');

        $this->paymentRequestWithPayment(
            [
                'hosted_fields_token' => 'hf_token_abc',
                'hosted_fields_selected_brand' => 'VISA',
                'hosted_fields_card_holder_name' => 'Jane Holder',
            ],
            billingAddress: $billingAddress,
        );

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertIsArray($dto->paymentMethod);
                self::assertSame('Jane Holder', $dto->paymentMethod['details']['fullName'] ?? null);
                self::assertSame('VISA', $dto->paymentMethod['details']['selectedBrand'] ?? null);
                self::assertArrayNotHasKey('saveFutureUsage', $dto->paymentMethod);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_withCardHolderNameAndSaveCardAndNoBillingName_sendsSaveFutureUsage(): void
    {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'CB',
            'hosted_fields_save_card' => true,
            'hosted_fields_card_holder_name' => 'Jane Holder',
        ]);

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertIsArray($dto->paymentMethod);
                self::assertSame('Jane Holder', $dto->paymentMethod['details']['fullName'] ?? null);
                self::assertTrue($dto->paymentMethod['saveFutureUsage'] ?? null);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    /**
     * @dataProvider provideMissingCardHolderNames
     */
    public function testInvoke_withoutAUsableCardHolderNameInDetails_fallsBackToTheBillingName(
        array $holderDetails,
    ): void
    {
        $billingAddress = $this->createMock(AddressInterface::class);
        $billingAddress->method('getFullName')->willReturn('John Doe');

        $this->paymentRequestWithPayment(
            ['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_selected_brand' => 'VISA', ...$holderDetails],
            billingAddress: $billingAddress,
        );

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertIsArray($dto->paymentMethod);
                self::assertSame('John Doe', $dto->paymentMethod['details']['fullName'] ?? null);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public static function provideMissingCardHolderNames(): iterable
    {
        yield 'key absent' => [[]];
        yield 'empty string' => [['hosted_fields_card_holder_name' => '']];
        yield 'not a string' => [['hosted_fields_card_holder_name' => 42]];
    }

    public function testInvoke_withNoBillingAddress_omitsFullNameButStillSendsSelectedBrand(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_selected_brand' => 'VISA']);

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertIsArray($dto->paymentMethod);
                self::assertArrayNotHasKey('fullName', $dto->paymentMethod['details'] ?? []);
                self::assertSame('VISA', $dto->paymentMethod['details']['selectedBrand'] ?? null);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenSaveCardRequestedWithNoFullNameOrBrandAvailable_omitsSaveFutureUsageInsteadOfFailingThePayment(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_save_card' => true,
        ]);

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertNull($dto->paymentMethod);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, null, null));

        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenSaveCardRequestedAndAliasReturned_persistsANewCard(): void
    {
        $billingAddress = $this->createMock(AddressInterface::class);
        $billingAddress->method('getFullName')->willReturn('John Doe');

        $paymentRequest = $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'VISA',
            'hosted_fields_save_card' => true,
            'hosted_fields_last4' => '4242',
            'hosted_fields_expiration_month' => 12,
            'hosted_fields_expiration_year' => 2030,
            'hosted_fields_country' => 'FR',
        ], billingAddress: $billingAddress);

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (HostedFieldDto $dto): bool {
                self::assertSame('ONE_CLICK', $dto->recurringMode);
                self::assertIsArray($dto->paymentMethod);
                self::assertTrue($dto->paymentMethod['saveFutureUsage'] ?? false);
                self::assertSame('VISA', $dto->paymentMethod['details']['selectedBrand'] ?? null);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, 'alias_new_1'));

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertSame('alias_new_1', $card->getExternalId());
        self::assertSame('VISA', $card->getBrand());
        self::assertSame('4242', $card->getLast4());
        self::assertSame(12, $card->getExpirationMonth());
        self::assertSame(2030, $card->getExpirationYear());
        self::assertSame('FR', $card->getCountryCode());
    }

    public function testInvoke_neverSetsHfTokenIdOrStoredIdInPaymentMethod(): void
    {
        $billingAddress = $this->createMock(AddressInterface::class);
        $billingAddress->method('getFullName')->willReturn('John Doe');
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'VISA',
            'hosted_fields_save_card' => true,
        ], billingAddress: $billingAddress);

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(static function (HostedFieldDto $dto): bool {
                self::assertIsArray($dto->paymentMethod);
                foreach (['hfToken', 'id', 'storedId'] as $reserved) {
                    self::assertArrayNotHasKey($reserved, $dto->paymentMethod);
                }
                self::assertSame('hf_token_abc', $dto->hfToken);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, 'alias_new_1'));
        $this->payplugCardFactory->method('createNew')->willReturn(new Card());

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenSaveCardRequestedAndUnifiedApiOperationIdAvailable_enrichesTheCardWithExpirationFetchedFromTheUnifiedApi(): void
    {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'VISA',
            'hosted_fields_save_card' => true,
            'hosted_fields_country' => 'BE',
        ]);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000","operationIds":["op_1"]}', null, null, 'alias_new_1'));

        // Real shape confirmed against a staging operation response: card metadata lives under
        // paymentMethod.card (network, a masked code6x4 PAN standing in for a dedicated last4
        // field) and paymentMethod.details (selectedBrand, validityDate in "YYYY-MM" form). No
        // country field exists anywhere on that response.
        $this->operationStatusFetcher->expects(self::once())->method('getOperation')
            ->with('op_1')
            ->willReturn(['status' => 200, 'body' => json_encode([
                'paymentMethod' => [
                    'id' => 'alias_new_1',
                    'card' => [
                        'code6x4' => '424242XXXXXX4242',
                        'network' => 'VISA',
                    ],
                    'details' => [
                        'fullName' => 'John Doe',
                        'validityDate' => '2027-12',
                        'selectedBrand' => 'VISA',
                    ],
                ],
            ])]);

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertSame('4242', $card->getLast4());
        self::assertSame('BE', $card->getCountryCode());
        self::assertSame(12, $card->getExpirationMonth());
        self::assertSame(2027, $card->getExpirationYear());
    }

    public function testInvoke_whenSaveCardRequestedAndFetchingTheOperationFails_stillPersistsTheCardUsingDetailsFallback(): void
    {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'VISA',
            'hosted_fields_save_card' => true,
            'hosted_fields_last4' => '4242',
            'hosted_fields_expiration_month' => 12,
            'hosted_fields_expiration_year' => 2030,
            'hosted_fields_country' => 'FR',
        ]);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000","operationIds":["op_1"]}', null, null, 'alias_new_1'));

        $this->operationStatusFetcher->method('getOperation')->willThrowException(new ApiException('boom'));

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertSame('4242', $card->getLast4());
        self::assertSame(12, $card->getExpirationMonth());
        self::assertSame(2030, $card->getExpirationYear());
        self::assertSame('FR', $card->getCountryCode());
    }

    /**
     * @dataProvider malformedOperationResponseBodyProvider
     */
    public function testInvoke_whenSaveCardRequestedAndOperationResponseShapeIsMalformed_stillPersistsTheCardUsingDetailsFallback(
        string $body,
    ): void {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => 'VISA',
            'hosted_fields_save_card' => true,
            'hosted_fields_last4' => '4242',
            'hosted_fields_expiration_month' => 12,
            'hosted_fields_expiration_year' => 2030,
            'hosted_fields_country' => 'FR',
        ]);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000","operationIds":["op_1"]}', null, null, 'alias_new_1'));

        $this->operationStatusFetcher->method('getOperation')->willReturn(['status' => 200, 'body' => $body]);

        $card = new Card();
        $this->payplugCardFactory->method('createNew')->willReturn($card);
        $this->cardInserter->expects(self::once())->method('insertIfAbsent')->with($card)->willReturn(true);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertSame('4242', $card->getLast4());
        self::assertSame(12, $card->getExpirationMonth());
        self::assertSame(2030, $card->getExpirationYear());
        self::assertSame('FR', $card->getCountryCode());
    }

    /** @return array<string, array{0: string}> */
    public static function malformedOperationResponseBodyProvider(): array
    {
        return [
            'non-array body' => ['"just a string"'],
            'paymentMethod key missing' => [json_encode(['id' => 'op_1'])],
            'card key missing' => [json_encode(['paymentMethod' => ['details' => ['selectedBrand' => 'VISA']]])],
            'details key missing' => [json_encode(['paymentMethod' => ['card' => ['network' => 'VISA']]])],
            'validityDate does not match the expected YYYY-MM format' => [json_encode(['paymentMethod' => ['details' => ['validityDate' => '1225']]])],
            'validityDate has an out-of-range month' => [json_encode(['paymentMethod' => ['details' => ['validityDate' => '2027-13']]])],
            'code6x4 shorter than 4 characters' => [json_encode(['paymentMethod' => ['card' => ['code6x4' => '42']]])],
        ];
    }

    public function testInvoke_whenSaveCardNotRequested_neverPersistsACard(): void
    {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_save_card' => false,
        ]);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null));

        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenSaveCardRequestedButNoAliasReturned_neverPersistsACard(): void
    {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_save_card' => true,
        ]);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null));

        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenSaveCardRequestedButMethodIsNotCorePaymentMethod_neverPersistsACard(): void
    {
        // Card::$paymentMethod requires Sylius Core's PaymentMethodInterface, which every real
        // Sylius-wired payment method satisfies — a test double built against only the base
        // Payment component's PaymentMethodInterface exercises the guard that skips persisting a
        // card entirely rather than flushing one with that mandatory field left unset.
        $method = $this->createMock(BasePaymentMethodInterface::class);
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getConfig')->willReturn(['hfIdentifier' => 'acct_123']);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);
        $customer = $this->createMock(CustomerInterface::class);
        $customer->method('getId')->willReturn(7);
        $customer->method('getEmail')->willReturn('customer@example.com');
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($customer);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(42);
        $payment->method('getDetails')->willReturn(['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_save_card' => true]);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getAmount')->willReturn(1000);
        $payment->method('getCurrencyCode')->willReturn('EUR');
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $paymentRequest->method('getHash')->willReturn(Uuid::v4());
        $this->paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        $this->unifiedApiPaymentCreator->method('createPayment')
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, 'alias_new_1'));

        $this->cardInserter->expects(self::never())->method('insertIfAbsent');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    /**
     * @dataProvider rejectedFrontUrlPayloads
     *
     * @param array<string, mixed> $payload
     */
    public function testInvoke_withARejectedFrontUrl_failsWithTheFieldBeforeAnyUnifiedApiCall(
        array $payload,
        string $field,
    ): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc'], payload: $payload);

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $paymentRequest->expects(self::once())->method('setResponseData')
            ->with(['error' => 'payplug_sylius_payplug_plugin.error.invalid_return_url', 'field' => $field]);
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);
        $this->logger->expects(self::once())->method('warning');
        $this->logger->expects(self::never())->method('error');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function rejectedFrontUrlPayloads(): iterable
    {
        yield 'off-allowlist return URL' => [['return_url' => 'https://example.org/'], 'return_url'];
        yield 'near subdomain' => [['return_url' => 'https://front.test.evil.com/'], 'return_url'];
        yield 'javascript scheme' => [['return_url' => 'javascript:alert(1)'], 'return_url'];
        yield 'relative URL' => [['return_url' => '/retour.html'], 'return_url'];
        yield 'off-allowlist cancel URL' => [['return_url' => 'https://front.test/return', 'cancel_url' => 'https://example.org/'], 'cancel_url'];
    }

    public function testInvoke_withAFrontUrl_returnsThroughThePluginRoute(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc'], payload: ['return_url' => 'https://front.test/return']);
        $this->urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route): string => 'payplug_payment_request_return' === $route ? 'https://shop.test/payplug/payment-requests/h/return' : 'https://shop.test/notify',
        );

        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->with(self::callback(function (object $dto): bool {
                self::assertSame('https://shop.test/payplug/payment-requests/h/return', $dto->common->successUrl);
                self::assertSame('https://shop.test/payplug/payment-requests/h/return?status=canceled', $dto->common->cancelUrl);

                return true;
            }))
            ->willReturn(new PaymentOutput(201, '{"id":"pay_1"}', null, '<form>3ds</form>', null));

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    /** @dataProvider provideCaptureOutcomes */
    public function testInvoke_neverLogsTheCardToken(PaymentOutput|\Throwable $outcome): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_selected_brand' => 'VISA']);
        $this->givenCreatePaymentEndsWith($outcome);
        $logger = new RecordingLogger();

        $this->handler($logger)->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertStringNotContainsString('hf_token_abc', \json_encode($logger->records, \JSON_THROW_ON_ERROR));
    }

    /** @dataProvider provideCaptureOutcomes */
    public function testInvoke_onceTheCaptureRan_removesOnlyTheTokenFromThePaymentDetails(
        PaymentOutput|\Throwable $outcome,
        bool $created,
    ): void {
        $paymentRequest = $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_last4' => '4242',
            'hosted_fields_save_card' => false,
        ]);
        $this->recordStoredDetails($paymentRequest);
        $this->givenCreatePaymentEndsWith($outcome);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertIsArray($this->storedDetails);
        self::assertArrayNotHasKey('hosted_fields_token', $this->storedDetails);
        self::assertSame('4242', $this->storedDetails['hosted_fields_last4']);
        self::assertFalse($this->storedDetails['hosted_fields_save_card']);
        self::assertSame($created, isset($this->storedDetails['hosted_fields_created_at']));
    }

    /** @return iterable<string, array{0: PaymentOutput|\Throwable, 1: bool}> */
    public static function provideCaptureOutcomes(): iterable
    {
        yield 'success' => [new PaymentOutput(201, '{"id":"pay_1","execCode":"0000"}', null, null, null), true];
        yield 'card refused' => [new PaymentOutput(201, '{"id":"pay_1","execCode":"4001"}', null, null, null), true];
        yield '3-D Secure form' => [new PaymentOutput(201, '{"id":"pay_1","execCode":"0001"}', null, '<form>3ds</form>', null), true];
        yield 'API error' => [new ApiException('Unified API payment creation request failed with HTTP status 400.', 400), false];
        yield 'invalid request' => [new InvalidHostedFieldException('hfToken is refused.'), false];
    }

    public function testInvoke_withARejectedFrontUrl_removesTheTokenFromThePaymentDetails(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(
            ['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_last4' => '4242'],
            payload: ['return_url' => 'https://example.org/'],
        );
        $this->recordStoredDetails($paymentRequest);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertSame(['hosted_fields_last4' => '4242'], $this->storedDetails);
    }

    public function testInvoke_whenNoTokenIsStored_keepsTheOtherDetails(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_last4' => '4242']);
        $this->recordStoredDetails($paymentRequest);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        self::assertSame(['hosted_fields_last4' => '4242'], $this->storedDetails);
    }

    public function testInvoke_whenAnAlreadyHandledRequestIsRedelivered_leavesItUnchanged(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(['hosted_fields_created_at' => '2026-08-17T10:00:00+00:00']);
        $this->finalizedChecker->method('isFinal')->with($paymentRequest)->willReturn(true);

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $this->stateMachine->expects(self::never())->method('apply');
        $paymentRequest->expects(self::never())->method('setResponseData');
        $paymentRequest->getPayment()->expects(self::never())->method('setDetails');
        $this->logger->expects(self::never())->method('error');

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenAnotherRequestCreatesThePaymentWhileThisOneWaits_readsItAndChargesNothing(): void
    {
        $details = ['hosted_fields_token' => 'hf_token_stale'];
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getDetails')->willReturnCallback(static function () use (&$details): array {
            return $details;
        });
        $payment->method('getOrder')->willReturn($this->createMock(OrderInterface::class));
        $payment->expects(self::never())->method('setDetails');
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $this->paymentRequestProvider->method('provide')->willReturn($paymentRequest);
        $this->entityManager->expects(self::once())->method('refresh')->with($payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$details): void {
                $details = ['hosted_fields_created_at' => '2026-08-17T10:00:00+00:00', 'hosted_fields_payment_id' => 'pay_1'];
            });

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    public function testInvoke_whenAnotherRequestAlreadyCreatedThePayment_completesWithoutASecondCharge(): void
    {
        $paymentRequest = $this->paymentRequestWithPayment(
            ['hosted_fields_created_at' => '2026-08-17T10:00:00+00:00', 'hosted_fields_payment_id' => 'pay_1'],
        );

        $this->unifiedApiPaymentCreator->expects(self::never())->method('createPayment');
        $paymentRequest->getPayment()->expects(self::never())->method('setDetails');
        $this->stateMachine->expects(self::once())->method('apply')
            ->with($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));
    }

    /** @dataProvider provideBrandsNotSent */
    public function testInvoke_withABrandPayplugDoesNotKnow_omitsSelectedBrand(mixed $brand): void
    {
        $this->paymentRequestWithPayment([
            'hosted_fields_token' => 'hf_token_abc',
            'hosted_fields_selected_brand' => $brand,
            'hosted_fields_save_card' => true,
            'hosted_fields_card_holder_name' => 'Jane Holder',
        ]);

        self::assertSame(
            ['details' => ['fullName' => 'Jane Holder'], 'saveFutureUsage' => true],
            $this->sentPaymentMethod(),
        );
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function provideBrandsNotSent(): iterable
    {
        yield 'UNKNOWN' => ['UNKNOWN'];
        yield 'unknown' => ['unknown'];
        yield 'empty' => [''];
        yield 'another network' => ['AMEX'];
        yield 'absent' => [null];
        yield 'not a string' => [['VISA']];
    }

    public function testInvoke_withALowercaseKnownBrand_sendsItNormalised(): void
    {
        $this->paymentRequestWithPayment(['hosted_fields_token' => 'hf_token_abc', 'hosted_fields_selected_brand' => ' visa ']);

        self::assertSame(['details' => ['selectedBrand' => 'VISA']], $this->sentPaymentMethod());
    }

    /** @return array<string, mixed>|null */
    private function sentPaymentMethod(): ?array
    {
        $sent = null;
        $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment')
            ->willReturnCallback(static function (HostedFieldDto $dto) use (&$sent): PaymentOutput {
                $sent = $dto->paymentMethod;

                return new PaymentOutput(201, '{"id":"pay_1"}', null, null, null);
            });

        $this->handler->__invoke(new CaptureHostedPaymentRequest(null));

        return $sent;
    }

    private function givenCreatePaymentEndsWith(PaymentOutput|\Throwable $outcome): void
    {
        $creation = $this->unifiedApiPaymentCreator->expects(self::once())->method('createPayment');
        $outcome instanceof \Throwable ? $creation->willThrowException($outcome) : $creation->willReturn($outcome);
    }

    private function recordStoredDetails(PaymentRequestInterface $paymentRequest): void
    {
        $payment = $paymentRequest->getPayment();
        self::assertInstanceOf(MockObject::class, $payment);
        $payment->method('setDetails')->willReturnCallback(function (array $details): void {
            $this->storedDetails = $details;
        });
    }
}
