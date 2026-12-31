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
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\ResourceBundle\Controller\EventDispatcherInterface;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfiguration;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfigurationFactoryInterface;
use Sylius\Bundle\ResourceBundle\Controller\ResourceController;
use Sylius\Bundle\ResourceBundle\Controller\ResourceUpdateHandlerInterface;
use Sylius\Bundle\ResourceBundle\Controller\SingleResourceProviderInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\OrderCheckoutTransitions;
use Sylius\Component\Resource\Exception\UpdateHandlingException;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Sylius\Resource\Metadata\MetadataInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * The resource events around the Apple Pay routes: a stopped pre-update event, and a response set
 * by a post-update or initialize-update listener, end the request before the payment is touched.
 */
final class OrderControllerApplePayEventsTest extends TestCase
{
    private ResourceControllerEvent $preEvent;

    private ResourceControllerEvent $postEvent;

    private ResourceControllerEvent $initializeEvent;

    private bool $htmlRequest = false;

    private ApplePayPaymentProvider&MockObject $applePayPaymentProvider;

    private ResourceUpdateHandlerInterface&MockObject $resourceUpdateHandler;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    private StateMachineInterface&MockObject $stateMachine;

    private SharedLockInterface&MockObject $lock;

    private ObjectManager&MockObject $manager;

