<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller;

use PayPlug\SyliusPayPlugPlugin\Controller\PaymentRequestReturnController;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlValidator;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProviderInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Bundle\PaymentBundle\Announcer\PaymentRequestAnnouncerInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Factory\PaymentRequestFactoryInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

final class PaymentRequestReturnControllerTest extends TestCase
{
    private const HASH = '0198c0de-0000-7000-8000-000000000001';

    private const RETURN_URL = 'http://localhost:3010/retour.html?result=return';

    private const CANCEL_URL = 'http://localhost:3010/retour.html?result=cancel';

    private const SHOP_FINAL_URL = 'https://shop.test/fr_FR/order/thank-you';

    /** @var PaymentRequestRepositoryInterface<PaymentRequestInterface>&MockObject */
    private PaymentRequestRepositoryInterface&MockObject $repository;

    /** @var PaymentRequestFactoryInterface<PaymentRequestInterface>&MockObject */
    private PaymentRequestFactoryInterface&MockObject $factory;

    private PaymentRequestAnnouncerInterface&MockObject $announcer;

    private ReturnUrlProviderInterface&MockObject $returnUrlProvider;

    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(PaymentRequestRepositoryInterface::class);
        $this->factory = $this->createMock(PaymentRequestFactoryInterface::class);
        $this->factory->method('createFromPaymentRequest')->willReturnCallback(
            static fn (PaymentRequestInterface $previous): PaymentRequestInterface => new PaymentRequest($previous->getPayment(), $previous->getMethod()),
        );
        $this->announcer = $this->createMock(PaymentRequestAnnouncerInterface::class);
        $this->returnUrlProvider = $this->createMock(ReturnUrlProviderInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    public function testTheRouteOnlyMatchesAUuidHashOnGet(): void
    {
        $attributes = (new \ReflectionMethod(PaymentRequestReturnController::class, '__invoke'))->getAttributes(Route::class);
        self::assertCount(1, $attributes);
        $route = $attributes[0]->newInstance();

        self::assertSame('/payplug/payment-requests/{hash}/return', $route->getPath());
        self::assertSame('payplug_payment_request_return', $route->getName());
        self::assertSame(['hash' => Requirement::UUID], $route->getRequirements());
        self::assertSame(['GET'], $route->getMethods());
    }

    public function testAnUnknownHashIsANotFound(): void
    {
        $this->repository->method('find')->with(self::HASH)->willReturn(null);
        $this->repository->expects(self::never())->method('add');
        $this->announcer->expects(self::never())->method('dispatchPaymentRequestCommand');

        $this->expectException(NotFoundHttpException::class);

        $this->controller()(self::HASH);
    }

    /**
     * @dataProvider notPayplugCaptures
     */
    public function testAPaymentRequestThatIsNotAPayplugCaptureIsANotFound(string $action, ?string $factoryName): void
    {
        $capture = $this->capture(['return_url' => self::RETURN_URL], $factoryName);
        $capture->setAction($action);
        $this->repository->expects(self::never())->method('add');
        $this->announcer->expects(self::never())->method('dispatchPaymentRequestCommand');

        $this->expectException(NotFoundHttpException::class);

        $this->controller()(self::HASH);
    }

    /**
     * @return iterable<string, array{0: string, 1: ?string}>
     */
    public static function notPayplugCaptures(): iterable
    {
        yield 'status request' => [PaymentRequestInterface::ACTION_STATUS, BancontactGatewayFactory::FACTORY_NAME];
        yield 'notify request' => [PaymentRequestInterface::ACTION_NOTIFY, PayPlugGatewayFactory::FACTORY_NAME];
        yield 'capture on another gateway' => [PaymentRequestInterface::ACTION_CAPTURE, 'offline'];
        yield 'capture on a method without gateway' => [PaymentRequestInterface::ACTION_CAPTURE, null];
    }

    public function testACaptureOnAnyPayplugGatewayIsAccepted(): void
    {
        $this->capture(['return_url' => self::RETURN_URL], 'payplug_new_method');
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_COMPLETED);

        self::assertSame(self::RETURN_URL . '&payplug_status=completed', $this->controller()(self::HASH)->getTargetUrl());
    }

    public function testACaptureOnTheCardGatewayIsAccepted(): void
    {
        $this->capture(['return_url' => self::RETURN_URL], PayPlugGatewayFactory::FACTORY_NAME);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_COMPLETED);

