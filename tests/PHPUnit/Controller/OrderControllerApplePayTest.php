<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller;

use Doctrine\Persistence\ObjectManager;
use PayPlug\SyliusPayPlugPlugin\Controller\OrderController;
use PayPlug\SyliusPayPlugPlugin\Provider\Payment\ApplePayPaymentProvider;
use PayPlug\SyliusPayPlugPlugin\Url\ApplePayReturnUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PHPUnit\Framework\MockObject\MockObject;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\ResourceBundle\Controller\AuthorizationCheckerInterface;
use Sylius\Bundle\ResourceBundle\Controller\EventDispatcherInterface;
use Sylius\Bundle\ResourceBundle\Controller\FlashHelperInterface;
use Sylius\Bundle\ResourceBundle\Controller\NewResourceFactoryInterface;
use Sylius\Bundle\ResourceBundle\Controller\ParametersParser;
use Sylius\Bundle\ResourceBundle\Controller\RedirectHandlerInterface;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfiguration;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfigurationFactory;
use Sylius\Bundle\ResourceBundle\Controller\ResourceDeleteHandlerInterface;
use Sylius\Bundle\ResourceBundle\Controller\ResourceFormFactoryInterface;
use Sylius\Bundle\ResourceBundle\Controller\ResourcesCollectionProviderInterface;
use Sylius\Bundle\ResourceBundle\Controller\ResourceUpdateHandlerInterface;
use Sylius\Bundle\ResourceBundle\Controller\SingleResourceProvider;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\OrderCheckoutStates;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Sylius\Resource\Exception\UpdateHandlingException;
use Sylius\Resource\Factory\FactoryInterface;
use Sylius\Resource\Metadata\MetadataInterface;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;
use Webmozart\Assert\Assert;

/**
 * Drives the Apple Pay actions through the real Sylius request configuration and resource lookup,
 * with the routes as compiled by tests/TestApplication, so the order is resolved exactly as in the
 * shop. No database access: the order repository is a mock.
 */
final class OrderControllerApplePayTest extends KernelTestCase
{
    private const ORDER_TOKEN = 'the-order-token';

    private const APPLE_TOKEN_DATA = 'APPLE_PAYMENT_DATA_BLOB';

    private const FRONT_RETURN_URL = 'https://front.test/apple-pay/return';

    private const ACTIONS = [
        'prepare' => ['payplug_shop_checkout_apple_prepare', 'initiateApplePaySessionAction'],
        'complete' => ['payplug_shop_checkout_apple_confirm', 'confirmApplePayPaymentAction'],
        'cancel' => ['payplug_shop_checkout_apple_cancel', 'cancelApplePaySessionAction'],
    ];

    private static ?RouteCollection $routes = null;

    private RepositoryInterface&MockObject $orderRepository;

    private ObjectManager&MockObject $manager;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    private ApplePayPaymentProvider&MockObject $applePayPaymentProvider;

    private StateMachineInterface&MockObject $stateMachine;

    private ResourceUpdateHandlerInterface&MockObject $resourceUpdateHandler;

    /** @var array<string, ResourceControllerEvent> events returned by the dispatcher instead of an empty one, keyed pre/post/initialize */
    private array $events = [];

    private RecordingLogger $logger;

    private InMemoryStore $lockStore;

    /** @var list<LockInterface> locks created by the controller, kept alive so that only an explicit release() frees them */
    private array $controllerLocks = [];

    private OrderController $controller;

