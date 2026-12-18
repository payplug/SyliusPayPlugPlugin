<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Exception\Payment\PaymentNotCompletedException;
use PayPlug\SyliusPayPlugPlugin\Provider\Payment\ApplePayPaymentProvider;
use PayPlug\SyliusPayPlugPlugin\Url\ApplePayReturnUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnStatus;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnUrls;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\OrderBundle\Controller\OrderController as BaseOrderController;
use Sylius\Bundle\ResourceBundle\Controller\RequestConfiguration;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\OrderCheckoutStates;
use Sylius\Component\Core\OrderCheckoutTransitions;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Resource\Exception\UpdateHandlingException;
use Sylius\Component\Resource\ResourceActions;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Service\Attribute\Required;
use Webmozart\Assert\Assert;

#[AsController]
final class OrderController extends BaseOrderController
{
    private const APPLE_ERROR_RESPONSE_CODE = 0;

    private const APPLE_SUCCESS_RESPONSE_CODE = 1;

    private const APPLE_PAY_ROUTE_SYLIUS_CONFIGURATION = [
        'flash' => false,
        'repository' => [
            'method' => 'findOneBy',
            'arguments' => [['tokenValue' => '$tokenValue']],
        ],
    ];

    #[Required]
    public StateMachineInterface $stateMachineAbstraction;

    #[Required]
    public ApplePayPaymentProvider $applePayPaymentProvider;

    #[Required]
    public LockFactory $lockFactory;

    #[Required]
    public LoggerInterface $logger;

    #[Required]
    public ApplePayReturnUrlResolver $applePayReturnUrlResolver;