    protected function setUp(): void
    {
        $this->preEvent = new ResourceControllerEvent();
        $this->postEvent = new ResourceControllerEvent();
        $this->initializeEvent = new ResourceControllerEvent();
        $this->applePayPaymentProvider = $this->createMock(ApplePayPaymentProvider::class);
        $this->resourceUpdateHandler = $this->createMock(ResourceUpdateHandlerInterface::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcher->method('dispatchPreEvent')->willReturnCallback(fn (): ResourceControllerEvent => $this->preEvent);
        $this->eventDispatcher->method('dispatchPostEvent')->willReturnCallback(fn (): ResourceControllerEvent => $this->postEvent);
        $this->eventDispatcher->method('dispatchInitializeEvent')->willReturnCallback(fn (): ResourceControllerEvent => $this->initializeEvent);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->stateMachine->method('can')->willReturn(true);
        $this->lock = $this->createMock(SharedLockInterface::class);
        $this->manager = $this->createMock(ObjectManager::class);
    }

    /**
     * @dataProvider actions
     */
    public function testAStoppedPreEventOfAnApiRequestThrows(string $action): void
    {
        $this->preEvent->stop('stopped', ResourceControllerEvent::TYPE_ERROR, [], 418);
        $this->expectPaymentUntouched();

        $this->expectExceptionObject(new HttpException(418, 'stopped'));

        $this->controller()->{$action}($this->request());
    }

    /**
     * @dataProvider actions
     */
    public function testAStoppedPreEventOfAnHtmlRequestAnswersItsResponse(string $action): void
    {
        $this->htmlRequest = true;
        $this->preEvent->stop('stopped');
        $eventResponse = new Response('stopped');
        $this->preEvent->setResponse($eventResponse);
        $this->expectPaymentUntouched();

        self::assertSame($eventResponse, $this->controller()->{$action}($this->request()));
    }

    /**
     * @dataProvider actions
     */
    public function testAStoppedPreEventOfAnHtmlRequestWithoutResponseIsABadRequest(string $action): void
    {
        $this->htmlRequest = true;
        $this->preEvent->stop('stopped');
        $this->expectPaymentUntouched();

        $response = $this->controller()->{$action}($this->request());

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('[]', $response->getContent());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function actions(): iterable
    {
        yield 'prepare' => ['initiateApplePaySessionAction'];
        yield 'confirm' => ['confirmApplePayPaymentAction'];
        yield 'cancel' => ['cancelApplePaySessionAction'];
    }

    public function testAPostEventResponseEndsThePrepare(): void
    {
        $postResponse = new Response('post');
        $this->postEvent->setResponse($postResponse);
        $this->eventDispatcher->expects(self::never())->method('dispatchInitializeEvent');
        $this->applePayPaymentProvider->expects(self::never())->method('provide');

        self::assertSame($postResponse, $this->controller()->initiateApplePaySessionAction($this->request()));
    }

    public function testAnInitializeEventResponseEndsThePrepare(): void
    {
        $initializeResponse = new Response('initialize');
        $this->initializeEvent->setResponse($initializeResponse);
        $this->applePayPaymentProvider->expects(self::never())->method('provide');

        self::assertSame($initializeResponse, $this->controller()->initiateApplePaySessionAction($this->request()));
    }

    public function testThePrepareStartsTheMerchantSession(): void
    {
        $payment = new Payment();
        $payment->setDetails(['merchant_session' => ['id' => 'session']]);
        $this->applePayPaymentProvider->expects(self::once())->method('provide')->willReturn($payment);
        $this->stateMachine->expects(self::once())->method('apply')
            ->with(self::isInstanceOf(Order::class), OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_PAYMENT);
        $this->manager->expects(self::once())->method('flush');

        $response = $this->controller()->initiateApplePaySessionAction($this->request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('{"success":true,"merchant_session":{"id":"session"}}', $response->getContent());
    }

    public function testAnUpdateFailureOfThePrepareIsABadRequestWithoutCancel(): void
    {
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->eventDispatcher->method('dispatchPreEvent')->willReturnCallback(fn (): ResourceControllerEvent => $this->preEvent);
        $this->eventDispatcher->method('dispatchPostEvent')->willThrowException(new UpdateHandlingException());
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');

        $response = $this->controller()->initiateApplePaySessionAction($this->request());

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('[]', $response->getContent());
    }

    public function testAPostEventResponseEndsTheConfirmAfterThePatch(): void
    {
        $completed = new Payment();
        $completed->setState(Payment::STATE_COMPLETED);
        $this->applePayPaymentProvider->expects(self::once())->method('patch')->willReturn($completed);
        $postResponse = new Response('post');
        $this->postEvent->setResponse($postResponse);
        $this->stateMachine->expects(self::never())->method('apply');

        self::assertSame($postResponse, $this->controller()->confirmApplePayPaymentAction($this->request()));
    }

    /**
     * @dataProvider cancelEventResponses
     */
    public function testAnEventResponseEndsTheCancelWithoutCancellingThePayment(string $event): void
    {
        $eventResponse = new Response($event);
        $this->{$event}->setResponse($eventResponse);
        $this->resourceUpdateHandler->expects(self::once())->method('handle');
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');

        self::assertSame($eventResponse, $this->controller()->cancelApplePaySessionAction($this->request()));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function cancelEventResponses(): iterable
    {
        yield 'post event' => ['postEvent'];
        yield 'initialize event' => ['initializeEvent'];
    }

    public function testTheCancelHoldsTheLockUntilItsResponse(): void
    {
        $this->lock->expects(self::once())->method('acquire')->with(true);
        $this->lock->expects(self::once())->method('release');
        $this->applePayPaymentProvider->expects(self::once())->method('cancel');
        $this->stateMachine->expects(self::once())->method('apply')
            ->with(self::isInstanceOf(Order::class), OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING);

        $response = $this->controller()->cancelApplePaySessionAction($this->request());

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(
            ['success' => true, 'data' => ['returnUrl' => 'https://front.test/r?payplug_status=canceled', 'responseToApple' => ['status' => 1]]],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testAPaymentCancelFailureStillCancelsTheSession(): void
    {
        $this->applePayPaymentProvider->method('cancel')->willThrowException(new \LogicException('PayPlug unavailable'));
        $this->lock->expects(self::once())->method('release');

        $response = $this->controller()->cancelApplePaySessionAction($this->request());

        self::assertSame(
            ['success' => true, 'data' => ['returnUrl' => 'https://front.test/r?payplug_status=canceled', 'responseToApple' => ['status' => 1]]],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testAnUpdateFailureOfTheCancelIsABadRequest(): void
    {
        $this->resourceUpdateHandler->method('handle')->willThrowException(new UpdateHandlingException());
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');

        $response = $this->controller()->cancelApplePaySessionAction($this->request());

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
        self::assertSame('[]', $response->getContent());
    }

    private function expectPaymentUntouched(): void
    {
        $this->applePayPaymentProvider->expects(self::never())->method('provide');
        $this->applePayPaymentProvider->expects(self::never())->method('patch');
        $this->applePayPaymentProvider->expects(self::never())->method('cancel');
        $this->resourceUpdateHandler->expects(self::never())->method('handle');
    }

    private function controller(): OrderController
    {
        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $order = new Order();
        $order->setChannel($channel);
        $order->setLocaleCode('fr_FR');

        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();
        $configuration = $this->createMock(RequestConfiguration::class);
        $configuration->method('isHtmlRequest')->willReturn($this->htmlRequest);
        $configurationFactory = $this->createMock(RequestConfigurationFactoryInterface::class);
        $configurationFactory->method('create')->willReturn($configuration);
        $singleResourceProvider = $this->createMock(SingleResourceProviderInterface::class);
        $singleResourceProvider->method('get')->willReturn($order);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('router')->willReturn($this->createMock(RouterInterface::class));
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLock')->willReturn($this->lock);

        foreach ([
            'metadata' => $this->createMock(MetadataInterface::class),
            'requestConfigurationFactory' => $configurationFactory,
            'singleResourceProvider' => $singleResourceProvider,
            'repository' => $this->createMock(RepositoryInterface::class),
            'eventDispatcher' => $this->eventDispatcher,
            'manager' => $this->manager,
            'resourceUpdateHandler' => $this->resourceUpdateHandler,
            'container' => $container,
        ] as $property => $value) {
            (new \ReflectionProperty(ResourceController::class, $property))->setValue($controller, $value);
        }

        $controller->stateMachineAbstraction = $this->stateMachine;
        $controller->applePayPaymentProvider = $this->applePayPaymentProvider;
        $controller->lockFactory = $lockFactory;
        $controller->logger = $this->createMock(LoggerInterface::class);
        $controller->applePayReturnUrlResolver = new ApplePayReturnUrlResolver(
            new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['https://front.test/']])),
        );

        return $controller;
    }

    private function request(): Request
    {
        $request = new Request(content: (string) json_encode(['token' => ['paymentData' => []], 'return_url' => 'https://front.test/r']));
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }
}
