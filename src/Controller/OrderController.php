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
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Service\Attribute\Required;

#[AsController]
final class OrderController extends BaseOrderController
{
    private const APPLE_ERROR_RESPONSE_CODE = 0;

    private const APPLE_SUCCESS_RESPONSE_CODE = 1;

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
        path: '/payplug/apple-pay/prepare/{id}',
        name: 'payplug_shop_checkout_apple_prepare',
        options: [
            '_sylius' => [
                'flash' => false,
            ],
        ],
        methods: ['GET', 'POST'],
    )]
    public function initiateApplePaySessionAction(Request $request): Response
    {
        $configuration = $this->requestConfigurationFactory->create($this->metadata, $request);
        $this->isGrantedOr403($configuration, ResourceActions::UPDATE);

        /** @var OrderInterface $resource */
        $resource = $this->findOr404($configuration);

        if (OrderPaymentStates::STATE_PAID === $resource->getPaymentState()) {
            throw new AccessDeniedException();
        }

        $frontUrls = $this->resolveFrontUrls($request, $resource);
        if (null === $frontUrls) {
            return $this->invalidReturnUrlResponse();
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
        } catch (\Exception) {
            $this->cancelApplePayPayment($resource);

            return $this->failureResponse($request, $frontUrls, $resource);
        }
    }

    private function startApplePaySession(Request $request, OrderInterface $resource): JsonResponse
    {
        if ($this->stateMachineAbstraction->can($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_PAYMENT)) {
            $this->stateMachineAbstraction->apply($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_PAYMENT);
        }

        $payment = $this->applePayPaymentProvider->provide($request, $resource);

        $this->logger->info('[Payplug] ApplePay payment', ['payment' => $payment, 'details' => $payment->getDetails()]);
        $this->manager->flush();

        return new JsonResponse([
            'success' => true,
            'merchant_session' => $payment->getDetails()['merchant_session'],
        ]);
    }

    #[Route(
        path: '/payplug/apple-pay/complete/{id}',
        name: 'payplug_shop_checkout_apple_confirm',
        options: [
            '_sylius' => [
                'flash' => false,
            ],
        ],
        methods: ['GET', 'POST'],
    )]
    public function confirmApplePayPaymentAction(Request $request): Response
    {
        $configuration = $this->requestConfigurationFactory->create($this->metadata, $request);
        $this->isGrantedOr403($configuration, ResourceActions::UPDATE);

        /** @var OrderInterface $order */
        $order = $this->findOr404($configuration);
        $frontUrls = $this->resolveFrontUrls($request, $order);
        if (null === $frontUrls) {
            return $this->invalidReturnUrlResponse();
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
                'message' => $exception->getMessage(),
            ];

            $this->logger->error('Could not complete ApplePay payment', ['exception' => $exception, 'data_response' => $dataResponse]);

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

        $request->getSession()->set('sylius_order_id', $order->getId());

        return new JsonResponse([
            'success' => true,
            'data' => [
                'returnUrl' => $this->successReturnUrl($frontUrls, $order),
                'responseToApple' => ['status' => self::APPLE_SUCCESS_RESPONSE_CODE],
            ],
        ], Response::HTTP_OK);
    }

    #[Route(
        path: '/payplug/apple-pay/cancel/{id}',
        name: 'payplug_shop_checkout_apple_cancel',
        options: [
            '_sylius' => [
                'flash' => false,
            ],
        ],
        methods: ['GET', 'POST'],
    )]
    public function cancelApplePaySessionAction(Request $request): Response
    {
        $configuration = $this->requestConfigurationFactory->create($this->metadata, $request);

        $this->isGrantedOr403($configuration, ResourceActions::UPDATE);

        /** @var OrderInterface $resource */
        $resource = $this->findOr404($configuration);
        $frontUrls = $this->resolveFrontUrls($request, $resource);
        if (null === $frontUrls) {
            return $this->invalidReturnUrlResponse();
        }

        $lock = $this->lockFactory->createLock('apple_pay_cancel' . $resource->getId());
        $lock->acquire(true);

        return $this->preUpdateResponse($configuration, $resource) ??
            $this->cancelApplePaySession($request, $configuration, $resource, $frontUrls, $lock);
    }

    private function cancelApplePaySession(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
        LockInterface $lock,
    ): Response {
        try {
            $this->resourceUpdateHandler->handle($resource, $configuration, $this->manager);

            return $this->postUpdateResponse($configuration, $resource) ??
                $this->cancelApplePayOrder($request, $resource, $frontUrls, $lock);
        } catch (UpdateHandlingException $exception) {
            $this->logError('Could update ApplePay order', $resource, $exception);

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $exception) {
            $this->logError('Could not cancel ApplePay payment', $resource, $exception);

            return $this->failureResponse($request, $frontUrls, $resource);
        }
    }

    private function cancelApplePayOrder(
        Request $request,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
        LockInterface $lock,
    ): JsonResponse {
        $this->cancelApplePayPayment($resource);

        if ($this->stateMachineAbstraction->can($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING)) {
            $this->stateMachineAbstraction->apply($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING);
        }
        $this->manager->flush();

        $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');

        $response = new JsonResponse([
            'success' => true,
            'data' => [
                'returnUrl' => $this->cancelReturnUrl($frontUrls, $resource),
                'responseToApple' => ['status' => self::APPLE_SUCCESS_RESPONSE_CODE],
            ],
        ]);

        $lock->release();

        return $response;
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

    private function cancelApplePayPayment(OrderInterface $order): void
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
     * @return array{returnUrl: string, responseToApple: array{status: int}}
     */
    private function failureData(Request $request, FrontReturnUrls $frontUrls, OrderInterface $order): array
    {
        $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');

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
        $redirect = $this->redirectToRoute('sylius_shop_checkout_select_payment', ['_locale' => $resource->getLocaleCode()]);

        if (OrderCheckoutStates::STATE_COMPLETED === $resource->getCheckoutState()) {
            $redirect = $this->redirectToRoute('sylius_shop_order_show', [
                'tokenValue' => $resource->getTokenValue(),
                '_locale' => $resource->getLocaleCode(),
            ]);
        }

        if (OrderInterface::STATE_NEW === $resource->getState()) {
            $redirect = $this->redirectToRoute('sylius_shop_order_show', [
                'tokenValue' => $resource->getTokenValue(),
                '_locale' => $resource->getLocaleCode(),
            ]);
        }

        $this->logger->debug('[Payplug] Redirect', ['redirect' => $redirect, 'targetUrl' => $redirect->getTargetUrl()]);

        return $redirect;
    }
}
