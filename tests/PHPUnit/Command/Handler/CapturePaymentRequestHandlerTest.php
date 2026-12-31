<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use ArrayObject;
use Payplug\Exception\BadRequestException;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\CanSaveCardCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Command\CapturePaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\CapturePaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayload;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfigurationRefresherInterface;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproRefreshResult;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproRefusalClassifier;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProvider;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProviderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\FinalUrlProviderInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Model\Shipment;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

final class CapturePaymentRequestHandlerTest extends TestCase
{
    private const COUNTRY_REFUSAL = '{"object":"error","message":"The parameters you sent are invalid.","details":{"billing":{"country":"Not available for this country."}}}';

    private const POSTCODE_REFUSAL = '{"object":"error","message":"The parameters you sent are invalid.","details":{"billing":{"postcode":"Invalid postcode."}}}';

    private const RETRY_URL = 'https://shop.test/en_US/order/token123';

    private const AFTER_PAY_URL = 'https://shop.test/after-pay/hash';

    private const HASH = '0198c0de-0000-7000-8000-000000000001';

    private const PLUGIN_RETURN_URL = 'https://shop.test/payplug/payment-requests/' . self::HASH . '/return';

    private const FRONT_RETURN_URL = 'http://localhost:3010/retour.html?result=return';

    private const FRONT_CANCEL_URL = 'http://localhost:3010/retour.html?result=cancel';

    private PaymentRequestProviderInterface&MockObject $paymentRequestProvider;

    private StateMachineInterface&MockObject $stateMachine;

    private PayPlugApiClientInterface&MockObject $client;

    private PproConfigurationRefresherInterface&MockObject $refresher;

    private FinalUrlProviderInterface&MockObject $finalUrlProvider;

    private LoggerInterface&MockObject $logger;

    private RequestStack $requestStack;

    private Security&MockObject $security;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private PayPlugApiClientFactoryInterface&MockObject $clientFactory;

    private PayPlugPaymentDataCreator&MockObject $dataCreator;

    private UrlProviderInterface&MockObject $afterPayUrlProvider;

    private UrlGeneratorInterface&MockObject $urlGenerator;

    private CapturePaymentRequestHandler $handler;

    protected function setUp(): void
    {
        $this->paymentRequestProvider = $this->createMock(PaymentRequestProviderInterface::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->client = $this->createMock(PayPlugApiClientInterface::class);
        $this->refresher = $this->createMock(PproConfigurationRefresherInterface::class);
        $this->finalUrlProvider = $this->createMock(FinalUrlProviderInterface::class);
        $this->finalUrlProvider->method('getUrl')->willReturn(self::RETRY_URL);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->requestStack = new RequestStack();
        $this->security = $this->createMock(Security::class);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);

        $this->clientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $this->clientFactory->method('createForPaymentMethod')->willReturn($this->client);

        $this->dataCreator = $this->createMock(PayPlugPaymentDataCreator::class);
        $this->dataCreator->method('create')->willReturn(new ArrayObject(['amount' => 1000, 'currency' => 'EUR']));

        $this->afterPayUrlProvider = $this->createMock(UrlProviderInterface::class);
        $this->afterPayUrlProvider->method('getUrl')->willReturn(self::AFTER_PAY_URL);

        $this->urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $this->urlGenerator->method('generate')->willReturn(self::PLUGIN_RETURN_URL);

        $this->handler = $this->handler();
    }

