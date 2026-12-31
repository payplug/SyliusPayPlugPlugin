<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use Payplug\Exception\HttpException;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CapturePaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PproPaymentMethods;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfigurationRefresherInterface;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproRefusalClassifier;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnStatus;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnUrls;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProviderInterface;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CapturePaymentRequestHandler
{
    private const PPRO_NOT_AVAILABLE_MESSAGE = 'payplug_sylius_payplug_plugin.error.ppro_not_available';

    private const PAYMENT_ERROR_MESSAGE = 'payplug_sylius_payplug_plugin.error.api_unknow_error';

    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private StateMachineInterface $stateMachine,
        private PayPlugApiClientFactoryInterface $apiClientFactory,
        private PayPlugPaymentDataCreator $paymentDataCreator,
        private ReturnUrlProviderInterface $returnUrlProvider,
        private FrontUrlResolver $frontUrlResolver,
        private LoggerInterface $logger,
        private PproConfigurationRefresherInterface $pproConfigurationRefresher,
        private PproRefusalClassifier $pproRefusalClassifier,
        private RequestStack $requestStack,
        private PaymentRequestPayloadReader $payloadReader,
        private CheckoutSessionReader $checkoutSession,
    ) {}

    public function __invoke(CapturePaymentRequest $capturePaymentRequest): void
    {
        // Retrieve the current PaymentRequest based on the hash provided in the CapturePaymentRequest command
        $paymentRequest = $this->paymentRequestProvider->provide($capturePaymentRequest);
        /** @var \Sylius\Component\Core\Model\PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $method = $payment->getMethod();
        if (null === $method) {
            throw new \LogicException('Payment method is not set for the payment.');
        }

        try {
            $frontUrls = $this->frontUrlResolver->resolve($paymentRequest);
            $hostedPayment = [
                'return_url' => $this->returnUrlProvider->getReturnUrl($paymentRequest, $frontUrls),
                'cancel_url' => $this->returnUrlProvider->getCancelUrl($paymentRequest, $frontUrls),
            ];
        } catch (InvalidFrontUrlException $exception) {
            $this->rejectFrontUrl($paymentRequest, $exception);

            return;
        }

        if (
            PayPlugApiClientInterface::STATUS_CREATED === ($payment->getDetails()['status'] ?? null) &&
            ($payment->getDetails()['factory_name'] ?? null) === $method->getGatewayConfig()?->getFactoryName()
        ) {
            $paymentRequest->setResponseData([
                'retry' => true,
                'message' => 'Payment already created',
                'payment_id' => $payment->getDetails()['payment_id'] ?? 'unknown',
                'redirect_url' => $payment->getDetails()['redirect_url'] ?? null, // @phpstan-ignore-line
            ]);

            $this->stateMachine->apply(
                $paymentRequest,
                PaymentRequestTransitions::GRAPH,
                PaymentRequestTransitions::TRANSITION_COMPLETE,
            );

            return;
        }

        try {
            $payload = $this->payloadReader->read($paymentRequest->getPayload(), $method->getGatewayConfig()?->getFactoryName());
            $this->payloadReader->assertOneyChoiceOffered($payload, $method->getGatewayConfig());
            $data = $this->paymentDataCreator->create($payment, [], $payload)->getArrayCopy();
        } catch (InvalidPaymentRequestPayloadException $exception) {
            $this->refusePayload($paymentRequest, $method, $exception);

            return;
        }

        $data['hosted_payment'] = $hostedPayment;
        $this->createPayplugPayment($paymentRequest, $payment, $method, $data, $frontUrls);
    }

    /**
     * Sends the payment to PayPlug, then stores its id and redirect URL on the payment and the
     * payment request, or fails the payment request when PayPlug refuses it.
     *
     * @param array<mixed> $data the body sent to PayPlug
     */
    private function createPayplugPayment(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        PaymentMethodInterface $method,
        array $data,
        FrontReturnUrls $frontUrls,
    ): void {
        $client = $this->apiClientFactory->createForPaymentMethod($method);

        // Replaces the shopper's payload, already read by __invoke(), by the body sent to PayPlug and the front URLs.
        $paymentRequest->setPayload([...$data, ...$frontUrls->toPayload()]);

        try {
            $payplugPayment = $client->createPayment($data);
        } catch (HttpException $exception) {
            $this->failPaymentRequest($paymentRequest, $payment, $method, $exception, $frontUrls);

            return;
        }
        $arrayPayplugPayment = (array) $payplugPayment;
        $payment->setDetails([
            ...$payment->getDetails(),
            'status' => PayPlugApiClientInterface::STATUS_CREATED,
            'factory_name' => $method->getGatewayConfig()?->getFactoryName(),
            'payment_id' => $payplugPayment->__get('id'),
            'payplug_response' => $arrayPayplugPayment,
            'redirect_url' => $payplugPayment->hosted_payment->payment_url, // @phpstan-ignore-line
        ]);

        $paymentRequest->setResponseData(array_merge($arrayPayplugPayment, [
            'payment_id' => $payplugPayment->__get('id'),
            'redirect_url' => $payplugPayment->hosted_payment->payment_url, // @phpstan-ignore-line
        ]));

        $this->stateMachine->apply(
            $paymentRequest,
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_COMPLETE,
        );
    }

    private function refusePayload(
        PaymentRequestInterface $paymentRequest,
        PaymentMethodInterface $method,
        InvalidPaymentRequestPayloadException $exception,
    ): void {
        $this->logger->warning('[PayPlug] Payment request refused: invalid payment request payload.', [
            'factory_name' => $method->getGatewayConfig()?->getFactoryName(),
            'codes' => array_column($exception->getViolations(), 'code'),
        ]);
        $paymentRequest->setResponseData($exception->toResponseData());
        $this->addErrorFlash(self::PAYMENT_ERROR_MESSAGE);
        $this->stateMachine->apply(
            $paymentRequest,
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_FAIL,
        );
    }

    /**
     * A PPRO payment refused for its billing country or its amount means the stored PayPlug limits
     * let the method be shown where PayPlug does not accept it: they are refreshed (unless they were
     * a few minutes ago), and the customer is sent back to the front return URL, or else the order
     * page, to pick another payment method. No PayPlug payment exists after a refusal, so there is nothing to cancel.
     */
    private function failPaymentRequest(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        PaymentMethodInterface $method,
        HttpException $exception,
        FrontReturnUrls $frontUrls,
    ): void {
        $responseBody = $exception->getHttpResponse();
        $decoded = \json_decode($responseBody, true);
        /** @var array<string, mixed> $responseData */
        $responseData = \is_array($decoded) ? $decoded : [];
        $factoryName = $method->getGatewayConfig()?->getFactoryName();

        $refusal = PproPaymentMethods::isPpro($factoryName) ? $this->pproRefusalClassifier->classify($responseBody) : null;

        if (null === $refusal) {
            $this->logger->error('[PayPlug] Payment creation failed', ['factory_name' => $factoryName, 'response' => $responseBody]);
        } else {
            // Flushed by the doctrine_transaction middleware of the payment request command bus.
            // Throttled, so repeated refusals do not each call PayPlug.
            $refresh = $this->pproConfigurationRefresher->refreshIfStale($method, false);
            $this->logger->info('[PayPlug] PPRO payment refused for its billing country or amount.', [
                'factory_name' => $factoryName,
                'refusal' => $refusal,
                'limits_refreshed' => $refresh->refreshed && !$refresh->skipped,
            ]);
            $redirectUrl = $frontUrls->targetFor(FrontReturnStatus::FAILED) ?? $this->returnUrlProvider->getFinalUrl($payment);
            if (null !== $redirectUrl) {
                $responseData['redirect_url'] = $redirectUrl;
            }
            $responseData['error'] = self::PPRO_NOT_AVAILABLE_MESSAGE;
            $this->addErrorFlash(self::PPRO_NOT_AVAILABLE_MESSAGE);
        }

        $paymentRequest->setResponseData($responseData);
        $this->stateMachine->apply(
            $paymentRequest,
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_FAIL,
        );
    }

    private function rejectFrontUrl(PaymentRequestInterface $paymentRequest, InvalidFrontUrlException $exception): void
    {
        $this->logger->warning('[PayPlug] Front return URL rejected, no payment created.', $exception->toLogContext());
        $paymentRequest->setResponseData($exception->toResponseData());
        $this->stateMachine->apply(
            $paymentRequest,
            PaymentRequestTransitions::GRAPH,
            PaymentRequestTransitions::TRANSITION_FAIL,
        );
    }

    /**
     * Only for the Twig checkout: a decoupled frontend reads `redirect_url` and `error` from the
     * response data, and a flash would stay in its session until some unrelated page shows it.
     * No session is touched on a stateless firewall, a stateless route or in a worker.
     */
    private function addErrorFlash(string $message): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || 'html' !== $request->getRequestFormat() || $request->isXmlHttpRequest()) {
            return;
        }

        $session = $this->checkoutSession->session();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }
    }
}
