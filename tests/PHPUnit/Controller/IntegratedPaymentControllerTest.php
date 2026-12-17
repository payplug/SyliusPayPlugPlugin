<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Payplug\Exception\ConnectionException;
use Payplug\Exception\ForbiddenException;
use Payplug\Exception\NotFoundException;
use Payplug\Exception\PayplugException;
use Payplug\Exception\PayplugServerException;
use Payplug\Exception\UnauthorizedException;
use Payplug\Exception\UnexpectedAPIResponseException;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Controller\IntegratedPaymentController;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use Payum\Core\Bridge\Spl\ArrayObject;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class IntegratedPaymentControllerTest extends TestCase
{
    private RepositoryInterface&MockObject $paymentMethodRepository;

    private CartContextInterface&MockObject $cartContext;

    private OrderRepositoryInterface&MockObject $orderRepository;

    private PayPlugPaymentDataCreator&MockObject $paymentDataCreator;

    private PayPlugApiClientFactoryInterface&MockObject $apiClientFactory;

    private EntityManagerInterface&MockObject $entityManager;

    private LoggerInterface&MockObject $logger;

    private CsrfTokenManager $csrfTokenManager;

    private Container $container;

    private IntegratedPaymentController $controller;

    protected function setUp(): void
    {
        $this->paymentMethodRepository = $this->createMock(RepositoryInterface::class);
        $this->cartContext = $this->createMock(CartContextInterface::class);
        $this->orderRepository = $this->createMock(OrderRepositoryInterface::class);
        $this->paymentDataCreator = $this->createMock(PayPlugPaymentDataCreator::class);
        $this->apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $sessionRequest = new Request();
        $sessionRequest->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = new RequestStack();
        $requestStack->push($sessionRequest);
        $this->csrfTokenManager = new CsrfTokenManager(null, new SessionTokenStorage($requestStack));

        $this->container = new Container();
        $this->container->set('security.csrf.token_manager', $this->csrfTokenManager);
        $this->controller = $this->createController($this->logger);
    }

    /**
     * The iframe posts a payment method id, so the account the payment is created on must be the
     * one configured on *that* payment method. Resolving the client by factory name instead would
     * pick an arbitrary one of the several gateway configs that may now share it — one per channel
     * since PRE-3628 — and create the payment on another channel's PayPlug account.
     */
    public function testInitPayment_createsThePaymentOnTheAccountOfTheSubmittedPaymentMethod(): void
    {
        $paymentMethod = $this->payPlugPaymentMethod(channelCode: 'WEB_FR');
        $this->paymentMethodRepository->method('find')->with(42)->willReturn($paymentMethod);

        $this->givenCartOnChannel('WEB_FR');

        $this->paymentDataCreator->method('create')->willReturn(new ArrayObject());

        $payplugPayment = $this->createMock(PayplugPayment::class);
        $payplugPayment->id = 'pay_1';
        $payplugPayment->is_live = false;

        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->method('createPayment')->willReturn($payplugPayment);

        $this->apiClientFactory->expects(self::once())
            ->method('createForPaymentMethod')
            ->with(self::identicalTo($paymentMethod))
            ->willReturn($apiClient);

        $response = $this->controller->initPaymentAction($this->initRequest(), 42);

        self::assertSame(201, $response->getStatusCode());
    }

    /**
     * The id is shopper-supplied. With one CB gateway per channel — each connected to a different
     * PayPlug account since PRE-3628 — accepting a payment method that does not belong to the
     * order's channel would create the payment on another merchant's account, and the IPN would
     * then verify it against that merchant's key and mark this order paid.
     */
    public function testInitPayment_refusesAPaymentMethodFromAnotherChannel(): void
    {
        $paymentMethod = $this->payPlugPaymentMethod(channelCode: 'WEB_IT');
        $this->paymentMethodRepository->method('find')->with(42)->willReturn($paymentMethod);

        $this->givenCartOnChannel('WEB_FR');

        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('not available on this channel');

        $this->controller->initPaymentAction($this->initRequest(), 42);
    }

    /**
     * A disconnected gateway is left disabled by GatewayConnectionRevoker, and its credentials are
     * gone — creating a payment on it would fail at best and resolve stale credentials at worst.
     */
    public function testInitPayment_refusesADisabledPaymentMethod(): void
    {
        $paymentMethod = $this->payPlugPaymentMethod(channelCode: 'WEB_FR', enabled: false);
        $this->paymentMethodRepository->method('find')->with(42)->willReturn($paymentMethod);

        $this->givenCartOnChannel('WEB_FR');

        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('not enabled');

        $this->controller->initPaymentAction($this->initRequest(), 42);
    }

    public function testInitPayment_refusesAPaymentMethodOfAnotherFactory(): void
    {
        $paymentMethod = $this->payPlugPaymentMethod(channelCode: 'WEB_FR', factoryName: 'payplug_oney');
        $this->paymentMethodRepository->method('find')->with(42)->willReturn($paymentMethod);

        $this->givenCartOnChannel('WEB_FR');

        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Unsupported payment method of Integrated Payment');

        $this->controller->initPaymentAction($this->initRequest(), 42);
    }

    public function testInitPayment_refusesASavedCardTheOrderCannotUseWithA422AndCreatesNoPayment(): void
    {
        $this->paymentMethodRepository->method('find')->with(42)->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $this->givenCartOnChannel('WEB_FR');

        $this->paymentDataCreator->method('create')->willThrowException(
            InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE, 'payload.payplug_card_choice'),
        );
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::never())->method('createPayment');
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $response = $this->controller->initPaymentAction($this->initRequest(), 42);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['error' => 'payload.card_not_available'], json_decode((string) $response->getContent(), true));
    }

    /**
     * @dataProvider payableStates
     */
    public function testInitPayment_acceptsAPayablePayment(string $paymentState, string $orderPaymentState): void
    {
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $payment = $this->givenCartOnChannel('WEB_FR', $paymentState, $orderPaymentState);
        $this->paymentDataCreator->method('create')->willReturn(new ArrayObject());

        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::once())->method('createPayment')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_1', 'is_live' => false]));
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => 'pay_1' === $details['payment_id'] && false === $details['is_live'],
        ));
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->controller->initPaymentAction($this->initRequest(), 42);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['payment_id' => 'pay_1'], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function payableStates(): iterable
    {
        yield 'cart at the payment step' => [PaymentInterface::STATE_CART, OrderPaymentStates::STATE_CART];
        yield 'new on a placed order' => [PaymentInterface::STATE_NEW, OrderPaymentStates::STATE_AWAITING_PAYMENT];
    }

    /**
     * @dataProvider nonPayableStates
     */
    public function testInitPayment_refusesAPaymentThatIsNotCartOrNew(string $paymentState): void
    {
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $payment = $this->givenCartOnChannel('WEB_FR', $paymentState, OrderPaymentStates::STATE_AWAITING_PAYMENT);

        $this->expectPaymentLeftUntouched($payment);
        $this->logger->expects(self::once())->method('warning')->with(
            self::anything(),
            ['order_id' => 3, 'payment_id' => 7, 'payment_state' => $paymentState],
        );

        $response = $this->controller->initPaymentAction($this->initRequest(), 42);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'payment_not_payable'], json_decode((string) $response->getContent(), true));
    }

    public function testInitPayment_refusesANonPayablePaymentBeforeResolvingThePaymentMethod(): void
    {
        $payment = $this->givenCartOnChannel(
            'WEB_FR',
            PaymentInterface::STATE_COMPLETED,
            OrderPaymentStates::STATE_AWAITING_PAYMENT,
        );

        $this->expectPaymentLeftUntouched($payment);
        $this->paymentMethodRepository->method('find')->willReturn(null);

        $response = $this->controller->initPaymentAction($this->initRequest(), 42);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'payment_not_payable'], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonPayableStates(): iterable
    {
        yield 'completed' => [PaymentInterface::STATE_COMPLETED];
        yield 'authorized' => [PaymentInterface::STATE_AUTHORIZED];
        yield 'processing' => [PaymentInterface::STATE_PROCESSING];
        yield 'failed' => [PaymentInterface::STATE_FAILED];
        yield 'cancelled' => [PaymentInterface::STATE_CANCELLED];
        yield 'refunded' => [PaymentInterface::STATE_REFUNDED];
        yield 'unknown' => [PaymentInterface::STATE_UNKNOWN];
    }

    /**
     * The last payment alone looks payable here: another payment of the order is the paid one.
     */
    public function testInitPayment_refusesAPaidOrderWhoseLastPaymentIsNew(): void
    {
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $payment = $this->givenCartOnChannel('WEB_FR', PaymentInterface::STATE_NEW, OrderPaymentStates::STATE_PAID);

        $this->expectPaymentLeftUntouched($payment);
        $this->logger->expects(self::once())->method('warning')->with(self::anything(), ['order_id' => 3]);

        $response = $this->controller->initPaymentAction($this->initRequest(), 42);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'order_already_paid'], json_decode((string) $response->getContent(), true));
    }

    public function testInitPayment_refusesAPaidOrderFoundByItsToken(): void
    {
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $payment = $this->payment(PaymentInterface::STATE_COMPLETED);
        $this->orderRepository->method('findOneByTokenValue')->with('order_token')
            ->willReturn($this->order('WEB_FR', $payment, OrderPaymentStates::STATE_PAID));
        $this->cartContext->expects(self::never())->method('getCart');

        $this->expectPaymentLeftUntouched($payment);
        $this->logger->expects(self::once())->method('warning')->with(
            self::logicalNot(self::stringContains('order_token')),
            ['order_id' => 3],
        );

        $response = $this->controller->initPaymentAction($this->initRequest('?orderToken=order_token'), 42);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['error' => 'order_already_paid'], json_decode((string) $response->getContent(), true));
    }

    public function testInitPayment_logsOnlyTheOrderAndPaymentIdentifiers(): void
    {
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $this->givenCartOnChannel('WEB_FR');
        $shopper = ['first_name' => 'Jeanne', 'email' => 'jeanne@example.com', 'mobile_phone_number' => '+33612345678'];
        $this->paymentDataCreator->method('create')->willReturn(new ArrayObject(['amount' => 4250, 'billing' => $shopper]));
        $this->givenApiClient()->method('createPayment')->willReturn(PayplugPayment::fromAttributes([
            'id' => 'pay_1',
            'is_live' => false,
            'billing' => $shopper,
        ]));
        $logger = new RecordingLogger();

        $response = $this->createController($logger)->initPaymentAction($this->initRequest(), 42);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame([
            ['order_id' => 3, 'payment_id' => 7],
            ['order_id' => 3, 'payment_id' => 7, 'payplug_payment_id' => 'pay_1'],
        ], array_column($logger->records, 'context'));
    }

    public function testInitPayment_isReachableByPostOnly(): void
    {
        $attributes = (new \ReflectionMethod(IntegratedPaymentController::class, 'initPaymentAction'))
            ->getAttributes(Route::class);

        self::assertCount(1, $attributes);
        self::assertSame(['POST'], $attributes[0]->newInstance()->getMethods());
    }

    /**
     * @dataProvider settledPayPlugPayments
     *
     * @param array<string, mixed> $attributes
     */
    public function testInitPayment_refusesWhenTheStoredPayPlugPaymentIsPaidOrAuthorized(array $attributes): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug();
        $apiClient = $this->givenApiClient();
        $apiClient->expects(self::once())->method('retrieve')->with('pay_old')
            ->willReturn(PayplugPayment::fromAttributes($attributes));

        $apiClient->expects(self::never())->method('createPayment');
        $this->expectNothingSaved($payment);
        $this->logger->expects(self::once())->method('warning')->with(
            self::anything(),
            ['order_id' => 3, 'payment_id' => 7, 'payplug_payment_id' => 'pay_old'],
        );

        $this->assertRefused(409, 'payment_not_payable');
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function settledPayPlugPayments(): iterable
    {
        yield 'paid' => [['id' => 'pay_old', 'is_paid' => true]];
        yield 'authorized' => [[
            'id' => 'pay_old',
            'is_paid' => false,
            'authorization' => ['authorized_at' => time(), 'expires_at' => time() + 86400],
        ]];
    }

    /**
     * @dataProvider unsettledPayPlugPayments
     *
     * @param array<string, mixed> $attributes
     */
    public function testInitPayment_replacesAStoredPayPlugPaymentThatIsNeitherPaidNorAuthorized(array $attributes): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug();
        $apiClient = $this->givenApiClient();
        $apiClient->expects(self::once())->method('retrieve')->with('pay_old')
            ->willReturn(PayplugPayment::fromAttributes($attributes));

        $this->expectNewPayPlugPaymentSaved($apiClient, $payment);
        $this->assertCreated();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unsettledPayPlugPayments(): iterable
    {
        yield 'not paid' => [['is_paid' => false]];
        yield 'failed' => [['is_paid' => false, 'failure' => ['code' => 'card_declined', 'message' => 'Declined']]];
        yield 'no authorization' => [['is_paid' => false, 'authorization' => null]];
        yield 'authorization not granted yet' => [['is_paid' => false, 'authorization' => ['authorized_at' => null, 'expires_at' => null]]];
        yield 'authorization without an expiry' => [['is_paid' => false, 'authorization' => ['authorized_at' => null]]];
        yield 'authorization expired' => [['is_paid' => false, 'authorization' => ['authorized_at' => 1, 'expires_at' => 2]]];
    }

    public function testInitPayment_replacesAStoredPayPlugPaymentThatPayPlugDoesNotFind(): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug();
        $apiClient = $this->givenApiClient();
        $apiClient->expects(self::once())->method('retrieve')->willThrowException(new NotFoundException('Not found.', '{}', 404));

        $this->expectNewPayPlugPaymentSaved($apiClient, $payment);
        $this->assertCreated();
    }

    /**
     * @dataProvider retrieveErrors
     */
    public function testInitPayment_refusesWhenTheStoredPayPlugPaymentCannotBeRead(PayplugException $error): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug();
        $apiClient = $this->givenApiClient();
        $apiClient->method('retrieve')->willThrowException($error);

        $this->expectPaymentStatusUnavailable($apiClient, $payment);
    }

    /**
     * @return iterable<string, array{PayplugException}>
     */
    public static function retrieveErrors(): iterable
    {
        yield 'network error' => [new ConnectionException('Connection timed out.', 28)];
        yield 'server error' => [new PayplugServerException('Server error.', '', 500)];
        yield 'unauthorized' => [new UnauthorizedException('Unauthorized.', '', 401)];
        yield 'forbidden' => [new ForbiddenException('Forbidden.', '', 403)];
        yield 'invalid response' => [new UnexpectedAPIResponseException('API response is not valid JSON.', '<html>', 200)];
    }

    public function testInitPayment_refusesWhenTheStoredPayPlugPaymentDoesNotSayIfItIsPaid(): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug();
        $apiClient = $this->givenApiClient();
        $apiClient->method('retrieve')->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_old']));

        $this->expectPaymentStatusUnavailable($apiClient, $payment);
    }

    /**
     * @dataProvider detailsWithoutPayPlugPayment
     *
     * @param array<string, mixed> $details
     */
    public function testInitPayment_doesNotReadAnyPayPlugPaymentWhenNoneIsStored(array $details): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug($details);
        $apiClient = $this->givenApiClient();
        $apiClient->expects(self::never())->method('retrieve');

        $this->expectNewPayPlugPaymentSaved($apiClient, $payment);
        $this->assertCreated();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function detailsWithoutPayPlugPayment(): iterable
    {
        yield 'no payment_id' => [['status' => 'created']];
        yield 'empty payment_id' => [['payment_id' => '']];
        yield 'null payment_id' => [['payment_id' => null]];
    }

    /**
     * @dataProvider previousPayPlugFactories
     */
    public function testInitPayment_readsTheStoredPaymentOnThePreviousAccountAndCreatesOnTheNewOne(
        string $factoryName,
    ): void {
        $previousMethod = $this->payPlugPaymentMethod('WEB_FR', factoryName: $factoryName);
        [$payment, $newMethod] = $this->givenPaymentMethodChangedFrom($previousMethod);

        $previousClient = $this->createMock(PayPlugApiClientInterface::class);
        $previousClient->expects(self::once())->method('retrieve')->with('pay_old')
            ->willReturn(PayplugPayment::fromAttributes(['is_paid' => false]));
        $previousClient->expects(self::never())->method('createPayment');
        $newClient = $this->createMock(PayPlugApiClientInterface::class);
        $newClient->expects(self::never())->method('retrieve');
        $this->apiClientFactory->expects(self::exactly(2))->method('createForPaymentMethod')
            ->willReturnMap([[$previousMethod, $previousClient], [$newMethod, $newClient]]);

        $this->expectNewPayPlugPaymentSaved($newClient, $payment);
        $this->assertCreated();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function previousPayPlugFactories(): iterable
    {
        yield 'another card gateway' => [PayPlugGatewayFactory::FACTORY_NAME];
        yield 'Bancontact' => [BancontactGatewayFactory::FACTORY_NAME];
    }

    public function testInitPayment_refusesWhenTheStoredPaymentIsPaidOnThePreviousAccount(): void
    {
        $previousMethod = $this->payPlugPaymentMethod('WEB_FR');
        [$payment, $newMethod] = $this->givenPaymentMethodChangedFrom($previousMethod);

        $previousClient = $this->createMock(PayPlugApiClientInterface::class);
        $previousClient->method('retrieve')->willReturn(PayplugPayment::fromAttributes(['is_paid' => true]));
        $newClient = $this->createMock(PayPlugApiClientInterface::class);
        $newClient->method('retrieve')->willThrowException(new NotFoundException('Not found.', '{}', 404));
        $newClient->expects(self::never())->method('createPayment');
        $this->apiClientFactory->method('createForPaymentMethod')
            ->willReturnMap([[$previousMethod, $previousClient], [$newMethod, $newClient]]);

        $this->expectNothingSaved($payment);
        $this->assertRefused(409, 'payment_not_payable');
    }

    /**
     * @dataProvider methodsReadWithTheNewClient
     */
    public function testInitPayment_usesTheNewClientAloneWhenThereIsNoOtherPayPlugAccount(string $previousMethod): void
    {
        [$payment, $newMethod] = $this->givenPaymentMethodChangedFrom(match ($previousMethod) {
            'same' => null,
            'offline' => $this->payPlugPaymentMethod('WEB_FR', factoryName: 'offline'),
            'without gateway' => $this->createMock(PaymentMethodInterface::class),
        });

        $newClient = $this->createMock(PayPlugApiClientInterface::class);
        $newClient->expects(self::once())->method('retrieve')->with('pay_old')
            ->willReturn(PayplugPayment::fromAttributes(['is_paid' => false]));
        $this->apiClientFactory->expects(self::once())->method('createForPaymentMethod')
            ->with(self::identicalTo($newMethod))->willReturn($newClient);

        $this->expectNewPayPlugPaymentSaved($newClient, $payment);
        $this->assertCreated();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function methodsReadWithTheNewClient(): iterable
    {
        yield 'same method' => ['same'];
        yield 'previous method of another provider' => ['offline'];
        yield 'previous method without a gateway' => ['without gateway'];
    }

    public function testInitPayment_refusesWhenThePreviousAccountIsDisconnected(): void
    {
        $previousMethod = $this->payPlugPaymentMethod('WEB_FR');
        [$payment, $newMethod] = $this->givenPaymentMethodChangedFrom($previousMethod);

        $newClient = $this->createMock(PayPlugApiClientInterface::class);
        $newClient->expects(self::never())->method('retrieve');
        $this->apiClientFactory->method('createForPaymentMethod')->willReturnCallback(
            static fn (PaymentMethodInterface $method): PayPlugApiClientInterface => $method === $newMethod
                ? $newClient
                : throw new GatewayConfigurationException('No client config found.'),
        );

        $this->expectPaymentStatusUnavailable($newClient, $payment);
    }

    public function testInitPayment_letsTheConfigurationErrorOfTheNewMethodThrough(): void
    {
        $payment = $this->givenPaymentAlreadySentToPayPlug();
        $this->apiClientFactory->method('createForPaymentMethod')
            ->willThrowException(new GatewayConfigurationException('No client config found.'));
        $this->expectNothingSaved($payment);

        $this->expectException(GatewayConfigurationException::class);

        $this->controller->initPaymentAction($this->initRequest(), 42);
    }

    /**
     * @dataProvider invalidCsrfTokens
     *
     * @param array<string, mixed> $body
     */
    public function testInitPayment_refusesAMissingOrInvalidCsrfTokenBeforeAnyOtherCheck(array $body): void
    {
        $payment = $this->givenCartOnChannel('WEB_FR', PaymentInterface::STATE_COMPLETED, OrderPaymentStates::STATE_PAID);

        $this->paymentMethodRepository->expects(self::never())->method('find');
        $this->expectPaymentLeftUntouched($payment);
        $this->logger->expects(self::once())->method('warning')->with(
            self::logicalNot(self::stringContains('forged')),
            ['order_id' => 3],
        );

        $this->assertRefused(403, 'invalid_csrf_token', Request::create('/payplug/integrated-payment/init/42', 'POST', $body));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidCsrfTokens(): iterable
    {
        yield 'missing' => [[]];
        yield 'empty' => [['_csrf_token' => '']];
        yield 'invalid' => [['_csrf_token' => 'forged']];
        yield 'not a string' => [['_csrf_token' => ['forged']]];
    }

    public function testInitPayment_refusesTheCsrfTokenOfAnotherOrder(): void
    {
        $payment = $this->givenCartOnChannel('WEB_FR');
        $this->expectPaymentLeftUntouched($payment);

        $this->assertRefused(403, 'invalid_csrf_token', $this->initRequest('', $this->csrfTokenOfOrder(4)));
    }

    public function testInitPayment_refusesACsrfTokenSentInTheUrl(): void
    {
        $payment = $this->givenCartOnChannel('WEB_FR');
        $this->expectPaymentLeftUntouched($payment);

        $query = '?_csrf_token=' . rawurlencode($this->csrfTokenOfOrder(3));

        $this->assertRefused(403, 'invalid_csrf_token', $this->initRequest($query, ''));
    }

    public function testInitPayment_skipsTheCsrfCheckWhenTheApplicationHasNoTokenManager(): void
    {
        $this->controller->setContainer(new Container());
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $payment = $this->givenCartOnChannel('WEB_FR');

        $this->expectNewPayPlugPaymentSaved($this->givenApiClient(), $payment);
        $this->assertCreated($this->initRequest('', ''));
    }

    private function createController(LoggerInterface $logger): IntegratedPaymentController
    {
        $controller = new IntegratedPaymentController(
            $this->cartContext,
            $this->paymentMethodRepository,
            $this->orderRepository,
            $this->paymentDataCreator,
            $this->apiClientFactory,
            $this->entityManager,
            $logger,
        );
        $controller->setContainer($this->container);

        return $controller;
    }

    private function initRequest(string $query = '', ?string $csrfToken = null): Request
    {
        return Request::create('/payplug/integrated-payment/init/42' . $query, 'POST', [
            '_csrf_token' => $csrfToken ?? $this->csrfTokenOfOrder(3),
        ]);
    }

    private function csrfTokenOfOrder(int $orderId): string
    {
        return $this->csrfTokenManager->getToken('payplug_integrated_payment_' . $orderId)->getValue();
    }

    private function assertRefused(int $status, string $error, ?Request $request = null): void
    {
        $response = $this->controller->initPaymentAction($request ?? $this->initRequest(), 42);

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(['error' => $error], json_decode((string) $response->getContent(), true));
    }

    private function assertCreated(?Request $request = null): void
    {
        $response = $this->controller->initPaymentAction($request ?? $this->initRequest(), 42);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['payment_id' => 'pay_new'], json_decode((string) $response->getContent(), true));
    }

    /**
     * @param array<string, mixed> $details
     */
    private function givenPaymentAlreadySentToPayPlug(
        array $details = ['payment_id' => 'pay_old'],
    ): PaymentInterface&MockObject {
        $this->paymentMethodRepository->method('find')->willReturn($this->payPlugPaymentMethod(channelCode: 'WEB_FR'));
        $payment = $this->givenCartOnChannel('WEB_FR', PaymentInterface::STATE_NEW, OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $payment->method('getDetails')->willReturn($details);

        return $payment;
    }

    /**
     * @return array{PaymentInterface&MockObject, PaymentMethodInterface} the payment and the submitted
     *                                                                    method, also the previous one when null is given
     */
    private function givenPaymentMethodChangedFrom(?PaymentMethodInterface $previousMethod): array
    {
        $newMethod = $this->payPlugPaymentMethod('WEB_FR');
        $this->paymentMethodRepository->method('find')->willReturn($newMethod);
        $payment = $this->givenCartOnChannel('WEB_FR', PaymentInterface::STATE_NEW, OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $payment->method('getDetails')->willReturn(['payment_id' => 'pay_old']);
        $payment->method('getMethod')->willReturn($previousMethod ?? $newMethod);

        return [$payment, $newMethod];
    }

    private function givenApiClient(): PayPlugApiClientInterface&MockObject
    {
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        return $apiClient;
    }

    private function expectNewPayPlugPaymentSaved(
        PayPlugApiClientInterface&MockObject $apiClient,
        PaymentInterface&MockObject $payment,
    ): void {
        $this->paymentDataCreator->method('create')->willReturn(new ArrayObject());
        $apiClient->expects(self::once())->method('createPayment')
            ->willReturn(PayplugPayment::fromAttributes(['id' => 'pay_new', 'is_live' => false]));
        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => 'pay_new' === $details['payment_id'],
        ));
        $this->entityManager->expects(self::once())->method('flush');
    }

    private function expectPaymentStatusUnavailable(
        PayPlugApiClientInterface&MockObject $apiClient,
        PaymentInterface&MockObject $payment,
    ): void {
        $apiClient->expects(self::never())->method('createPayment');
        $this->expectNothingSaved($payment);
        $this->logger->expects(self::once())->method('warning')->with(
            self::anything(),
            ['order_id' => 3, 'payment_id' => 7, 'payplug_payment_id' => 'pay_old'],
        );

        $this->assertRefused(503, 'payment_status_unavailable');
    }

    private function expectPaymentLeftUntouched(PaymentInterface&MockObject $payment): void
    {
        $this->apiClientFactory->expects(self::never())->method('createForPaymentMethod');
        $this->expectNothingSaved($payment);
    }

    private function expectNothingSaved(PaymentInterface&MockObject $payment): void
    {
        $payment->expects(self::never())->method('setMethod');
        $payment->expects(self::never())->method('setDetails');
        $this->entityManager->expects(self::never())->method('flush');
    }

    private function givenCartOnChannel(
        string $channelCode,
        string $paymentState = PaymentInterface::STATE_CART,
        string $orderPaymentState = OrderPaymentStates::STATE_CART,
    ): PaymentInterface&MockObject {
        $payment = $this->payment($paymentState);
        $this->cartContext->method('getCart')->willReturn($this->order($channelCode, $payment, $orderPaymentState));

        return $payment;
    }

    private function payment(string $state): PaymentInterface&MockObject
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(7);
        $payment->method('getState')->willReturn($state);

        return $payment;
    }

    private function order(
        string $channelCode,
        PaymentInterface $lastPayment,
        string $paymentState,
    ): OrderInterface&MockObject {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($channelCode);

        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(3);
        $order->method('getLastPayment')->willReturn($lastPayment);
        $order->method('getPaymentState')->willReturn($paymentState);
        $order->method('getChannel')->willReturn($channel);

        return $order;
    }

    private function payPlugPaymentMethod(
        string $channelCode,
        bool $enabled = true,
        string $factoryName = PayPlugGatewayFactory::FACTORY_NAME,
    ): PaymentMethodInterface&MockObject {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);

        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn($channelCode);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('isEnabled')->willReturn($enabled);
        $paymentMethod->method('getChannels')->willReturn(new ArrayCollection([$channel]));

        return $paymentMethod;
    }
}
