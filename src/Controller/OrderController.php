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

        return $this->initiateApplePaySession($request, $configuration, $resource, $frontUrls);
    }

    private function initiateApplePaySession(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
    ): Response {
        /** @var ResourceControllerEvent $event */
        $event = $this->eventDispatcher->dispatchPreEvent(ResourceActions::UPDATE, $configuration, $resource);

        if ($event->isStopped() && !$configuration->isHtmlRequest()) {
            throw new HttpException($event->getErrorCode(), $event->getMessage());
        }

        if ($event->isStopped()) {
            $eventResponse = $event->getResponse();
            if (null !== $eventResponse) {
                return $eventResponse;
            }

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        }

        try {
            $postEvent = $this->eventDispatcher->dispatchPostEvent(ResourceActions::UPDATE, $configuration, $resource);

            $postEventResponse = $postEvent->getResponse();

            if ($postEventResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                return $postEventResponse;
            }

            $initializeEvent = $this->eventDispatcher->dispatchInitializeEvent(ResourceActions::UPDATE, $configuration, $resource);
            $initializeEventResponse = $initializeEvent->getResponse();

            if ($initializeEventResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                return $initializeEventResponse;
            }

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
        } catch (UpdateHandlingException $exception) {
            $this->logger->error('Could update ApplePay order', [
                'order_id' => $resource->getId(),
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        } catch (\Exception) {
            try {
                $this->applePayPaymentProvider->cancel($resource);
                $this->manager->flush();
            } catch (\Throwable $throwable) {
                $this->logger->error('Could not cancel ApplePay payment', [
                    'order_id' => $resource->getId(),
                    'code' => $throwable->getCode(),
                    'message' => $throwable->getMessage(),
                    'trace' => $throwable->getTraceAsString(),
                ]);
            }

            $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');
            $dataResponse = [];
            $dataResponse['returnUrl'] = $this->failureReturnUrl($frontUrls, $resource);
            $dataResponse['responseToApple'] = ['status' => self::APPLE_ERROR_RESPONSE_CODE];

            $response = [
                'success' => false,
                'data' => $dataResponse,
            ];

            return new JsonResponse($response, Response::HTTP_OK);
        }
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

        return $this->confirmApplePayPayment($request, $configuration, $order, $frontUrls);
    }

    private function confirmApplePayPayment(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $order,
        FrontReturnUrls $frontUrls,
    ): Response {
        /** @var ResourceControllerEvent $event */
        $event = $this->eventDispatcher->dispatchPreEvent(ResourceActions::UPDATE, $configuration, $order);
        if ($event->isStopped() && !$configuration->isHtmlRequest()) {
            throw new HttpException($event->getErrorCode(), $event->getMessage());
        }
        if ($event->isStopped()) {
            $eventResponse = $event->getResponse();
            if (null !== $eventResponse) {
                return $eventResponse;
            }

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        }

        try {
            $lastPayment = $this->applePayPaymentProvider->patch($request, $order);
            if (PaymentInterface::STATE_COMPLETED !== $lastPayment->getState()) {
                throw new PaymentNotCompletedException();
            }
        } catch (\Exception | PaymentNotCompletedException $exception) {
            $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');

            $dataResponse = [];
            $dataResponse['returnUrl'] = $this->failureReturnUrl($frontUrls, $order);
            $dataResponse['responseToApple'] = ['status' => self::APPLE_ERROR_RESPONSE_CODE];
            $dataResponse['errors'] = 'Payment not completed';
            $dataResponse['message'] = $exception->getMessage();

            $this->logger->error('Could not complete ApplePay payment', ['exception' => $exception, 'data_response' => $dataResponse]);

            $response = [
                'success' => false,
                'data' => $dataResponse,
            ];

            return new JsonResponse($response, Response::HTTP_BAD_REQUEST);
        }

        $this->manager->flush();

        $postEvent = $this->eventDispatcher->dispatchPostEvent(ResourceActions::UPDATE, $configuration, $order);

        $postEventResponse = $postEvent->getResponse();

        if ($postEventResponse instanceof \Symfony\Component\HttpFoundation\Response) {
            return $postEventResponse;
        }

        if ($this->stateMachineAbstraction->can($order, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_COMPLETE)) {
            $this->stateMachineAbstraction->apply($order, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_COMPLETE);
        }

        $this->manager->flush();

        $request->getSession()->set('sylius_order_id', $order->getId());
        $dataResponse = [];
        $dataResponse['returnUrl'] = $this->successReturnUrl($frontUrls, $order);
        $dataResponse['responseToApple'] = ['status' => self::APPLE_SUCCESS_RESPONSE_CODE];

        $response = [
            'success' => true,
            'data' => $dataResponse,
        ];

        return new JsonResponse($response, Response::HTTP_OK);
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

        return $this->cancelApplePaySession($request, $configuration, $resource, $frontUrls);
    }

    private function cancelApplePaySession(
        Request $request,
        RequestConfiguration $configuration,
        OrderInterface $resource,
        FrontReturnUrls $frontUrls,
    ): Response {
        $lock = $this->lockFactory->createLock('apple_pay_cancel' . $resource->getId());
        $lock->acquire(true);

        /** @var ResourceControllerEvent $event */
        $event = $this->eventDispatcher->dispatchPreEvent(ResourceActions::UPDATE, $configuration, $resource);

        if ($event->isStopped() && !$configuration->isHtmlRequest()) {
            throw new HttpException($event->getErrorCode(), $event->getMessage());
        }

        if ($event->isStopped()) {
            $eventResponse = $event->getResponse();
            if (null !== $eventResponse) {
                return $eventResponse;
            }

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->resourceUpdateHandler->handle($resource, $configuration, $this->manager);

            $postEvent = $this->eventDispatcher->dispatchPostEvent(ResourceActions::UPDATE, $configuration, $resource);

            $postEventResponse = $postEvent->getResponse();

            if ($postEventResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                return $postEventResponse;
            }

            $initializeEvent = $this->eventDispatcher->dispatchInitializeEvent(ResourceActions::UPDATE, $configuration, $resource);

            $initializeEventResponse = $initializeEvent->getResponse();

            if ($initializeEventResponse instanceof \Symfony\Component\HttpFoundation\Response) {
                return $initializeEventResponse;
            }

            try {
                $this->applePayPaymentProvider->cancel($resource);
                $this->manager->flush();
            } catch (\Throwable $throwable) {
                $this->logger->error('Could not cancel ApplePay payment', [
                    'order_id' => $resource->getId(),
                    'code' => $throwable->getCode(),
                    'message' => $throwable->getMessage(),
                    'trace' => $throwable->getTraceAsString(),
                ]);
            }

            if ($this->stateMachineAbstraction->can($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING)) {
                $this->stateMachineAbstraction->apply($resource, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_SELECT_SHIPPING);
            }
            $this->manager->flush();

            $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');

            $dataResponse = [];
            $dataResponse['returnUrl'] = $this->cancelReturnUrl($frontUrls, $resource);
            $dataResponse['responseToApple'] = ['status' => self::APPLE_SUCCESS_RESPONSE_CODE];

            $response = [
                'success' => true,
                'data' => $dataResponse,
            ];

            $lock->release();

            return new JsonResponse($response);
        } catch (UpdateHandlingException $exception) {
            $this->logger->error('Could update ApplePay order', [
                'order_id' => $resource->getId(),
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return new JsonResponse([], Response::HTTP_BAD_REQUEST);
        } catch (\Exception $exception) {
            $this->logger->error('Could not cancel ApplePay payment', [
                'order_id' => $resource->getId(),
                'code' => $exception->getCode(),
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            $request->getSession()->getFlashBag()->add('error', 'sylius.payment.cancelled');

            $dataResponse = [];
            $dataResponse['returnUrl'] = $this->failureReturnUrl($frontUrls, $resource);
            $dataResponse['responseToApple'] = ['status' => self::APPLE_ERROR_RESPONSE_CODE];

            $response = [
                'success' => false,
                'data' => $dataResponse,
            ];

            return new JsonResponse($response, Response::HTTP_OK);
        }
    }

    private function resolveFrontUrls(Request $request, OrderInterface $order): ?FrontReturnUrls
    {
        try {
            return $this->applePayReturnUrlResolver->resolve($request, $order);
        } catch (InvalidFrontUrlException $exception) {
            $this->logger->warning('[Payplug] ApplePay front return URL rejected', [
                'field' => $exception->getField(),
                'reason' => $exception->getReason(),
            ]);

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
        return $frontUrls->cancelTargetFor(FrontReturnStatus::FAILED) ?? $this->getApplePayNextRoute($order)->getTargetUrl();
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
