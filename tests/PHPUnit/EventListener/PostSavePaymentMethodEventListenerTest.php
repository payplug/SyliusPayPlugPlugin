<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\EventListener\PostSavePaymentMethodEventListener;
use PayPlug\SyliusPayPlugPlugin\Gateway\AmericanExpressGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfigurationRefresherInterface;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproRefreshResult;
use PayPlug\SyliusPayPlugPlugin\Validator\PaymentMethodValidator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\PaymentMethod;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PostSavePaymentMethodEventListenerTest extends TestCase
{
    private PproConfigurationRefresherInterface&MockObject $refresher;

    private EntityManagerInterface&MockObject $entityManager;

    private Request $request;

    private RequestStack $requestStack;

    private PostSavePaymentMethodEventListener $listener;

    protected function setUp(): void
    {
        $this->request = new Request();
        $this->request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack = new RequestStack();
        $this->requestStack->push($this->request);

        $this->refresher = $this->createMock(PproConfigurationRefresherInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willReturn('https://shop.example.com/payplug/auth');

        $this->listener = $this->buildListener($router);
    }

    public function testSaveThatSwitchesTheEnvironmentRefreshesThePproLimits(): void
    {
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, [
            'live' => true,
            'payment_method' => ['name' => 'wero', 'live' => false],
        ]);

        $this->refresher->expects(self::once())->method('refresh')->with($paymentMethod)->willReturn(new PproRefreshResult(true));

        $this->listener->onUpdate(new ResourceControllerEvent($paymentMethod));
    }

    public function testSaveInTheSameEnvironmentDoesNotRefresh(): void
    {
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, [
            'live' => true,
            'payment_method' => ['name' => 'wero', 'live' => true],
        ]);

        $this->refresher->expects(self::never())->method('refresh');

        $this->listener->onUpdate(new ResourceControllerEvent($paymentMethod));
    }

    public function testSaveWithoutStoredLimitsDoesNotRefresh(): void
    {
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, ['live' => true]);

        $this->refresher->expects(self::never())->method('refresh');

        $this->listener->onUpdate(new ResourceControllerEvent($paymentMethod));
    }

    public function testNonPproSaveDoesNotRefresh(): void
    {
        $paymentMethod = $this->paymentMethod(PayPlugGatewayFactory::FACTORY_NAME, [
            'live' => true,
            'payment_method' => ['live' => false],
        ]);

        $this->refresher->expects(self::never())->method('refresh');

        $this->listener->onUpdate(new ResourceControllerEvent($paymentMethod));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function payplugFactories(): iterable
    {
        foreach ([
            PayPlugGatewayFactory::FACTORY_NAME,
            OneyGatewayFactory::FACTORY_NAME,
            BancontactGatewayFactory::FACTORY_NAME,
            ApplePayGatewayFactory::FACTORY_NAME,
            AmericanExpressGatewayFactory::FACTORY_NAME,
            ScalapayGatewayFactory::FACTORY_NAME,
            WeroGatewayFactory::FACTORY_NAME,
        ] as $factory) {
            yield $factory => [$factory];
        }
    }

    /**
     * @dataProvider payplugFactories
     */
    public function testOnCreate_whenEnabledAndNotConnected_savesDisabledAndRemembersTheChoice(string $factory): void
    {
        $paymentMethod = $this->paymentMethod($factory, ['live' => false], true);

        $this->entityManager->expects(self::once())->method('flush');

        $event = new ResourceControllerEvent($paymentMethod);
        $this->listener->onCreate($event);

        self::assertFalse($paymentMethod->isEnabled());
        self::assertTrue($this->request->getSession()->get(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
        self::assertInstanceOf(RedirectResponse::class, $event->getResponse());
    }

    public function testOnCreate_whenNotTicked_staysDisabledWithoutStash(): void
    {
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, ['live' => false], false);

        $this->listener->onCreate(new ResourceControllerEvent($paymentMethod));

        self::assertFalse($paymentMethod->isEnabled());
        self::assertFalse($this->request->getSession()->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOnCreate_whenStartingOAuthFails_staysDisabledAndFlashesTheDisabledMessage(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('generate')->willThrowException(new \RuntimeException('router exploded'));
        $listener = $this->buildListener($router);
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, ['live' => false], true);

        $event = new ResourceControllerEvent($paymentMethod);
        $listener->onCreate($event);

        $flashes = $this->request->getSession()->getFlashBag();
        self::assertFalse($paymentMethod->isEnabled());
        self::assertNull($event->getResponse());
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_setup_error'], $flashes->peek('error'));
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_failed_method_disabled'], $flashes->peek('payplug_error'));
        self::assertFalse($this->request->getSession()->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOnCreate_whenTheDisabledStateCannotBeSaved_reportsTheSetupErrorOnly(): void
    {
        $this->entityManager->method('flush')->willThrowException(new \RuntimeException('database unavailable'));
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, ['live' => false], true);

        $event = new ResourceControllerEvent($paymentMethod);
        $this->listener->onCreate($event);

        $flashes = $this->request->getSession()->getFlashBag();
        self::assertNull($event->getResponse());
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_setup_error'], $flashes->peek('error'));
        self::assertSame([], $flashes->peek('payplug_error'));
        self::assertFalse($this->request->getSession()->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testAbandonEnableOnSuccess_whenEnablingWasRequested_flashesTheDisabledMessageAndDropsTheStash(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS, true);

        PostSavePaymentMethodEventListener::abandonEnableOnSuccess($session);

        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_failed_method_disabled'], $session->getFlashBag()->peek('payplug_error'));
        self::assertFalse($session->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testAbandonEnableOnSuccess_withoutStash_flashesNothing(): void
    {
        $session = new Session(new MockArraySessionStorage());

        PostSavePaymentMethodEventListener::abandonEnableOnSuccess($session);

        self::assertSame([], $session->getFlashBag()->peekAll());
    }

    public function testAbandonEnableOnSuccess_onASessionWithoutFlashBag_dropsTheStash(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->method('get')->with(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS)->willReturn(true);
        $session->expects(self::once())->method('remove')->with(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS);

        PostSavePaymentMethodEventListener::abandonEnableOnSuccess($session);
    }

    public function testOnUpdate_renewWithoutCredentials_savesDisabledAndRemembersTheChoice(): void
    {
        $this->request->request->set('sylius_admin_payment_method', ['gatewayConfig' => ['config' => ['renew_oauth' => '1']]]);
        $paymentMethod = $this->paymentMethod(PayPlugGatewayFactory::FACTORY_NAME, [
            'live' => true,
            'test_client' => ['client_id' => 'id', 'client_secret' => 'secret'],
        ], true);

        $this->entityManager->expects(self::once())->method('flush');

        $this->listener->onUpdate(new ResourceControllerEvent($paymentMethod));

        self::assertFalse($paymentMethod->isEnabled());
        self::assertTrue($this->request->getSession()->get(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOnUpdate_renewWithWorkingCredentials_leavesTheMethodEnabled(): void
    {
        $this->request->request->set('sylius_admin_payment_method', ['gatewayConfig' => ['config' => ['renew_oauth' => '1']]]);
        $this->request->getSession()->set(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS, true);
        $paymentMethod = $this->paymentMethod(PayPlugGatewayFactory::FACTORY_NAME, [
            'live' => true,
            'live_client' => ['client_id' => 'id', 'client_secret' => 'secret'],
        ], true);

        $this->entityManager->expects(self::never())->method('flush');

        $event = new ResourceControllerEvent($paymentMethod);
        $this->listener->onUpdate($event);

        self::assertTrue($paymentMethod->isEnabled());
        self::assertInstanceOf(RedirectResponse::class, $event->getResponse());
        self::assertFalse($this->request->getSession()->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOnUpdate_withoutRenewal_doesNotStartOAuth(): void
    {
        $paymentMethod = $this->paymentMethod(WeroGatewayFactory::FACTORY_NAME, ['live' => true], true);

        $this->entityManager->expects(self::never())->method('flush');

        $event = new ResourceControllerEvent($paymentMethod);
        $this->listener->onUpdate($event);

        self::assertTrue($paymentMethod->isEnabled());
        self::assertNull($event->getResponse());
        self::assertFalse($this->request->getSession()->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOnCreate_ignoresNonPayplugPaymentMethods(): void
    {
        $paymentMethod = $this->paymentMethod('offline', [], true);

        $this->entityManager->expects(self::never())->method('flush');

        $event = new ResourceControllerEvent($paymentMethod);
        $this->listener->onCreate($event);

        self::assertTrue($paymentMethod->isEnabled());
        self::assertNull($event->getResponse());
    }

    private function buildListener(RouterInterface $router): PostSavePaymentMethodEventListener
    {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());

        return new PostSavePaymentMethodEventListener(
            $this->requestStack,
            $router,
            new PaymentMethodValidator($this->requestStack, $validator, $this->createMock(EntityManagerInterface::class)),
            new NullLogger(),
            $this->refresher,
            $this->entityManager,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function paymentMethod(string $factoryName, array $config, bool $enabled = true): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factoryName);
        $gatewayConfig->setGatewayName($factoryName);
        $gatewayConfig->setConfig($config);

        $paymentMethod = new PaymentMethod();
        $paymentMethod->setGatewayConfig($gatewayConfig);
        $paymentMethod->setEnabled($enabled);

        return $paymentMethod;
    }
}