        self::assertSame(self::RETURN_URL . '&payplug_status=completed', $this->controller()(self::HASH)->getTargetUrl());
    }

    public function testThePaymentIsFinalisedThenTheShopperGoesToTheFront(): void
    {
        $capture = $this->capture(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL]);
        $this->repository->expects(self::once())->method('add')->with(self::callback(
            static fn (PaymentRequestInterface $status): bool => PaymentRequestInterface::ACTION_STATUS === $status->getAction() &&
                $status->getPayment() === $capture->getPayment(),
        ));
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_COMPLETED);

        $response = $this->controller()(self::HASH);

        self::assertSame(self::RETURN_URL . '&payplug_status=completed', $response->getTargetUrl());
        self::assertSame(302, $response->getStatusCode());
    }

    public function testACanceledPaymentGoesToTheFrontCancelUrl(): void
    {
        $this->capture(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL]);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_CANCELLED);

        $response = $this->controller()(self::HASH);

        self::assertSame(self::CANCEL_URL . '&payplug_status=canceled', $response->getTargetUrl());
    }

    public function testAFailedPaymentGoesToTheFrontReturnUrl(): void
    {
        $this->capture(['return_url' => self::RETURN_URL, 'cancel_url' => self::CANCEL_URL]);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_FAILED);

        self::assertSame(self::RETURN_URL . '&payplug_status=failed', $this->controller()(self::HASH)->getTargetUrl());
    }

    /**
     * A 3DS payment whose notification has not been applied yet: the front polls the Shop API.
     */
    public function testAPaymentNotFinalYetIsPending(): void
    {
        $this->capture(['return_url' => self::RETURN_URL]);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_NEW);

        self::assertSame(self::RETURN_URL . '&payplug_status=pending', $this->controller()(self::HASH)->getTargetUrl());
    }

    public function testAFrontUrlNoLongerAllowedFallsBackToTheShopFinalUrl(): void
    {
        $capture = $this->capture(['return_url' => self::RETURN_URL]);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_COMPLETED);
        $this->returnUrlProvider->method('getFinalUrl')->with($capture->getPayment())->willReturn(self::SHOP_FINAL_URL);
        $this->logger->expects(self::once())->method('warning')->with(
            self::stringContains('rejected'),
            self::callback(static fn (array $context): bool => 'return_url' === $context['field'] && 'not_allowed' === $context['reason']),
        );

        $response = $this->controller(['WEB_FR' => ['https://front.example.com/']])(self::HASH);

        self::assertSame(self::SHOP_FINAL_URL, $response->getTargetUrl());
    }

    public function testWithoutFrontUrlTheShopFinalUrlIsUsed(): void
    {
        $this->capture(null);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_COMPLETED);
        $this->returnUrlProvider->method('getFinalUrl')->willReturn(self::SHOP_FINAL_URL);

        self::assertSame(self::SHOP_FINAL_URL, $this->controller()(self::HASH)->getTargetUrl());
    }

    public function testWithoutFrontUrlNorShopTheRequestIsRefusedAfterTheStatusIsApplied(): void
    {
        $this->capture(null);
        $this->expectStatusRequestTurnsPaymentInto(PaymentInterface::STATE_COMPLETED);
        $this->returnUrlProvider->method('getFinalUrl')->willReturn(null);

        $this->expectException(BadRequestHttpException::class);

        $this->controller()(self::HASH);
    }

    /**
     * @param array<string, list<string>> $allowedReturnUrls
     */
    private function controller(
        array $allowedReturnUrls = ['WEB_FR' => ['http://localhost:3010/']],
    ): PaymentRequestReturnController
    {
        return new PaymentRequestReturnController(
            $this->repository,
            $this->factory,
            $this->announcer,
            new FrontUrlResolver(new FrontUrlValidator($allowedReturnUrls)),
            $this->returnUrlProvider,
            $this->logger,
        );
    }

    private function capture(
        mixed $payload,
        ?string $factoryName = BancontactGatewayFactory::FACTORY_NAME,
    ): PaymentRequest
    {
        $method = new PaymentMethod();
        if (null !== $factoryName) {
            $gatewayConfig = new GatewayConfig();
            $gatewayConfig->setFactoryName($factoryName);
            $method->setGatewayConfig($gatewayConfig);
        }

        $channel = new Channel();
        $channel->setCode('WEB_FR');
        $order = new Order();
        $order->setChannel($channel);
        $payment = new Payment();
        $payment->setOrder($order);

        $capture = new PaymentRequest($payment, $method);
        $capture->setPayload($payload);
        $this->repository->method('find')->with(self::HASH)->willReturn($capture);

        return $capture;
    }

    private function expectStatusRequestTurnsPaymentInto(string $state): void
    {
        $this->announcer->expects(self::once())->method('dispatchPaymentRequestCommand')->willReturnCallback(
            static function (PaymentRequestInterface $status) use ($state): void {
                self::assertSame(PaymentRequestInterface::ACTION_STATUS, $status->getAction());
                $status->getPayment()->setState($state);
            },
        );
    }
}
