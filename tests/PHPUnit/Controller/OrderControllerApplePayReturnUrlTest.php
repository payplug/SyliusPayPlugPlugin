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
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Sylius\Resource\Metadata\MetadataInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Routing\RouterInterface;

final class OrderControllerApplePayReturnUrlTest extends TestCase
{
    private const RETURN_URL = 'https://front.test/apple-pay/return';

    private const CANCEL_URL = 'https://front.test/apple-pay/cancel';

    private ApplePayPaymentProvider&MockObject $applePayPaymentProvider;

    private RouterInterface&MockObject $router;

    private LockFactory&MockObject $lockFactory;

    private ObjectManager&MockObject $manager;

    private ResourceUpdateHandlerInterface&MockObject $resourceUpdateHandler;

    private Order $order;

    private OrderController $controller;

    protected function setUp(): void
    {
        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $this->order = new Order();
        $this->order->setChannel($channel);
        $this->order->setLocaleCode('fr_FR');
        $this->order->setTokenValue('token123');

        $this->applePayPaymentProvider = $this->createMock(ApplePayPaymentProvider::class);
        $this->router = $this->createMock(RouterInterface::class);
        $this->lockFactory = $this->createMock(LockFactory::class);
        $this->lockFactory->method('createLock')->willReturn($this->createMock(SharedLockInterface::class));
        $this->manager = $this->createMock(ObjectManager::class);
        $this->resourceUpdateHandler = $this->createMock(ResourceUpdateHandlerInterface::class);

        $this->controller = $this->controller();
    }

    /**
     * @dataProvider applePayActions
     */
    public function testAnOffAllowlistReturnUrlIsRefusedBeforeAnything(string $action): void
    {
        $this->applePayPaymentProvider->expects(self::never())->method(self::anything());
        $this->lockFactory->expects(self::never())->method('createLock');
        $this->manager->expects(self::never())->method('flush');

        $response = $this->controller->{$action}($this->request(['return_url' => 'https://front.test.evil.com/']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['success' => false, 'data' => ['errors' => 'invalid_return_url']], json_decode((string) $response->getContent(), true));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function applePayActions(): iterable
    {
        yield 'prepare' => ['initiateApplePaySessionAction'];
        yield 'complete' => ['confirmApplePayPaymentAction'];
        yield 'cancel' => ['cancelApplePaySessionAction'];
    }

    public function testACompletedPaymentReturnsTheFrontReturnUrl(): void
    {
        $this->applePayPaymentProvider->method('patch')->willReturn($this->payment(PaymentInterface::STATE_COMPLETED));
        $this->router->expects(self::never())->method('generate');

        $data = $this->data($this->controller->confirmApplePayPaymentAction($this->request(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL])));

        self::assertTrue($data['success']);
        self::assertSame(self::RETURN_URL . '?payplug_status=completed', $data['data']['returnUrl']);
    }

    /**
     * As on the redirect flow, a failure goes to `return_url`; `cancel_url` is only for a cancel.
     */
    public function testAPaymentNotCompletedReturnsTheFrontReturnUrlEvenWithACancelUrl(): void
    {
        $this->applePayPaymentProvider->method('patch')->willReturn($this->payment(PaymentInterface::STATE_FAILED));
        $this->router->expects(self::never())->method('generate');

        $response = $this->controller->confirmApplePayPaymentAction($this->request(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL]));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(self::RETURN_URL . '?payplug_status=failed', $this->data($response)['data']['returnUrl']);
    }

    public function testAPaymentNotCompletedFallsBackToTheFrontReturnUrl(): void
    {
        $this->applePayPaymentProvider->method('patch')->willThrowException(new \LogicException());

        $data = $this->data($this->controller->confirmApplePayPaymentAction($this->request(['return_url' => self::RETURN_URL])));

        self::assertSame(self::RETURN_URL . '?payplug_status=failed', $data['data']['returnUrl']);
    }

    public function testWithoutFrontUrlTheCompletedPaymentReturnsTheThankYouPage(): void
    {
        $this->applePayPaymentProvider->method('patch')->willReturn($this->payment(PaymentInterface::STATE_COMPLETED));
        $this->router->expects(self::once())->method('generate')
            ->with('sylius_shop_order_thank_you', ['_locale' => 'fr_FR'])
            ->willReturn('/fr_FR/order/thank-you');

        $data = $this->data($this->controller->confirmApplePayPaymentAction($this->request([])));

        self::assertSame('/fr_FR/order/thank-you', $data['data']['returnUrl']);
    }