    public static function setUpBeforeClass(): void
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        self::$routes = $router->getRouteCollection();
        self::ensureKernelShutdown();
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected function setUp(): void
    {
        $this->orderRepository = $this->createMock(RepositoryInterface::class);
        $this->manager = $this->createMock(ObjectManager::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcher->method('dispatchPreEvent')->willReturnCallback(fn (string $name, RequestConfiguration $configuration, $resource) => $this->events['pre'] ?? new ResourceControllerEvent($resource));
        $this->eventDispatcher->method('dispatchPostEvent')->willReturnCallback(fn (string $name, RequestConfiguration $configuration, $resource) => $this->events['post'] ?? new ResourceControllerEvent($resource));
        $this->eventDispatcher->method('dispatchInitializeEvent')->willReturnCallback(fn (string $name, RequestConfiguration $configuration, $resource) => $this->events['initialize'] ?? new ResourceControllerEvent($resource));
        $this->resourceUpdateHandler = $this->createMock(ResourceUpdateHandlerInterface::class);
        $this->applePayPaymentProvider = $this->createMock(ApplePayPaymentProvider::class);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->logger = new RecordingLogger();

        $metadata = $this->createMock(MetadataInterface::class);
        $metadata->method('getApplicationName')->willReturn('sylius');
        $metadata->method('getName')->willReturn('order');
        $metadata->method('getHumanizedName')->willReturn('order');

        $this->controller = new OrderController(
            $metadata,
            new RequestConfigurationFactory(
                new ParametersParser(new Container(), new ExpressionLanguage()),
                RequestConfiguration::class,
            ),
            null,
            $this->orderRepository,
            $this->createMock(FactoryInterface::class),
            $this->createMock(NewResourceFactoryInterface::class),
            $this->manager,
            new SingleResourceProvider(),
            $this->createMock(ResourcesCollectionProviderInterface::class),
            $this->createMock(ResourceFormFactoryInterface::class),
            $this->createMock(RedirectHandlerInterface::class),
            $this->createMock(FlashHelperInterface::class),
            $this->createMock(AuthorizationCheckerInterface::class),
            $this->eventDispatcher,
            null,
            $this->resourceUpdateHandler,
            $this->createMock(ResourceDeleteHandlerInterface::class),
        );
        $this->controller->stateMachineAbstraction = $this->stateMachine;
        $this->controller->applePayPaymentProvider = $this->applePayPaymentProvider;
        $this->controller->applePayReturnUrlResolver = new ApplePayReturnUrlResolver(
            new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['https://front.test/']])),
        );
        $this->lockStore = new InMemoryStore();
        $controllerLocks = &$this->controllerLocks;
        $this->controller->lockFactory = new class($this->lockStore, $controllerLocks) extends LockFactory {
            /** @param list<LockInterface> $locks */
            public function __construct(PersistingStoreInterface $store, private array &$locks)
            {
                parent::__construct($store);
            }

            public function createLock(
                string $resource,
                ?float $ttl = 300.0,
                bool $autoRelease = true,
            ): SharedLockInterface {
                $lock = parent::createLock($resource, $ttl, $autoRelease);
                Assert::isInstanceOf($lock, SharedLockInterface::class);
                $this->locks[] = $lock;

                return $lock;
            }
        };
        $this->controller->logger = $this->logger;

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $parameters): string => '/' . $route . '?' . http_build_query($parameters),
        );
        $container = new Container();
        $container->set('router', $urlGenerator);
        $this->controller->setContainer($container);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actions(): iterable
    {
        foreach (array_keys(self::ACTIONS) as $action) {
            yield $action => [$action];
        }
    }

    /**
     * The order token, not the sequential order id, is what grants access to the order: it is
     * unguessable and only rendered to the shopper who owns the cart, as for Sylius's own
     * order page (sylius_shop_order_show).
     *
     * @dataProvider actions
     */
    public function testTheRouteAddressesTheOrderByItsToken(string $action): void
    {
        $route = $this->route($action);

        self::assertStringEndsWith('/{tokenValue}', $route->getPath());
        self::assertStringNotContainsString('{id}', $route->getPath());
        self::assertSame(['POST'], $route->getMethods());
        self::assertSame(
            ['method' => 'findOneBy', 'arguments' => [['tokenValue' => '$tokenValue']]],
            $route->getDefault('_sylius')['repository'] ?? null,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actionsWithAMethodOtherThanPost(): iterable
    {
        foreach (array_keys(self::ACTIONS) as $action) {
            foreach (['GET', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
                yield $action . ' ' . $method => [$action, $method];
            }
        }
    }

    /**
     * The three actions change the order and its payment, so a link, a prefetch or a request
     * from another site must not reach them.
     *
     * @dataProvider actionsWithAMethodOtherThanPost
     */
    public function testAMethodOtherThanPostIsRefusedByTheRouter(string $action, string $method): void
    {
        try {
            $this->matcher($method)->match($this->path($action));
            self::fail(sprintf('A %s request matched the "%s" route.', $method, self::ACTIONS[$action][0]));
        } catch (MethodNotAllowedException $exception) {
            self::assertSame(['POST'], $exception->getAllowedMethods());
        }
    }

    /**
     * @dataProvider actions
     */
    public function testAPostMatchesTheRoute(string $action): void
    {
        $parameters = $this->matcher('POST')->match($this->path($action));

        self::assertSame(self::ACTIONS[$action][0], $parameters['_route']);
        self::assertSame(self::ORDER_TOKEN, $parameters['tokenValue']);
        self::assertStringEndsWith('::' . self::ACTIONS[$action][1], (string) $parameters['_controller']);
    }

    /**
     * Goes through the router listener of the kernel with the router of tests/TestApplication: this
     * is where a request is answered 405, before the firewall and the controller run.
     *
     * @dataProvider actionsWithAMethodOtherThanPost
     */
    public function testAMethodOtherThanPostIsAnswered405WithPostAsTheOnlyAllowedMethod(
        string $action,
        string $method,
    ): void {
        $kernel = self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $request = Request::create($this->path($action), $method);

        try {
            (new RouterListener($router, new RequestStack()))->onKernelRequest(
                new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST),
            );
            self::fail(sprintf('A %s request reached the "%s" route.', $method, self::ACTIONS[$action][0]));
        } catch (HttpException $exception) {
            self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $exception->getStatusCode());
            self::assertSame(['Allow' => 'POST'], $exception->getHeaders());
        }
    }

    /**
     * A caller who does not hold the order's token (another shopper, or someone enumerating
     * order ids) gets a 404, and nothing is sent to PayPlug or written for that order.
     *
     * @dataProvider actions
     */
    public function testACallerWithoutTheOrderTokenIsRefusedAndChangesNothing(string $action): void
    {
        $this->orderRepository->expects(self::never())->method('find');
        $this->orderRepository->expects(self::once())
            ->method('findOneBy')
            ->with(['tokenValue' => 'not-the-order-token'])
            ->willReturn(null);

        $this->expectNoSideEffect();

        $this->expectException(NotFoundHttpException::class);

        $this->call($action, 'not-the-order-token');
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function paidOrderFailureStatusCodes(): iterable
    {
        yield 'prepare' => ['prepare', 200];
        yield 'complete' => ['complete', 400];
        yield 'cancel' => ['cancel', 200];
    }

    /**
     * The Apple Pay sheet reads `data.responseToApple.status` and `data.returnUrl` from a JSON body:
     * an already paid order gets the action's usual failure answer, which sends the shopper to the
     * order page, and nothing is sent to PayPlug or written.
     *
     * @dataProvider paidOrderFailureStatusCodes
     */
    public function testPaidOrder_getsTheUsualJsonFailureAndChangesNothing(string $action, int $statusCode): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_PAID, OrderInterface::STATE_NEW));

        $this->expectNoSideEffect();

        $request = $this->request($action, self::ORDER_TOKEN);
        $response = $this->controller->{self::ACTIONS[$action][1]}($request);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame($statusCode, $response->getStatusCode());
        self::assertSame([
            'success' => false,
            'data' => [
                'returnUrl' => '/sylius_shop_order_show?tokenValue=' . self::ORDER_TOKEN . '&_locale=fr_FR',
                'responseToApple' => ['status' => 0],
            ],
        ], $this->json($response));
        self::assertSame([], $request->getSession()->getFlashBag()->peekAll());
        $this->assertNoLogHoldsTheOrderToken();
    }

    public function testPrepare_guestHoldingTheOrderToken_getsTheMerchantSession(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $this->givenOrder($order);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getDetails')->willReturn(['payment_id' => 'pay_test_123', 'merchant_session' => ['id' => 'session']]);
        $this->applePayPaymentProvider->expects(self::once())->method('provide')->with(self::anything(), $order)->willReturn($payment);
        $this->manager->expects(self::once())->method('flush');

        $response = $this->call('prepare', self::ORDER_TOKEN);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['success' => true, 'merchant_session' => ['id' => 'session']], $this->json($response));
    }

    /**
     * The JS reads `success` and `data.returnUrl` from a 200 response: the shopper is sent back to
     * the payment step. The cause of the failure must be in the logs, without the request payload,
     * the payment details or the shopper's data.
     */
    public function testPrepare_paymentCreationFails_logsTheCauseAndAnswersTheUsualFailure(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW);
        $this->givenOrder($order);

        $this->applePayPaymentProvider->method('provide')->willThrowException(new \LogicException('Apple Pay is not enabled'));
        $this->applePayPaymentProvider->expects(self::once())->method('cancel')->with($order);

        $response = $this->call('prepare', self::ORDER_TOKEN);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->json($response);
        self::assertFalse($body['success']);
        self::assertSame(0, $body['data']['responseToApple']['status']);
        self::assertSame('/sylius_shop_order_show?tokenValue=' . self::ORDER_TOKEN . '&_locale=fr_FR', $body['data']['returnUrl']);

        $errors = $this->logger->recordsWithLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('[Payplug] ApplePay prepare failed', $errors[0]['message']);
        self::assertSame([
            'order_id' => 42,
            'exception_class' => \LogicException::class,
            'code' => 0,
            'message' => 'Apple Pay is not enabled',
        ], $errors[0]['context']);
        $this->assertNoLogHoldsTheOrderToken();
    }

    public function testComplete_paidByApple_redirectsToTheThankYouPage(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $this->givenOrder($order);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getState')->willReturn(PaymentInterface::STATE_COMPLETED);
        $this->applePayPaymentProvider->expects(self::once())->method('patch')->with(self::anything(), $order)->willReturn($payment);

        $request = $this->request('complete', self::ORDER_TOKEN);
        $response = $this->controller->confirmApplePayPaymentAction($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'success' => true,
            'data' => [
                'returnUrl' => '/sylius_shop_order_thank_you?_locale=fr_FR',
                'responseToApple' => ['status' => 1],
            ],
        ], $this->json($response));
        self::assertSame(42, $request->getSession()->get('sylius_order_id'));
    }

    /**
     * The order token grants access to the order: the failure is logged with the order id and the
     * cause only, not the response that carries the token in its return URL.
     */
    public function testComplete_paymentNotCompleted_logsTheCauseWithoutTheOrderToken(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW);
        $this->givenOrder($order);

        $this->applePayPaymentProvider->method('patch')->willThrowException(new \RuntimeException('Refused'));

        $response = $this->call('complete', self::ORDER_TOKEN);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([
            'success' => false,
            'data' => [
                'returnUrl' => '/sylius_shop_order_show?tokenValue=' . self::ORDER_TOKEN . '&_locale=fr_FR',
                'responseToApple' => ['status' => 0],
                'errors' => 'Payment not completed',
            ],
        ], $this->json($response));
        self::assertStringNotContainsString('Refused', (string) $response->getContent());

        $errors = $this->logger->recordsWithLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('Could not complete ApplePay payment', $errors[0]['message']);
        self::assertSame([
            'order_id' => 42,
            'exception_class' => \RuntimeException::class,
            'code' => 0,
            'message' => 'Refused',
        ], $errors[0]['context']);
        $this->assertNoLogHoldsTheOrderToken();
    }

    public function testCancel_cancelsTheApplePayPaymentAndSendsTheShopperBack(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW);
        $this->givenOrder($order);

        $this->applePayPaymentProvider->expects(self::once())->method('cancel')->with($order);

        $response = $this->call('cancel', self::ORDER_TOKEN);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'success' => true,
            'data' => [
                'returnUrl' => '/sylius_shop_order_show?tokenValue=' . self::ORDER_TOKEN . '&_locale=fr_FR',
                'responseToApple' => ['status' => 1],
            ],
        ], $this->json($response));
        $this->assertNoLogHoldsTheOrderToken();
    }

    /**
     * @dataProvider actions
     */
    public function testStoppedPreEvent_nonHtmlRequest_throwsTheEventErrorAndChangesNothing(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $this->events['pre'] = $this->stoppedEvent();
        $this->expectNoProviderCallNorWrite();

        $request = $this->request($action, self::ORDER_TOKEN);
        $request->setRequestFormat('json');

        try {
            $this->controller->{self::ACTIONS[$action][1]}($request);
            self::fail('A stopped pre-update event must stop a non-HTML request.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
            self::assertSame('Stopped by a listener', $exception->getMessage());
        }
    }

    /**
     * @dataProvider actions
     */
    public function testStoppedPreEvent_withAResponse_answersThatResponseAndChangesNothing(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $eventResponse = new Response('from listener', 418);
        $this->events['pre'] = $this->stoppedEvent($eventResponse);
        $this->expectNoProviderCallNorWrite();

        $response = $this->controller->{self::ACTIONS[$action][1]}($this->request($action, self::ORDER_TOKEN));

        self::assertSame($eventResponse, $response);
    }

    /**
     * @dataProvider actions
     */
    public function testStoppedPreEvent_withoutResponse_answersAnEmpty400AndChangesNothing(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $this->events['pre'] = $this->stoppedEvent();
        $this->expectNoProviderCallNorWrite();

        $response = $this->call($action, self::ORDER_TOKEN);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->json($response));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function actionsDispatchingTheInitializeEvent(): iterable
    {
        yield 'prepare' => ['prepare'];
        yield 'cancel' => ['cancel'];
    }

    /**
     * @dataProvider actionsDispatchingTheInitializeEvent
     */
    public function testPostEventResponse_isAnsweredBeforeTheInitializeEventAndTheApplePayCall(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $eventResponse = new Response('from post listener');
        $this->events['post'] = new ResourceControllerEvent();
        $this->events['post']->setResponse($eventResponse);

        $this->eventDispatcher->expects(self::never())->method('dispatchInitializeEvent');
        $this->applePayPaymentProvider->expects(self::never())->method('provide');
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');

        $response = $this->controller->{self::ACTIONS[$action][1]}($this->request($action, self::ORDER_TOKEN));

        self::assertSame($eventResponse, $response);
    }

    /**
     * @dataProvider actionsDispatchingTheInitializeEvent
     */
    public function testInitializeEventResponse_isAnsweredBeforeTheApplePayCall(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $eventResponse = new Response('from initialize listener');
        $this->events['initialize'] = new ResourceControllerEvent();
        $this->events['initialize']->setResponse($eventResponse);

        $this->applePayPaymentProvider->expects(self::never())->method('provide');
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');

        $response = $this->controller->{self::ACTIONS[$action][1]}($this->request($action, self::ORDER_TOKEN));

        self::assertSame($eventResponse, $response);
    }

    public function testComplete_postEventResponse_isAnsweredInsteadOfTheThankYouPage(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $this->givenOrder($order);
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getState')->willReturn(PaymentInterface::STATE_COMPLETED);
        $this->applePayPaymentProvider->expects(self::once())->method('patch')->willReturn($payment);
        $eventResponse = new Response('from post listener');
        $this->events['post'] = new ResourceControllerEvent();
        $this->events['post']->setResponse($eventResponse);

        $this->stateMachine->expects(self::never())->method('apply');
        $this->manager->expects(self::once())->method('flush');

        $request = $this->request('complete', self::ORDER_TOKEN);
        $response = $this->controller->confirmApplePayPaymentAction($request);

        self::assertSame($eventResponse, $response);
        self::assertNull($request->getSession()->get('sylius_order_id'));
    }

    public function testComplete_paymentNotCompleted_answersTheFailureWithoutCompletingTheCheckout(): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getState')->willReturn(PaymentInterface::STATE_FAILED);
        $this->applePayPaymentProvider->method('patch')->willReturn($payment);

        $this->stateMachine->expects(self::never())->method('apply');
        $this->manager->expects(self::never())->method('flush');

        $request = $this->request('complete', self::ORDER_TOKEN);
        $response = $this->controller->confirmApplePayPaymentAction($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Payment not completed', $this->json($response)['data']['errors']);
        self::assertSame(['sylius.payment.cancelled'], $request->getSession()->getFlashBag()->peek('error'));
    }

    /**
     * @dataProvider actionsDispatchingTheInitializeEvent
     */
    public function testUpdateHandlingFailure_answersAnEmpty400AndLogsIt(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $failure = new UpdateHandlingException('Update failed');
        $this->applePayPaymentProvider->method('provide')->willThrowException($failure);
        $this->resourceUpdateHandler->method('handle')->willThrowException($failure);

        $response = $this->call($action, self::ORDER_TOKEN);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame([], $this->json($response));
        $errors = $this->logger->recordsWithLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('Could update ApplePay order', $errors[0]['message']);
        self::assertSame(42, $errors[0]['context']['order_id']);
        self::assertSame('Update failed', $errors[0]['context']['message']);
    }

    public function testPrepare_paymentCreationAndCancelBothFail_stillAnswersTheUsualFailure(): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $this->applePayPaymentProvider->method('provide')->willThrowException(new \RuntimeException('Create failed'));
        $this->applePayPaymentProvider->method('cancel')->willThrowException(new \RuntimeException('Cancel failed'));

        $request = $this->request('prepare', self::ORDER_TOKEN);
        $response = $this->controller->initiateApplePaySessionAction($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($this->json($response)['success']);
        self::assertSame(['sylius.payment.cancelled'], $request->getSession()->getFlashBag()->peek('error'));
        self::assertSame(
            ['[Payplug] ApplePay prepare failed', 'Could not cancel ApplePay payment'],
            array_column($this->logger->recordsWithLevel('error'), 'message'),
        );
    }

    public function testCancel_failure_answersTheUsualFailureAndLogsIt(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW);
        $this->givenOrder($order);
        $this->resourceUpdateHandler->method('handle')->willThrowException(new \RuntimeException('Handler failed'));
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');

        $request = $this->request('cancel', self::ORDER_TOKEN);
        $response = $this->controller->cancelApplePaySessionAction($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            'success' => false,
            'data' => [
                'returnUrl' => '/sylius_shop_order_show?tokenValue=' . self::ORDER_TOKEN . '&_locale=fr_FR',
                'responseToApple' => ['status' => 0],
            ],
        ], $this->json($response));
        self::assertSame(['sylius.payment.cancelled'], $request->getSession()->getFlashBag()->peek('error'));
        $errors = $this->logger->recordsWithLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('Could not cancel ApplePay payment', $errors[0]['message']);
        self::assertSame('Handler failed', $errors[0]['context']['message']);
        $this->assertNoLogHoldsTheOrderToken();
    }

    public function testCancel_applePayCancelFails_stillSendsTheShopperBackAndLogsIt(): void
    {
        $order = $this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW);
        $this->givenOrder($order);
        $this->applePayPaymentProvider->method('cancel')->willThrowException(new \RuntimeException('Cancel failed'));
        $this->stateMachine->method('can')->willReturn(true);
        $this->stateMachine->expects(self::once())->method('apply')->with($order, 'sylius_order_checkout', 'select_shipping');
        $this->manager->expects(self::once())->method('flush');

        $response = $this->call('cancel', self::ORDER_TOKEN);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->json($response)['success']);
        self::assertSame(1, $this->json($response)['data']['responseToApple']['status']);
        self::assertSame(['Could not cancel ApplePay payment'], array_column($this->logger->recordsWithLevel('error'), 'message'));
    }

    /**
     * The front URL check comes before any lookup of the payment: an off-allowlist URL is refused,
     * and only the field and the reason are logged.
     *
     * @dataProvider actions
     */
    public function testAnOffAllowlistReturnUrl_isRefusedAndLogsOnlyTheReason(string $action): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT));
        $this->expectNoSideEffect();

        $response = $this->controller->{self::ACTIONS[$action][1]}(
            $this->request($action, self::ORDER_TOKEN, ['return_url' => 'https://front.test.evil.com/' . self::ORDER_TOKEN]),
        );

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['success' => false, 'data' => ['errors' => 'invalid_return_url']], $this->json($response));
        $warnings = $this->logger->recordsWithLevel('warning');
        self::assertCount(1, $warnings);
        self::assertSame(['field' => 'return_url', 'reason' => 'not_allowed'], $warnings[0]['context']);
        $this->assertNoLogHoldsTheOrderToken();
    }

    /**
     * @dataProvider paidOrderFailureStatusCodes
     */
    public function testPaidOrder_withAFrontReturnUrl_sendsTheShopperThereAsFailed(
        string $action,
        int $statusCode,
    ): void {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_PAID, OrderInterface::STATE_NEW));
        $this->expectNoSideEffect();

        $request = $this->request($action, self::ORDER_TOKEN, ['return_url' => self::FRONT_RETURN_URL]);
        $response = $this->controller->{self::ACTIONS[$action][1]}($request);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame($statusCode, $response->getStatusCode());
        self::assertSame([
            'success' => false,
            'data' => [
                'returnUrl' => self::FRONT_RETURN_URL . '?payplug_status=failed',
                'responseToApple' => ['status' => 0],
            ],
        ], $this->json($response));
        self::assertSame([], $request->getSession()->getFlashBag()->peekAll());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function failures(): iterable
    {
        yield 'prepare' => ['prepare', 200];
        yield 'complete' => ['complete', 400];
        yield 'cancel' => ['cancel', 200];
    }

    /**
     * @dataProvider failures
     */
    public function testAFailure_logsNeitherTheTokensNorThePayload(
        string $action,
        int $statusCode,
    ): void {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW));
        $failure = new \RuntimeException('PayPlug unavailable');
        $this->applePayPaymentProvider->method('provide')->willThrowException($failure);
        $this->applePayPaymentProvider->method('patch')->willThrowException($failure);
        $this->resourceUpdateHandler->method('handle')->willThrowException($failure);

        $response = $this->call($action, self::ORDER_TOKEN);

        self::assertSame($statusCode, $response->getStatusCode());
        self::assertFalse($this->json($response)['success']);
        self::assertSame(
            '/sylius_shop_order_show?tokenValue=' . self::ORDER_TOKEN . '&_locale=fr_FR',
            $this->json($response)['data']['returnUrl'],
        );
        self::assertNotEmpty($this->logger->recordsWithLevel('error'));
        $this->assertNoLogHoldsTheOrderToken();
    }

    /**
     * @dataProvider failures
     */
    public function testAFailureWithAFrontReturnUrl_logsNeitherTheTokensNorThePayload(
        string $action,
        int $statusCode,
    ): void {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW));
        $failure = new \RuntimeException('PayPlug unavailable');
        $this->applePayPaymentProvider->method('provide')->willThrowException($failure);
        $this->applePayPaymentProvider->method('patch')->willThrowException($failure);
        $this->resourceUpdateHandler->method('handle')->willThrowException($failure);

        $response = $this->call($action, self::ORDER_TOKEN, ['return_url' => self::FRONT_RETURN_URL]);

        self::assertSame($statusCode, $response->getStatusCode());
        self::assertFalse($this->json($response)['success']);
        self::assertSame(self::FRONT_RETURN_URL . '?payplug_status=failed', $this->json($response)['data']['returnUrl']);
        self::assertNotEmpty($this->logger->recordsWithLevel('error'));
        $this->assertNoLogHoldsTheOrderToken();
    }

    public function testACancelWithAFrontCancelUrl_sendsTheShopperThereWithoutLogging(): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW));
        $this->applePayPaymentProvider->expects(self::once())->method('cancel');

        $response = $this->call('cancel', self::ORDER_TOKEN, [
            'return_url' => self::FRONT_RETURN_URL,
            'cancel_url' => 'https://front.test/apple-pay/cancel',
        ]);

        self::assertSame('https://front.test/apple-pay/cancel?payplug_status=canceled', $this->json($response)['data']['returnUrl']);
        self::assertSame([], $this->logger->records);
    }

    /**
     * The cancel lock is released whichever way the cancel ends: the controller's lock objects are
     * kept alive, so the lock is only free if the controller released it.
     *
     * @return iterable<string, array{string}>
     */
    public static function cancelOutcomes(): iterable
    {
        yield 'success' => ['success'];
        yield 'Apple Pay cancel fails' => ['provider cancel fails'];
        yield 'stopped pre-event with a response' => ['pre-event response'];
        yield 'stopped pre-event without response' => ['pre-event without response'];
        yield 'stopped pre-event of a non-HTML request' => ['pre-event exception'];
        yield 'post-event response' => ['post-event response'];
        yield 'initialize-event response' => ['initialize-event response'];
        yield 'update handling failure' => ['update failure'];
        yield 'other failure' => ['other failure'];
    }

    /**
     * @dataProvider cancelOutcomes
     */
    public function testCancel_releasesItsLockWhateverTheOutcome(string $outcome): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_AWAITING_PAYMENT, OrderInterface::STATE_NEW));
        $request = $this->request('cancel', self::ORDER_TOKEN);
        $this->arrangeCancelOutcome($outcome, $request);

        try {
            $this->controller->cancelApplePaySessionAction($request);
        } catch (HttpException) {
        }

        self::assertCount(1, $this->controllerLocks);
        self::assertTrue($this->anotherCancelCanLock(), sprintf('The cancel lock is still held after "%s".', $outcome));
    }

    public function testCancel_ofAPaidOrderTakesNoLock(): void
    {
        $this->givenOrder($this->order(OrderPaymentStates::STATE_PAID, OrderInterface::STATE_NEW));

        $this->controller->cancelApplePaySessionAction($this->request('cancel', self::ORDER_TOKEN));

        self::assertSame([], $this->controllerLocks);
        self::assertTrue($this->anotherCancelCanLock());
    }

    private function arrangeCancelOutcome(string $outcome, Request $request): void
    {
        match ($outcome) {
            'success' => null,
            'provider cancel fails' => $this->applePayPaymentProvider->method('cancel')->willThrowException(new \RuntimeException('Cancel failed')),
            'pre-event response' => $this->events['pre'] = $this->stoppedEvent(new Response('from listener')),
            'pre-event without response' => $this->events['pre'] = $this->stoppedEvent(),
            'pre-event exception' => [$this->events['pre'] = $this->stoppedEvent(), $request->setRequestFormat('json')],
            'post-event response' => $this->events['post'] = $this->eventWithResponse(),
            'initialize-event response' => $this->events['initialize'] = $this->eventWithResponse(),
            'update failure' => $this->resourceUpdateHandler->method('handle')->willThrowException(new UpdateHandlingException()),
            'other failure' => $this->resourceUpdateHandler->method('handle')->willThrowException(new \RuntimeException('Handler failed')),
        };
    }

    private function eventWithResponse(): ResourceControllerEvent
    {
        $event = new ResourceControllerEvent();
        $event->setResponse(new Response('from listener'));

        return $event;
    }

    private function anotherCancelCanLock(): bool
    {
        $lock = (new LockFactory($this->lockStore))->createLock('apple_pay_cancel42');
        $acquired = $lock->acquire(false);
        $lock->release();

        return $acquired;
    }

    private function stoppedEvent(?Response $response = null): ResourceControllerEvent
    {
        $event = new ResourceControllerEvent();
        $event->stop('Stopped by a listener', ResourceControllerEvent::TYPE_ERROR, [], 409);
        if (null !== $response) {
            $event->setResponse($response);
        }

        return $event;
    }

    private function expectNoProviderCallNorWrite(): void
    {
        $this->applePayPaymentProvider->expects(self::never())->method('provide');
        $this->applePayPaymentProvider->expects(self::never())->method('patch');
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');
        $this->stateMachine->expects(self::never())->method('apply');
        $this->manager->expects(self::never())->method('flush');
        $this->resourceUpdateHandler->expects(self::never())->method('handle');
    }

    /**
     * Only scalars, lists of scalars and exceptions may be logged, and none of them may carry the
     * order token.
     */
    private function assertNoLogHoldsTheOrderToken(): void
    {
        self::assertNotEmpty($this->logger->records);

        foreach ($this->logger->records as $record) {
            self::assertStringNotContainsString(self::ORDER_TOKEN, $record['message']);
            array_walk_recursive($record['context'], function (mixed $value, int|string $key) use ($record): void {
                if ($value instanceof \Throwable) {
                    $value = $value->getMessage();
                }

                self::assertTrue(
                    null === $value || \is_scalar($value),
                    sprintf('"%s" logs a non-scalar "%s" (%s).', $record['message'], $key, get_debug_type($value)),
                );
                self::assertStringNotContainsString(self::ORDER_TOKEN, (string) $value, $record['message']);
                self::assertStringNotContainsString(self::APPLE_TOKEN_DATA, (string) $value, $record['message']);
            });
        }
    }

    private function expectNoSideEffect(): void
    {
        $this->applePayPaymentProvider->expects(self::never())->method('provide');
        $this->applePayPaymentProvider->expects(self::never())->method('patch');
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');
        $this->stateMachine->expects(self::never())->method('apply');
        $this->manager->expects(self::never())->method('flush');
        $this->eventDispatcher->expects(self::never())->method('dispatchPreEvent');
    }

    private function givenOrder(OrderInterface $order): void
    {
        $this->orderRepository->expects(self::never())->method('find');
        $this->orderRepository->method('findOneBy')->with(['tokenValue' => self::ORDER_TOKEN])->willReturn($order);
    }

    private function order(string $paymentState, string $state = OrderInterface::STATE_CART): OrderInterface&MockObject
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(42);
        $order->method('getTokenValue')->willReturn(self::ORDER_TOKEN);
        $order->method('getCustomer')->willReturn(null);
        $order->method('getLocaleCode')->willReturn('fr_FR');
        $order->method('getPaymentState')->willReturn($paymentState);
        $order->method('getState')->willReturn($state);
        $order->method('getCheckoutState')->willReturn(OrderCheckoutStates::STATE_PAYMENT_SELECTED);
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getCode')->willReturn('WEB_FR');
        $order->method('getChannel')->willReturn($channel);

        return $order;
    }

    /**
     * @param array<string, string> $body
     */
    private function call(string $action, string $tokenValue, array $body = []): JsonResponse
    {
        $method = self::ACTIONS[$action][1];
        $response = $this->controller->{$method}($this->request($action, $tokenValue, $body));
        self::assertInstanceOf(JsonResponse::class, $response);

        return $response;
    }

    /**
     * @param array<string, string> $body
     */
    private function request(string $action, string $tokenValue, array $body = []): Request
    {
        $route = $this->route($action);
        $request = Request::create(
            str_replace('{tokenValue}', $tokenValue, $route->getPath()),
            'POST',
            [],
            [],
            [],
            [],
            (string) json_encode(['token' => ['paymentData' => self::APPLE_TOKEN_DATA], ...$body]),
        );
        $request->attributes->add($route->getDefaults());
        $request->attributes->set('tokenValue', $tokenValue);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function path(string $action): string
    {
        return str_replace('{tokenValue}', self::ORDER_TOKEN, $this->route($action)->getPath());
    }

    private function matcher(string $method): UrlMatcher
    {
        self::assertNotNull(self::$routes);

        return new UrlMatcher(self::$routes, new RequestContext(method: $method));
    }

    private function route(string $action): \Symfony\Component\Routing\Route
    {
        self::assertNotNull(self::$routes);
        $route = self::$routes->get(self::ACTIONS[$action][0]);
        self::assertNotNull($route, sprintf('Route "%s" is not registered.', self::ACTIONS[$action][0]));

        return $route;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }
}
