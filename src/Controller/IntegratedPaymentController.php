<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Payplug\Exception\NotFoundException;
use Payplug\Exception\PayplugException;
use Payplug\Resource\Payment as PayplugPayment;
use Payplug\Resource\PaymentAuthorization;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class IntegratedPaymentController extends AbstractController
{
    private const CSRF_TOKEN_ID_PREFIX = 'payplug_integrated_payment_';

    /**
     * @param RepositoryInterface<\Sylius\Component\Core\Model\PaymentMethodInterface> $paymentMethodRepository
     */
    public function __construct(
        private CartContextInterface $cartContext,
        private RepositoryInterface $paymentMethodRepository,
        private OrderRepositoryInterface $orderRepository,
        private PayPlugPaymentDataCreator $paymentDataCreator,
        private PayPlugApiClientFactoryInterface $apiClientFactory,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The InitPayment action is called when the user clicks on the "Pay" button from the integratedPayment iframe.
     *
     * The actual payment (ie latest in cart state) of the order is sent to Payplug,
     * specifying the IntegratedPayment integration.
     *
     * @see https://docs.payplug.com/api/integratedref.html#trigger-a-payment
     */
    #[Route(path: '/{_locale}/payplug/integrated-payment/init/{paymentMethodId}', name: 'payplug_sylius_integrated_payment_init', methods: ['POST'])]
    public function initPaymentAction(Request $request, int $paymentMethodId): Response
    {
        $order = null;
        if (\is_string($orderToken = $request->query->get('orderToken'))) {
            $order = $this->orderRepository->findOneByTokenValue($orderToken);
        }
        if (!$order instanceof \Sylius\Component\Order\Model\OrderInterface) {
            $order = $this->cartContext->getCart();
        }
        if (!$order instanceof OrderInterface) {
            throw $this->createNotFoundException('No order found');
        }

        $payment = $order->getLastPayment();
        if (!$payment instanceof PaymentInterface) {
            throw $this->createNotFoundException('No payment available');
        }

        $refusal = $this->refuseInvalidCsrfToken($request, $order) ?? $this->refuseNonPayable($order, $payment);
        if (null !== $refusal) {
            return $refusal;
        }

        // The id is shopper-supplied, so it is resolved against the order before anything is
        // done with it — see resolvePaymentMethod().
        $paymentMethod = $this->resolvePaymentMethod($paymentMethodId, $order);
        $apiClient = $this->apiClientFactory->createForPaymentMethod($paymentMethod);

        $refusal = $this->refuseSettledPayPlugPayment($order, $payment, $paymentMethod, $apiClient);
        if (null !== $refusal) {
            return $refusal;
        }

        $payment->setMethod($paymentMethod);

        try {
            $paymentData = $this->paymentDataCreator->create($payment);
        } catch (InvalidPaymentRequestPayloadException $exception) {
            $this->logger->warning('[PayPlug] Integrated Payment refused: the selected saved card cannot be used.', [
                'codes' => array_column($exception->getViolations(), 'code'),
            ]);

            return new JsonResponse(['error' => $exception->getViolationCode()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // Mandatory
        $paymentData['integration'] = PayPlugApiClientInterface::INTEGRATED_PAYMENT_INTEGRATION;
        $logContext = ['order_id' => $order->getId(), 'payment_id' => $payment->getId()];
        $this->logger->debug('[PayPlug] Integrated Payment creation', $logContext);

        $payplugPayment = $apiClient->createPayment($paymentData->getArrayCopy());
        $this->logger->debug('[PayPlug] Integrated Payment created', [
            ...$logContext,
            'payplug_payment_id' => $payplugPayment->id,
        ]);

        $paymentData['payment_id'] = $payplugPayment->id;
        $paymentData['is_live'] = $payplugPayment->is_live;
        $payment->setDetails($paymentData->getArrayCopy());

        $this->entityManager->flush();

        return new JsonResponse([
            'payment_id' => $payplugPayment->id,
        ], Response::HTTP_CREATED);
    }

    /**
     * Per order, so a token issued for one order cannot be used on another.
     */
    public static function csrfTokenId(OrderInterface $order): string
    {
        /** @var int|string|null $orderId */
        $orderId = $order->getId();

        return self::CSRF_TOKEN_ID_PREFIX . $orderId;
    }

    /**
     * The token manager is only registered while CSRF protection is enabled in the application: the
     * check is skipped without it.
     */
    private function refuseInvalidCsrfToken(Request $request, OrderInterface $order): ?JsonResponse
    {
        if (!$this->container->has('security.csrf.token_manager')) {
            return null;
        }

        $token = $request->request->all()['_csrf_token'] ?? null;
        if (\is_string($token) && $this->isCsrfTokenValid(self::csrfTokenId($order), $token)) {
            return null;
        }

        return $this->refuse('invalid_csrf_token', Response::HTTP_FORBIDDEN, ['order_id' => $order->getId()]);
    }

    private function refuseNonPayable(OrderInterface $order, PaymentInterface $payment): ?JsonResponse
    {
        if (OrderPaymentStates::STATE_PAID === $order->getPaymentState()) {
            return $this->refuse('order_already_paid', Response::HTTP_CONFLICT, ['order_id' => $order->getId()]);
        }

        if (!\in_array($payment->getState(), [PaymentInterface::STATE_CART, PaymentInterface::STATE_NEW], true)) {
            return $this->refuse('payment_not_payable', Response::HTTP_CONFLICT, [
                'order_id' => $order->getId(),
                'payment_id' => $payment->getId(),
                'payment_state' => $payment->getState(),
            ]);
        }

        return null;
    }

    /**
     * The stored PayPlug payment may be paid before its IPN reaches Sylius. Replacing its id then
     * would leave that IPN without a matching payment, so it is only replaced once PayPlug says it
     * is neither paid nor authorized, or does not know it.
     */
    private function refuseSettledPayPlugPayment(
        OrderInterface $order,
        PaymentInterface $payment,
        PaymentMethodInterface $newMethod,
        PayPlugApiClientInterface $newClient,
    ): ?JsonResponse {
        $payplugPaymentId = $payment->getDetails()['payment_id'] ?? null;
        if (!\is_string($payplugPaymentId) || '' === $payplugPaymentId) {
            return null;
        }

        $context = [
            'order_id' => $order->getId(),
            'payment_id' => $payment->getId(),
            'payplug_payment_id' => $payplugPaymentId,
        ];

        try {
            $apiClient = $this->clientOfStoredPayment($payment, $newMethod, $newClient);
            $isSettled = $this->isPaidOrAuthorized($apiClient->retrieve($payplugPaymentId));
        } catch (NotFoundException) {
            $isSettled = false;
        } catch (PayplugException | GatewayConfigurationException) {
            return $this->refuse('payment_status_unavailable', Response::HTTP_SERVICE_UNAVAILABLE, $context);
        }

        return $isSettled ? $this->refuse('payment_not_payable', Response::HTTP_CONFLICT, $context) : null;
    }

    /**
     * The stored PayPlug payment belongs to the account of the method it was created with, which the
     * shopper may have changed since.
     */
    private function clientOfStoredPayment(
        PaymentInterface $payment,
        PaymentMethodInterface $newMethod,
        PayPlugApiClientInterface $newClient,
    ): PayPlugApiClientInterface {
        $method = $payment->getMethod();
        $isPayPlug = \str_contains($method?->getGatewayConfig()?->getFactoryName() ?? '', 'payplug');

        return null === $method || $method === $newMethod || !$isPayPlug
            ? $newClient
            : $this->apiClientFactory->createForPaymentMethod($method);
    }

    private function isPaidOrAuthorized(PayplugPayment $payplugPayment): bool
    {
        if (true === $payplugPayment->__get('is_paid')) {
            return true;
        }

        $authorization = $payplugPayment->__isset('authorization') ? $payplugPayment->__get('authorization') : null;

        return $authorization instanceof PaymentAuthorization &&
            $authorization->__isset('expires_at') &&
            $authorization->__get('expires_at') > time();
    }

    /**
     * @param array<string, mixed> $context
     */
    private function refuse(string $error, int $status, array $context): JsonResponse
    {
        $this->logger->warning('[PayPlug] Integrated Payment refused: ' . $error, $context);

        return new JsonResponse(['error' => $error], $status);
    }

    /**
     * Resolves the shopper-supplied payment method id, refusing anything the order could not
     * legitimately be paid with.
     *
     * The channel check is the load-bearing one. Since PRE-3628 several CB gateway configs may
     * coexist, one per channel, each connected to a different PayPlug account, and
     * createForPaymentMethod() faithfully resolves whichever account this id names. Without it a
     * shopper checking out on channel A could pass channel B's payment method id and have the
     * payment created on merchant B's account, while the IPN — resolving the same method — verifies
     * against B's key and marks order A paid.
     */
    private function resolvePaymentMethod(int $paymentMethodId, OrderInterface $order): PaymentMethodInterface
    {
        $paymentMethod = $this->paymentMethodRepository->find($paymentMethodId);

        if (!$paymentMethod instanceof PaymentMethodInterface) {
            throw $this->createNotFoundException();
        }

        if (PayPlugGatewayFactory::FACTORY_NAME !== $paymentMethod->getGatewayConfig()?->getFactoryName()) {
            throw new BadRequestHttpException('Unsupported payment method of Integrated Payment');
        }

        if (!$paymentMethod->isEnabled()) {
            throw new BadRequestHttpException('The payment method is not enabled.');
        }

        if (!$this->isAvailableOnChannelOf($paymentMethod, $order)) {
            throw new BadRequestHttpException('The payment method is not available on this channel.');
        }

        return $paymentMethod;
    }

    /**
     * Matched on channel code rather than object identity, the same way
     * GatewayChannelConflictChecker does: the order and the payment method may carry channel
     * instances from different unit-of-work states.
     */
    private function isAvailableOnChannelOf(PaymentMethodInterface $paymentMethod, OrderInterface $order): bool
    {
        $channelCode = $order->getChannel()?->getCode();

        if (null === $channelCode) {
            return false;
        }

        foreach ($paymentMethod->getChannels() as $channel) {
            if ($channelCode === $channel->getCode()) {
                return true;
            }
        }

        return false;
    }
}