    public function testWithoutFrontUrlAFailedPaymentReturnsTheCheckoutPage(): void
    {
        $this->applePayPaymentProvider->method('patch')->willThrowException(new \LogicException());
        $this->router->expects(self::once())->method('generate')
            ->with('sylius_shop_checkout_select_payment', ['_locale' => 'fr_FR'])
            ->willReturn('/fr_FR/checkout/select-payment');

        $data = $this->data($this->controller->confirmApplePayPaymentAction($this->request([])));

        self::assertSame('/fr_FR/checkout/select-payment', $data['data']['returnUrl']);
    }

    public function testACancelledSessionReturnsTheFrontCancelUrl(): void
    {
        $this->applePayPaymentProvider->expects(self::once())->method('cancel');
        $this->router->expects(self::never())->method('generate');

        $data = $this->data($this->controller->cancelApplePaySessionAction($this->request(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL])));

        self::assertTrue($data['success']);
        self::assertSame(self::CANCEL_URL . '?payplug_status=canceled', $data['data']['returnUrl']);
    }

    public function testAFailedSessionStartReturnsTheFrontReturnUrlEvenWithACancelUrl(): void
    {
        $this->applePayPaymentProvider->method('provide')->willThrowException(new \RuntimeException('PayPlug unavailable'));
        $this->router->expects(self::never())->method('generate');

        $data = $this->data($this->controller->initiateApplePaySessionAction($this->request(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL])));

        self::assertFalse($data['success']);
        self::assertSame(self::RETURN_URL . '?payplug_status=failed', $data['data']['returnUrl']);
    }

    public function testAFailedCancelReturnsTheFrontReturnUrlEvenWithACancelUrl(): void
    {
        $this->resourceUpdateHandler->method('handle')->willThrowException(new \RuntimeException('Database unavailable'));
        $this->router->expects(self::never())->method('generate');

        $data = $this->data($this->controller->cancelApplePaySessionAction($this->request(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL])));

        self::assertFalse($data['success']);
        self::assertSame(self::RETURN_URL . '?payplug_status=failed', $data['data']['returnUrl']);
    }

    /**
     * @return iterable<string, array{string, bool, int, string}>
     */
    public static function headlessCalls(): iterable
    {
        yield 'prepare failure' => ['initiateApplePaySessionAction', true, 200, self::RETURN_URL . '?payplug_status=failed'];
        yield 'complete' => ['confirmApplePayPaymentAction', false, 200, self::RETURN_URL . '?payplug_status=completed'];
        yield 'complete failure' => ['confirmApplePayPaymentAction', true, 400, self::RETURN_URL . '?payplug_status=failed'];
        yield 'cancel' => ['cancelApplePaySessionAction', false, 200, self::CANCEL_URL . '?payplug_status=canceled'];
        yield 'cancel failure' => ['cancelApplePaySessionAction', true, 200, self::RETURN_URL . '?payplug_status=failed'];
    }

    /**
     * @dataProvider headlessCalls
     */
    public function testAHeadlessCallWritesNeitherTheFlashNorTheOrderIdInTheSession(
        string $action,
        bool $fails,
        int $statusCode,
        string $returnUrl,
    ): void {
        $this->givenTheCallFails($fails);
        $request = $this->request(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL]);

        $response = $this->controller->{$action}($request);

        self::assertSame($statusCode, $response->getStatusCode());
        self::assertSame($returnUrl, $this->data($response)['data']['returnUrl']);
        self::assertSame([], $request->getSession()->getFlashBag()->peekAll());
        self::assertFalse($request->getSession()->has('sylius_order_id'));
    }

    /**
     * @dataProvider headlessCalls
     */
    public function testAHeadlessCallNeedsNoSession(
        string $action,
        bool $fails,
        int $statusCode,
        string $returnUrl,
    ): void {
        $this->givenTheCallFails($fails);
        $request = new Request(content: (string) json_encode([
            'token' => ['paymentData' => []],
            'return_url' => self::RETURN_URL,
            'cancel_url' => self::CANCEL_URL,
        ]));

        $response = $this->controller->{$action}($request);

        self::assertFalse($request->hasSession());
        self::assertSame($statusCode, $response->getStatusCode());
        self::assertSame($returnUrl, $this->data($response)['data']['returnUrl']);
    }

    public function testWithoutFrontUrlACancelledSessionAddsTheCancelledFlash(): void
    {
        $this->router->method('generate')->willReturn('/fr_FR/checkout/select-payment');
        $request = $this->request([]);

        $data = $this->data($this->controller->cancelApplePaySessionAction($request));

        self::assertTrue($data['success']);
        self::assertSame(['sylius.payment.cancelled'], $request->getSession()->getFlashBag()->peek('error'));
    }

    private function givenTheCallFails(bool $fails): void
    {
        if (!$fails) {
            $this->applePayPaymentProvider->method('patch')->willReturn($this->payment(PaymentInterface::STATE_COMPLETED));

            return;
        }

        $failure = new \RuntimeException('PayPlug unavailable');
        $this->applePayPaymentProvider->method('provide')->willThrowException($failure);
        $this->applePayPaymentProvider->method('patch')->willThrowException($failure);
        $this->resourceUpdateHandler->method('handle')->willThrowException($failure);
    }

    private function controller(): OrderController
    {
        $controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();

        $configuration = $this->createMock(RequestConfiguration::class);
        $configuration->method('hasPermission')->willReturn(false);
        $configuration->method('isHtmlRequest')->willReturn(false);
        $configurationFactory = $this->createMock(RequestConfigurationFactoryInterface::class);
        $configurationFactory->method('create')->willReturn($configuration);
        $singleResourceProvider = $this->createMock(SingleResourceProviderInterface::class);
        $singleResourceProvider->method('get')->willReturn($this->order);
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatchPreEvent')->willReturnCallback(static fn (): ResourceControllerEvent => new ResourceControllerEvent());
        $eventDispatcher->method('dispatchPostEvent')->willReturnCallback(static fn (): ResourceControllerEvent => new ResourceControllerEvent());
        $eventDispatcher->method('dispatchInitializeEvent')->willReturnCallback(static fn (): ResourceControllerEvent => new ResourceControllerEvent());
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->with('router')->willReturn($this->router);

        $this->setBaseProperty($controller, 'metadata', $this->createMock(MetadataInterface::class));
        $this->setBaseProperty($controller, 'requestConfigurationFactory', $configurationFactory);
        $this->setBaseProperty($controller, 'singleResourceProvider', $singleResourceProvider);
        $this->setBaseProperty($controller, 'repository', $this->createMock(RepositoryInterface::class));
        $this->setBaseProperty($controller, 'eventDispatcher', $eventDispatcher);
        $this->setBaseProperty($controller, 'manager', $this->manager);
        $this->setBaseProperty($controller, 'resourceUpdateHandler', $this->resourceUpdateHandler);
        $this->setBaseProperty($controller, 'container', $container);

        $controller->stateMachineAbstraction = $this->createMock(StateMachineInterface::class);
        $controller->applePayPaymentProvider = $this->applePayPaymentProvider;
        $controller->lockFactory = $this->lockFactory;
        $controller->logger = $this->createMock(LoggerInterface::class);
        $controller->applePayReturnUrlResolver = new ApplePayReturnUrlResolver(
            new FrontUrlResolver(new FrontUrlValidator(['WEB_FR' => ['https://front.test/']])),
        );

        return $controller;
    }

    private function setBaseProperty(OrderController $controller, string $property, object $value): void
    {
        (new \ReflectionProperty(ResourceController::class, $property))->setValue($controller, $value);
    }

    /**
     * @param array<string, string> $body
     */
    private function request(array $body): Request
    {
        $request = new Request(content: (string) json_encode(['token' => ['paymentData' => []], ...$body]));
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    private function payment(string $state): Payment
    {
        $payment = new Payment();
        $payment->setState($state);

        return $payment;
    }

    /**
     * @return array<string, mixed>
     */
    private function data(object $response): array
    {
        self::assertInstanceOf(JsonResponse::class, $response);
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data);

        return $data;
    }
}