    private function handler(
        bool $withShop = true,
        ?ReturnUrlProviderInterface $returnUrlProvider = null,
        ?PayPlugPaymentDataCreator $dataCreator = null,
    ): CapturePaymentRequestHandler
    {
        $frontUrlResolver = new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['http://localhost:3010/']]));

        return new CapturePaymentRequestHandler(
            $this->paymentRequestProvider,
            $this->stateMachine,
            $this->clientFactory,
            $dataCreator ?? $this->dataCreator,
            $returnUrlProvider ?? new ReturnUrlProvider(
                $this->urlGenerator,
                $withShop ? $this->afterPayUrlProvider : null,
                $withShop ? $this->finalUrlProvider : null,
            ),
            $frontUrlResolver,
            $this->logger,
            $this->refresher,
            new PproRefusalClassifier(),
            $this->requestStack,
            new PaymentRequestPayloadReader(),
            new CheckoutSessionReader($this->requestStack, $this->security),
        );
    }

    /**
     * The real creator, with one-click enabled and no customer context, as in a messenger worker.
     */
    private function useTheRealDataCreator(): void
    {
        $canSaveCardChecker = $this->createMock(CanSaveCardCheckerInterface::class);
        $featureChecker = $this->createMock(PayplugFeatureChecker::class);
        $featureChecker->method('isOneClickEnabled')->willReturn(true);
        $urlGenerator = $this->createMock(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('https://shop.test/notify');

        $this->handler = $this->handler(dataCreator: new PayPlugPaymentDataCreator(
            $canSaveCardChecker,
            new SavedCardAccessChecker($this->payplugCardRepository, $featureChecker),
            new CheckoutSessionReader($this->requestStack),
            $featureChecker,
            $urlGenerator,
        ));
    }

    public function testCountryRefusalOnPproRefreshesAndRedirectsToOrderPage(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        // The bus's doctrine_transaction middleware flushes once the handler returns.
        $this->refresher->expects(self::once())->method('refreshIfStale')->with($paymentRequest->getMethod(), false)->willReturn(new PproRefreshResult(true, true));
        $this->finalUrlProvider->expects(self::once())->method('getUrl')->with($paymentRequest->getPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->logger->expects(self::once())->method('info');
        $this->logger->expects(self::never())->method('error');

        ($this->handler)(new CapturePaymentRequest('hash'));

        $data = $paymentRequest->getResponseData();
        self::assertSame(self::RETRY_URL, $data['redirect_url']);
        self::assertSame('payplug_sylius_payplug_plugin.error.ppro_not_available', $data['error']);
        self::assertSame('error', $data['object']);
    }

    public function testAmountRefusalOnPproIsHandledTheSameWay(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', '{"details":{"amount":"Too low."}}', 400));
        $this->refresher->expects(self::once())->method('refreshIfStale')->willReturn(new PproRefreshResult(true));
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(self::RETRY_URL, $paymentRequest->getResponseData()['redirect_url']);
    }

    public function testFlashIsAddedWhenASessionExists(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);

        $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(new PproRefreshResult(true));

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(
            ['payplug_sylius_payplug_plugin.error.ppro_not_available'],
            $request->getSession()->getFlashBag()->peek('error'),
        );
    }

    public function testNoFlashAndNoErrorWithoutASession(): void
    {
        $this->requestStack->push(new Request());
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(new PproRefreshResult(true));

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(self::RETRY_URL, $paymentRequest->getResponseData()['redirect_url']);
    }

    /**
     * A decoupled frontend gets `redirect_url` and `error` in the response data; a flash would stay
     * in its session and show up later on an unrelated page.
     *
     * @dataProvider headlessRequests
     */
    public function testNoFlashForAHeadlessRequest(Request $request): void
    {
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(new PproRefreshResult(true));

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([], $request->getSession()->getFlashBag()->peekAll());
        self::assertSame('payplug_sylius_payplug_plugin.error.ppro_not_available', $paymentRequest->getResponseData()['error']);
    }

    /**
     * @return iterable<string, array{0: Request}>
     */
    public static function headlessRequests(): iterable
    {
        $json = new Request();
        $json->setRequestFormat('json');
        yield 'JSON request format' => [$json];

        yield 'XHR request' => [new Request([], [], [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])];

        yield 'stateless route' => [new Request([], [], ['_stateless' => true])];
    }

    public function testRefusalLogSaysWhetherTheLimitsWereRefreshed(): void
    {
        $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(PproRefreshResult::notRefreshed());
        $this->logger->expects(self::once())->method('info')->with(
            self::anything(),
            self::callback(static fn (array $context): bool => false === $context['limits_refreshed']),
        );

        ($this->handler)(new CapturePaymentRequest('hash'));
    }

    public function testRefresherFailureStillRedirects(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(PproRefreshResult::notRefreshed());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(self::RETRY_URL, $paymentRequest->getResponseData()['redirect_url']);
    }

    public function testOtherHttpExceptionKeepsTodaysBehaviour(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::POSTCODE_REFUSAL, 400));
        $this->refresher->expects(self::never())->method('refreshIfStale');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->logger->expects(self::once())->method('error');

        ($this->handler)(new CapturePaymentRequest('hash'));

        $data = $paymentRequest->getResponseData();
        self::assertArrayNotHasKey('redirect_url', $data);
        self::assertArrayNotHasKey('error', $data);
        self::assertSame(['billing' => ['postcode' => 'Invalid postcode.']], $data['details']);
    }

    public function testNonPproFactoryNeverRefreshes(): void
    {
        $paymentRequest = $this->paymentRequest(ApplePayGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->expects(self::never())->method('refreshIfStale');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertArrayNotHasKey('redirect_url', $paymentRequest->getResponseData());
    }

    /**
     * A refusal whose body is not JSON (a proxy error page, an empty body) still fails the payment
     * request cleanly instead of breaking on the response data.
     */
    public function testNonJsonRefusalBodyFailsThePaymentRequest(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad gateway', '<html>502</html>', 502));
        $this->refresher->expects(self::never())->method('refreshIfStale');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([], $paymentRequest->getResponseData());
    }

    public function testHappyPathUnchanged(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willReturn(PayplugPayment::fromAttributes([
            'id' => 'pay_123',
            'hosted_payment' => ['payment_url' => 'https://secure.payplug.com/pay/123'],
        ]));
        $this->refresher->expects(self::never())->method('refreshIfStale');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('https://secure.payplug.com/pay/123', $paymentRequest->getResponseData()['redirect_url']);
        self::assertSame('pay_123', $paymentRequest->getPayment()->getDetails()['payment_id']);
    }

    /**
     * Without a front URL, PayPlug gets the Shop after-pay URL as before; the cancel URL is that URL
     * with `?status=canceled` (it was `?&status=canceled`, parsed the same way).
     */
    public function testWithoutFrontUrlPayplugGetsTheShopAfterPayUrls(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->expects(self::once())->method('createPayment')->with([
            'amount' => 1000,
            'currency' => 'EUR',
            'hosted_payment' => [
                'return_url' => self::AFTER_PAY_URL,
                'cancel_url' => self::AFTER_PAY_URL . '?status=canceled',
            ],
        ])->willReturn($this->createdPayment());

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([
            'amount' => 1000,
            'currency' => 'EUR',
            'hosted_payment' => [
                'return_url' => self::AFTER_PAY_URL,
                'cancel_url' => self::AFTER_PAY_URL . '?status=canceled',
            ],
        ], $paymentRequest->getPayload());
    }

    public function testANullReturnUrlIsHandledAsIfItWasNotSent(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, ['return_url' => null, 'cancel_url' => null]);
        $this->client->expects(self::once())->method('createPayment')->with(self::callback(
            static fn (array $data): bool => self::AFTER_PAY_URL === $data['hosted_payment']['return_url'],
        ))->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));

        $payload = $paymentRequest->getPayload();
        self::assertIsArray($payload);
        self::assertArrayNotHasKey('return_url', $payload);
        self::assertArrayNotHasKey('cancel_url', $payload);
    }

    public function testWithAFrontUrlPayplugReturnsThroughThePluginRouteAndThePayloadKeepsTheFrontUrls(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, [
            'return_url' => self::FRONT_RETURN_URL,
            'cancel_url' => self::FRONT_CANCEL_URL,
        ]);
        $this->afterPayUrlProvider->expects(self::never())->method('getUrl');
        $this->client->expects(self::once())->method('createPayment')->with(self::callback(
            static fn (array $data): bool => [
                'return_url' => self::PLUGIN_RETURN_URL,
                'cancel_url' => self::PLUGIN_RETURN_URL . '?status=canceled',
            ] === $data['hosted_payment'] && !isset($data['return_url']),
        ))->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));

        $payload = $paymentRequest->getPayload();
        self::assertIsArray($payload);
        self::assertSame(self::FRONT_RETURN_URL, $payload['return_url']);
        self::assertSame(self::FRONT_CANCEL_URL, $payload['cancel_url']);
        self::assertSame(self::PLUGIN_RETURN_URL, $payload['hosted_payment']['return_url']);
        self::assertSame('https://secure.payplug.com/pay/123', $paymentRequest->getResponseData()['redirect_url']);
    }

    public function testWithAFrontUrlAndNoShopBundleThePaymentIsCreated(): void
    {
        $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, ['return_url' => self::FRONT_RETURN_URL]);
        $this->client->expects(self::once())->method('createPayment')->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler(withShop: false))(new CapturePaymentRequest('hash'));
    }

    /**
     * @dataProvider rejectedFrontUrls
     *
     * @param array<string, mixed> $payload
     */
    public function testARejectedFrontUrlFailsThePaymentRequestBeforeAnyPayplugCall(array $payload, string $field): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, $payload);
        $this->clientFactory->expects(self::never())->method('createForPaymentMethod');
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->logger->expects(self::once())->method('warning');

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(
            ['error' => 'payplug_sylius_payplug_plugin.error.invalid_return_url', 'field' => $field],
            $paymentRequest->getResponseData(),
        );
        self::assertSame([], $paymentRequest->getPayment()->getDetails());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function rejectedFrontUrls(): iterable
    {
        yield 'off-allowlist host' => [['return_url' => 'https://example.org/'], 'return_url'];
        yield 'near subdomain' => [['return_url' => 'http://localhost.evil.com:3010/retour.html'], 'return_url'];
        yield 'javascript scheme' => [['return_url' => 'javascript:alert(1)'], 'return_url'];
        yield 'relative URL' => [['return_url' => '/retour.html'], 'return_url'];
        yield 'off-allowlist cancel URL' => [['return_url' => self::FRONT_RETURN_URL, 'cancel_url' => 'https://example.org/'], 'cancel_url'];
    }

    public function testAFrontUrlOnAChannelWithoutAllowlistIsRejected(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, ['return_url' => self::FRONT_RETURN_URL], 'WEB_US');
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payplug_sylius_payplug_plugin.error.invalid_return_url', $paymentRequest->getResponseData()['error']);
    }

    public function testARejectedFrontUrlIsAlsoRefusedForAnAlreadyCreatedPayment(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, ['return_url' => 'https://example.org/']);
        $paymentRequest->getPayment()->setDetails([
            'status' => PayPlugApiClientInterface::STATUS_CREATED,
            'factory_name' => WeroGatewayFactory::FACTORY_NAME,
            'payment_id' => 'pay_123',
        ]);
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payplug_sylius_payplug_plugin.error.invalid_return_url', $paymentRequest->getResponseData()['error']);
    }

    public function testWithoutFrontUrlNorShopBundleThePaymentRequestFailsWithoutAPayment(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->clientFactory->expects(self::never())->method('createForPaymentMethod');
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler(withShop: false))(new CapturePaymentRequest('hash'));

        self::assertSame(
            ['error' => 'payplug_sylius_payplug_plugin.error.invalid_return_url', 'field' => 'return_url'],
            $paymentRequest->getResponseData(),
        );
        self::assertSame([], $paymentRequest->getPayment()->getDetails());
    }

    /**
     * @dataProvider withAndWithoutShopBundle
     */
    public function testPproRefusalWithAFrontUrlRedirectsToTheFrontReturnUrl(bool $withShop): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, [
            'return_url' => self::FRONT_RETURN_URL,
            'cancel_url' => self::FRONT_CANCEL_URL,
        ]);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(new PproRefreshResult(true));
        $this->finalUrlProvider->expects(self::never())->method('getUrl');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler($withShop))(new CapturePaymentRequest('hash'));

        $data = $paymentRequest->getResponseData();
        self::assertSame(self::FRONT_RETURN_URL . '&payplug_status=failed', $data['redirect_url']);
        self::assertSame('payplug_sylius_payplug_plugin.error.ppro_not_available', $data['error']);
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function withAndWithoutShopBundle(): iterable
    {
        yield 'with the ShopBundle' => [true];
        yield 'without the ShopBundle' => [false];
    }

    public function testPproRefusalWithoutFrontUrlNorShopBundleHasNoRedirectUrl(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $returnUrlProvider = $this->createMock(ReturnUrlProviderInterface::class);
        $returnUrlProvider->method('getReturnUrl')->willReturn(self::AFTER_PAY_URL);
        $returnUrlProvider->method('getCancelUrl')->willReturn(self::AFTER_PAY_URL);
        $returnUrlProvider->method('getFinalUrl')->willReturn(null);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(new PproRefreshResult(true));
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler(returnUrlProvider: $returnUrlProvider))(new CapturePaymentRequest('hash'));

        $data = $paymentRequest->getResponseData();
        self::assertArrayNotHasKey('redirect_url', $data);
        self::assertSame('payplug_sylius_payplug_plugin.error.ppro_not_available', $data['error']);
    }

    /**
     * The installment choice sent in the payload is the one PayPlug receives.
     */
    public function testOneyX4PayloadIsTheChoiceSentToPayplug(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(OneyGatewayFactory::FACTORY_NAME, ['oney_payment_choice' => 'oney_x4_with_fees']);
        $this->client->expects(self::once())->method('createPayment')
            ->with(self::callback(static fn (array $data): bool => 'oney_x4_with_fees' === $data['payment_method']))
            ->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('pay_123', $paymentRequest->getPayment()->getDetails()['payment_id']);
    }

    public function testOneyWithoutChoiceAndWithoutSessionFailsWithoutCallingPayplug(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(OneyGatewayFactory::FACTORY_NAME, null);
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payload.oney_choice_required', $paymentRequest->getResponseData()['error']);
    }

    public function testOneyChoiceNotOfferedByTheMethodFeesForFailsWithoutCallingPayplug(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(OneyGatewayFactory::FACTORY_NAME, ['oney_payment_choice' => 'oney_x4_with_fees']);
        $paymentRequest->getMethod()?->getGatewayConfig()?->setConfig(['fees_for' => 'merchant']);
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([
            'error' => 'payload.invalid_value',
            'violations' => [['code' => 'payload.invalid_value', 'path' => 'payload.oney_payment_choice']],
        ], $paymentRequest->getResponseData());
    }

    public function testOneyChoiceOfferedByTheMethodFeesForIsSentToPayplug(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(OneyGatewayFactory::FACTORY_NAME, ['oney_payment_choice' => 'oney_x3_without_fees']);
        $paymentRequest->getMethod()?->getGatewayConfig()?->setConfig(['fees_for' => 'merchant']);
        $this->client->expects(self::once())->method('createPayment')
            ->with(self::callback(static fn (array $data): bool => 'oney_x3_without_fees' === $data['payment_method']))
            ->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));
    }

    /**
     * A Twig checkout lands back on the order page: the refusal is shown there.
     */
    public function testRefusedPayloadAddsTheGenericErrorFlashOnTwig(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);
        $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['foo' => 'bar']);
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(
            ['payplug_sylius_payplug_plugin.error.api_unknow_error'],
            $request->getSession()->getFlashBag()->peek('error'),
        );
    }

    /**
     * @dataProvider headlessRequests
     */
    public function testRefusedPayloadAddsNoFlashForAHeadlessRequest(Request $request): void
    {
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['foo' => 'bar']);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([], $request->getSession()->getFlashBag()->peekAll());
        self::assertSame('payload.unknown_key', $paymentRequest->getResponseData()['error']);
    }

    /**
     * An html request on a stateless firewall (a Shop API client asking for text/html) must not
     * touch the session: the session here throws as soon as it is used.
     */
    public function testRefusedPayloadOnAStatelessFirewallTouchesNoSession(): void
    {
        $this->pushStatelessFirewallRequest();
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['foo' => 'bar']);
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payload.unknown_key', $paymentRequest->getResponseData()['error']);
    }

    public function testPproRefusalOnAStatelessFirewallTouchesNoSession(): void
    {
        $this->pushStatelessFirewallRequest();
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME);
        $this->client->method('createPayment')->willThrowException(new BadRequestException('Bad request', self::COUNTRY_REFUSAL, 400));
        $this->refresher->method('refreshIfStale')->willReturn(new PproRefreshResult(true));

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payplug_sylius_payplug_plugin.error.ppro_not_available', $paymentRequest->getResponseData()['error']);
    }

    private function pushStatelessFirewallRequest(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage(), usageReporter: static function (): void {
            throw new \LogicException('Session used on a stateless request.');
        }));
        $this->requestStack->push($request);
        $this->security->method('getFirewallConfig')->willReturn(new FirewallConfig('api_shop', 'user_checker', stateless: true));
    }

    public function testRefusedPayloadInAWorkerAddsNoFlash(): void
    {
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['foo' => 'bar']);
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payload.unknown_key', $paymentRequest->getResponseData()['error']);
    }

    public function testSavedCardPayloadSendsTheCardAliasWithThePayerAsInitiator(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['payplug_card_choice' => '5']);
        $this->payplugCardRepository->method('find')->with(5)->willReturn($this->savedCardOf($paymentRequest));
        $this->client->expects(self::once())->method('createPayment')
            ->with(self::callback(static fn (array $data): bool => 'card_alias_5' === $data['payment_method'] && 'PAYER' === $data['initiator'] && false === $data['allow_save_card']))
            ->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));
    }

    public function testCardOfAnotherCustomerFailsThePaymentRequestWithoutCallingPayplug(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['payplug_card_choice' => '5']);
        $card = $this->savedCardOf($paymentRequest)->setCustomer(new Customer());
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);
        $this->logger->expects(self::once())->method('warning');
        $this->logger->expects(self::never())->method('error');

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([
            'error' => 'payload.card_not_available',
            'violations' => [['code' => 'payload.card_not_available', 'path' => 'payload.payplug_card_choice']],
        ], $paymentRequest->getResponseData());
        self::assertArrayNotHasKey('status', $paymentRequest->getPayment()->getDetails());
    }

    public function testInvalidPayloadFailsThePaymentRequestAndNeverCallsPayplug(): void
    {
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['payplug_card_choice' => '5', 'initiator' => 'MERCHANT']);
        $this->dataCreator->expects(self::never())->method('create');
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame('payload.unknown_key', $paymentRequest->getResponseData()['error']);
        self::assertSame([['code' => 'payload.unknown_key', 'path' => 'payload.initiator']], $paymentRequest->getResponseData()['violations']);
    }

    public function testPayloadIsNeverMergedIntoThePaymentDetails(): void
    {
        $this->useTheRealDataCreator();
        $paymentRequest = $this->paymentRequest(OneyGatewayFactory::FACTORY_NAME, ['oney_payment_choice' => 'oney_x4_with_fees']);
        $paymentRequest->getPayment()->setDetails(['existing' => 'kept']);
        $this->client->method('createPayment')->willReturn($this->createdPayment());

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame(
            ['existing', 'status', 'factory_name', 'payment_id', 'payplug_response', 'redirect_url'],
            array_keys($paymentRequest->getPayment()->getDetails()),
        );
    }

    public function testPayloadIsReadBeforeItIsReplacedByTheOutgoingBody(): void
    {
        $paymentRequest = $this->paymentRequest(OneyGatewayFactory::FACTORY_NAME, ['oney_payment_choice' => 'oney_x4_with_fees']);
        $this->dataCreator->expects(self::once())->method('create')
            ->with($paymentRequest->getPayment(), [], new PaymentRequestPayload(oneyPaymentChoice: 'oney_x4_with_fees'));
        $this->client->method('createPayment')->willReturn($this->createdPayment());

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertArrayHasKey('hosted_payment', $paymentRequest->getPayload());
    }

    public function testAnEmptyPayloadBuildsThePaymentAsBefore(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, null);
        $this->dataCreator->expects(self::once())->method('create')
            ->with($paymentRequest->getPayment(), [], PaymentRequestPayload::empty());
        $this->client->method('createPayment')->willReturn($this->createdPayment());
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));
    }

    /**
     * A replayed message finds the payload already replaced by the outgoing body, which the
     * payload contract would reject: the payment already created is returned without reading it.
     */
    public function testReplayedPaymentRequestDoesNotReadTheReplacedPayload(): void
    {
        $paymentRequest = $this->paymentRequest(PayPlugGatewayFactory::FACTORY_NAME, ['amount' => 1000, 'payment_method' => 'card_alias_5', 'hosted_payment' => []]);
        $paymentRequest->getPayment()->setDetails([
            'status' => PayPlugApiClientInterface::STATUS_CREATED,
            'factory_name' => PayPlugGatewayFactory::FACTORY_NAME,
            'payment_id' => 'pay_123',
        ]);
        $this->dataCreator->expects(self::never())->method('create');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_COMPLETE);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertTrue($paymentRequest->getResponseData()['retry']);
    }

    /**
     * Handled again before any PayPlug payment exists, a payment request whose payload was
     * replaced by the outgoing body (and the front URLs) is refused explicitly: the body is not a
     * shopper payload, and nothing is sent to PayPlug.
     */
    public function testReplacedPayloadOfAPaymentNotCreatedIsRefusedWithoutCallingPayplug(): void
    {
        $paymentRequest = $this->paymentRequest(WeroGatewayFactory::FACTORY_NAME, [
            'amount' => 1000,
            'currency' => 'EUR',
            'hosted_payment' => ['return_url' => self::PLUGIN_RETURN_URL, 'cancel_url' => self::PLUGIN_RETURN_URL . '?status=canceled'],
            'return_url' => self::FRONT_RETURN_URL,
        ]);
        $this->dataCreator->expects(self::never())->method('create');
        $this->client->expects(self::never())->method('createPayment');
        $this->expectTransition(PaymentRequestTransitions::TRANSITION_FAIL);

        ($this->handler)(new CapturePaymentRequest('hash'));

        self::assertSame([
            'error' => 'payload.unknown_key',
            'violations' => [
                ['code' => 'payload.unknown_key', 'path' => 'payload.amount'],
                ['code' => 'payload.unknown_key', 'path' => 'payload.currency'],
                ['code' => 'payload.unknown_key', 'path' => 'payload.hosted_payment'],
            ],
        ], $paymentRequest->getResponseData());
        self::assertSame([], $paymentRequest->getPayment()->getDetails());
    }

    private function createdPayment(): PayplugPayment
    {
        return PayplugPayment::fromAttributes([
            'id' => 'pay_123',
            'hosted_payment' => ['payment_url' => 'https://secure.payplug.com/pay/123'],
        ]);
    }

    private function savedCardOf(PaymentRequest $paymentRequest): Card
    {
        /** @var Payment $payment */
        $payment = $paymentRequest->getPayment();
        /** @var Order $order */
        $order = $payment->getOrder();
        /** @var Customer $customer */
        $customer = $order->getCustomer();
        /** @var PaymentMethod $method */
        $method = $payment->getMethod();

        return (new Card())->setExternalId('card_alias_5')->setCustomer($customer)->setPaymentMethod($method);
    }

    private function expectTransition(string $transition): void
    {
        $this->stateMachine->expects(self::once())->method('apply')->with(
            self::isInstanceOf(PaymentRequest::class),
            PaymentRequestTransitions::GRAPH,
            $transition,
        );
    }

    private function paymentRequest(
        string $factoryName,
        mixed $payload = null,
        string $channelCode = 'WEB_FR',
    ): PaymentRequest
    {
        $channel = new Channel();
        $channel->setCode($channelCode);
        $order = new Order();
        $order->setChannel($channel);

        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factoryName);
        $gatewayConfig->setGatewayName($factoryName);

        $method = new PaymentMethod();
        $method->setCode($factoryName);
        $method->setGatewayConfig($gatewayConfig);

        $customer = new Customer();
        $customer->setEmail('shopper@example.com');
        $address = new Address();
        $address->setCountryCode('FR');
        $order->setCustomerWithAuthorization($customer);
        $order->setBillingAddress($address);
        $order->setShippingAddress($address);
        $order->addShipment(new Shipment());

        $payment = new Payment();
        $payment->setMethod($method);
        $payment->setAmount(1000);
        $payment->setCurrencyCode('EUR');
        $order->addPayment($payment);

        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setPayload($payload);
        (new \ReflectionProperty(PaymentRequest::class, 'hash'))->setValue($paymentRequest, Uuid::fromString(self::HASH));
        $this->paymentRequestProvider->method('provide')->willReturn($paymentRequest);

        return $paymentRequest;
    }
}