    #[Route(
        path: '/payplug/apple-pay/prepare/{tokenValue}',
        name: 'payplug_shop_checkout_apple_prepare',
        defaults: [
            '_sylius' => self::APPLE_PAY_ROUTE_SYLIUS_CONFIGURATION,
        ],
        methods: ['GET', 'POST'],
    )]
    public function initiateApplePaySessionAction(Request $request): Response
    {
        $configuration = $this->requestConfigurationFactory->create($this->metadata, $request);
        $resource = $this->findOrderOr404($configuration);

        $frontUrls = $this->resolveFrontUrls($request, $resource);
        if (null === $frontUrls) {
            return $this->invalidReturnUrlResponse();
        }

        if ($this->isPaid($resource)) {
            return $this->paidOrderResponse($frontUrls, $resource, Response::HTTP_OK);
        }

        return $this->preUpdateResponse($configuration, $resource) ??
            $this->initiateApplePaySession($request, $configuration, $resource, $frontUrls);
    }

    private function initiateApplePaySession(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
    ): Response {
        try {
            return $this->postUpdateResponse($configuration, $resource) ?? $this->startApplePaySession($request, $resource);
        } catch (UpdateHandlingException $exception) {
            $this->logError('Could update ApplePay order', $resource, $exception);

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $exception) {
            $this->logFailureCause('[Payplug] ApplePay prepare failed', $resource, $exception);
            $this->cancelProviderPayment($resource);

            return $this->failureResponse($request, $frontUrls, $resource);
        }
    }

    private function startApplePaySession(Request $request, OrderInterface $resource): JsonResponse
    {
        if ($this->stateMachineAbstraction->can($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_PAYMENT)) {
            $this->stateMachineAbstraction->apply($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_PAYMENT);
        }

        $payment = $this->applePayPaymentProvider->provide($request, $resource);

        $this->logger->info('[Payplug] ApplePay payment', [
            'order_id' => $resource->getId(),
            'payment_id' => $payment->getDetails()['payment_id'] ?? null,
        ]);
        $this->manager->flush();

        return new JsonResponse([
            'success' => true,
            'merchant_session' => $payment->getDetails()['merchant_session'],
        ]);
    }

    #[Route(
        path: '/payplug/apple-pay/complete/{tokenValue}',
        name: 'payplug_shop_checkout_apple_confirm',
        defaults: [
            '_sylius' => self::APPLE_PAY_ROUTE_SYLIUS_CONFIGURATION,
        ],
        methods: ['GET', 'POST'],
    )]
    public function confirmApplePayPaymentAction(Request $request): Response
    {
        $configuration = $this->requestConfigurationFactory->create($this->metadata, $request);
        $order = $this->findOrderOr404($configuration);

        $frontUrls = $this->resolveFrontUrls($request, $order);
        if (null === $frontUrls) {
            return $this->invalidReturnUrlResponse();
        }

        return $this->confirmUnlessPaid($request, $configuration, $order, $frontUrls);
    }

    private function confirmUnlessPaid(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $order,
        FrontReturnUrls $frontUrls,
    ): Response {
        if ($this->isPaid($order)) {
            return $this->paidOrderResponse($frontUrls, $order, Response::HTTP_BAD_REQUEST);
        }

        return $this->preUpdateResponse($configuration, $order) ??
            $this->confirmApplePayPayment($request, $configuration, $order, $frontUrls);
    }

    private function confirmApplePayPayment(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $order,
        FrontReturnUrls $frontUrls,
    ): Response {
        try {
            $lastPayment = $this->applePayPaymentProvider->patch($request, $order);
            if (PaymentInterface::STATE_COMPLETED !== $lastPayment->getState()) {
                throw new PaymentNotCompletedException();
            }
        } catch (\Exception | PaymentNotCompletedException $exception) {
            $dataResponse = [
                ...$this->failureData($request, $frontUrls, $order),
                'errors' => 'Payment not completed',
            ];

            $this->logFailureCause('Could not complete ApplePay payment', $order, $exception);

            return new JsonResponse([
                'success' => false,
                'data' => $dataResponse,
            ], Response::HTTP_BAD_REQUEST);
        }

        $this->manager->flush();

        $postEvent = $this->eventDispatcher->dispatchPostEvent(ResourceActions::UPDATE, $configuration, $order);

        return $postEvent->getResponse() ?? $this->completeApplePayOrder($request, $order, $frontUrls);
    }

    private function completeApplePayOrder(
        Request $request,
        OrderInterface $order,
        FrontReturnUrls $frontUrls,
    ): JsonResponse {
        if ($this->stateMachineAbstraction->can($order, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_COMPLETE)) {
            $this->stateMachineAbstraction->apply($order, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_COMPLETE);
        }

        $this->manager->flush();

        if ($frontUrls->isEmpty()) {
            $request->getSession()->set('sylius_order_id', $order->getId());
        }

        return new JsonResponse([
            'success' => true,
            'data' => [
                'returnUrl' => $this->successReturnUrl($frontUrls, $order),
                'responseToApple' => ['status' => self::APPLE_SUCCESS_RESPONSE_CODE],
            ],
        ], Response::HTTP_OK);
    }

    #[Route(
        path: '/payplug/apple-pay/cancel/{tokenValue}',
        name: 'payplug_shop_checkout_apple_cancel',
        defaults: [
            '_sylius' => self::APPLE_PAY_ROUTE_SYLIUS_CONFIGURATION,
        ],
        methods: ['GET', 'POST'],
    )]
    public function cancelApplePaySessionAction(Request $request): Response
    {
        $configuration = $this->requestConfigurationFactory->create($this->metadata, $request);
        $resource = $this->findOrderOr404($configuration);

        $frontUrls = $this->resolveFrontUrls($request, $resource);
        if (null === $frontUrls) {
            return $this->invalidReturnUrlResponse();
        }

        return $this->cancelUnlessPaid($request, $configuration, $resource, $frontUrls);
    }

    private function cancelUnlessPaid(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
    ): Response {
        if ($this->isPaid($resource)) {
            return $this->paidOrderResponse($frontUrls, $resource, Response::HTTP_OK);
        }

        $lock = $this->lockFactory->createLock('apple_pay_cancel' . $resource->getId());
        $lock->acquire(true);

        try {
            return $this->preUpdateResponse($configuration, $resource) ??
                $this->cancelWithinLock($request, $configuration, $resource, $frontUrls);
        } finally {
            $lock->release();
        }
    }

    private function cancelWithinLock(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
    ): Response {
        try {
            $this->resourceUpdateHandler->handle($resource, $configuration, $this->manager);

            return $this->postUpdateResponse($configuration, $resource) ??
                $this->returnShopperAfterCancel($request, $resource, $frontUrls);
        } catch (UpdateHandlingException $exception) {
            $this->logError('Could update ApplePay order', $resource, $exception);

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $exception) {
            $this->logError('Could not cancel ApplePay payment', $resource, $exception);

            return $this->failureResponse($request, $frontUrls, $resource);
        }
    }

    private function returnShopperAfterCancel(
        Request $request,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
    ): JsonResponse {
        $this->cancelProviderPayment($resource);

        if ($this->stateMachineAbstraction->can($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING)) {
            $this->stateMachineAbstraction->apply($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING);
        }
        $this->manager->flush();

        if ($frontUrls->isEmpty()) {
            $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');
        }

        return new JsonResponse([
            'success' => true,
            'data' => [
                'returnUrl' => $this->cancelReturnUrl($frontUrls, $resource),
                'responseToApple' => ['status' => self::APPLE_SUCCESS_RESPONSE_CODE],
            ],
        ]);
    }

    private function findOrderOr404(RequestConfiguration $configuration): OrderInterface
    {
        $this->isGrantedOr403($configuration, ResourceActions::UPDATE);

        $order = $this->findOr404($configuration);
        Assert::isInstanceOf($order, OrderInterface::class);

        return $order;
    }

    private function isPaid(OrderInterface $order): bool
    {
        return OrderPaymentStates::STATE_PAID === $order->getPaymentState();
    }

    /**
     * The response of a stopped pre-update event, or null to carry on.
     */
    private function preUpdateResponse(RequestConfiguration $configuration, OrderInterface $order): ?Response
    {
        /** @var ResourceControllerEvent $event */
        $event = $this->eventDispatcher->dispatchPreEvent(ResourceActions::UPDATE, $configuration, $order);

        if ($event->isStopped() && !$configuration->isHtmlRequest()) {
            throw new HttpException($event->getErrorCode(), $event->getMessage());
        }

        if (!$event->isStopped()) {
            return null;
        }

        return $event->getResponse() ?? new JsonResponse([], Response::HTTP_BAD_REQUEST);
    }

    /**
     * The response set by a post-update or initialize-update listener, or null to carry on.
     */
    private function postUpdateResponse(RequestConfiguration $configuration, OrderInterface $order): ?Response
    {
        return $this->eventDispatcher->dispatchPostEvent(ResourceActions::UPDATE, $configuration, $order)->getResponse() ??
            $this->eventDispatcher->dispatchInitializeEvent(ResourceActions::UPDATE, $configuration, $order)->getResponse();
    }

    private function cancelProviderPayment(OrderInterface $order): void
    {
        try {
            $this->applePayPaymentProvider->cancel($order);
            $this->manager->flush();
        } catch (\Throwable $throwable) {
            $this->logError('Could not cancel ApplePay payment', $order, $throwable);
        }
    }

    private function failureResponse(Request $request, FrontReturnUrls $frontUrls, OrderInterface $order): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'data' => $this->failureData($request, $frontUrls, $order),
        ], Response::HTTP_OK);
    }

    /**
     * Nothing was attempted: no "payment cancelled" flash.
     */
    private function paidOrderResponse(FrontReturnUrls $frontUrls, OrderInterface $order, int $statusCode): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'data' => [
                'returnUrl' => $this->failureReturnUrl($frontUrls, $order),
                'responseToApple' => ['status' => self::APPLE_ERROR_RESPONSE_CODE],
            ],
        ], $statusCode);
    }

    /**
     * @return array{returnUrl: string, responseToApple: array{status: int}}
     */
    private function failureData(Request $request, FrontReturnUrls $frontUrls, OrderInterface $order): array
    {
        if ($frontUrls->isEmpty()) {
            $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');
        }

        return [
            'returnUrl' => $this->failureReturnUrl($frontUrls, $order),
            'responseToApple' => ['status' => self::APPLE_ERROR_RESPONSE_CODE],
        ];
    }

    private function logError(string $message, OrderInterface $order, \Throwable $throwable): void
    {
        $this->logger->error($message, [
            'order_id' => $order->getId(),
            'code' => $throwable->getCode(),
            'message' => $throwable->getMessage(),
            'trace' => $throwable->getTraceAsString(),
        ]);
    }

    private function logFailureCause(string $message, OrderInterface $order, \Exception $exception): void
    {
        $this->logger->error($message, [
            'order_id' => $order->getId(),
            'exception_class' => $exception::class,
            'code' => $exception->getCode(),
            'message' => $exception->getMessage(),
        ]);
    }

    private function resolveFrontUrls(Request $request, OrderInterface $order): ?FrontReturnUrls
    {
        try {
            return $this->applePayReturnUrlResolver->resolve($request, $order);
        } catch (InvalidFrontUrlException $exception) {
            $this->logger->warning('[Payplug] ApplePay front return URL rejected', $exception->toLogContext());

            return null;
        }
    }

    private function successReturnUrl(FrontReturnUrls $frontUrls, OrderInterface $order): string
    {
        return $frontUrls->targetFor(FrontReturnStatus::COMPLETED) ??
            $this->redirectToRoute('sylius_shop_order_thank_you', ['_locale' => $order->getLocaleCode()])->getTargetUrl();
    }

    private function failureReturnUrl(FrontReturnUrls $frontUrls, OrderInterface $order): string
    {
        return $frontUrls->targetFor(FrontReturnStatus::FAILED) ?? $this->getApplePayNextRoute($order)->getTargetUrl();
    }

    private function cancelReturnUrl(FrontReturnUrls $frontUrls, OrderInterface $order): string
    {
        return $frontUrls->targetFor(FrontReturnStatus::CANCELED) ?? $this->getApplePayNextRoute($order)->getTargetUrl();
    }

    private function invalidReturnUrlResponse(): JsonResponse
    {
        return new JsonResponse([
            'success' => false,
            'data' => ['errors' => 'invalid_return_url'],
        ], Response::HTTP_BAD_REQUEST);
    }

    private function getApplePayNextRoute(OrderInterface $resource): RedirectResponse
    {
        $route = 'sylius_shop_checkout_select_payment';
        $parameters = ['_locale' => $resource->getLocaleCode()];

        if (
            OrderCheckoutStates::STATE_COMPLETED === $resource->getCheckoutState() ||
            OrderInterface::STATE_NEW === $resource->getState()
        ) {
            $route = 'sylius_shop_order_show';
            $parameters = [
                'tokenValue' => $resource->getTokenValue(),
                '_locale' => $resource->getLocaleCode(),
            ];
        }

        $this->logger->debug('[Payplug] Redirect', ['route' => $route]);

        return $this->redirectToRoute($route, $parameters);
    }
}
