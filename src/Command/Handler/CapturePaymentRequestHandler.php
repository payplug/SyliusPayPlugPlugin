<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use Payplug\Exception\HttpException;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CapturePaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PproPaymentMethods;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfigurationRefresherInterface;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproRefusalClassifier;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\FinalUrlProviderInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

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
        #[Autowire(service: 'sylius_shop.provider.order_pay.after_pay_url')]
        private UrlProviderInterface $afterPayUrlProvider,
        private LoggerInterface $logger,
        private PproConfigurationRefresherInterface $pproConfigurationRefresher,
        private PproRefusalClassifier $pproRefusalClassifier,
        #[Autowire(service: 'sylius_shop.provider.order_pay.final_url')]
        private FinalUrlProviderInterface $finalUrlProvider,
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

        $client = $this->apiClientFactory->createForPaymentMethod($method);

        $returnUrl = $this->afterPayUrlProvider->getUrl($paymentRequest, UrlGeneratorInterface::ABSOLUTE_URL);
        $data['hosted_payment'] = [
            'return_url' => $returnUrl,
            'cancel_url' => $returnUrl . '?&' . http_build_query(['status' => PayPlugApiClientInterface::STATUS_CANCELED]),
        ];

        // Replaces the shopper's payload, read above, by the body sent to PayPlug.
        $paymentRequest->setPayload($data);

        try {
            $payplugPayment = $client->createPayment($data);
        } catch (HttpException $exception) {
            $this->failPaymentRequest($paymentRequest, $payment, $method, $exception);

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
     * a few minutes ago), and the customer is sent back to the order page to pick another payment
     * method. No PayPlug payment exists after a refusal, so there is nothing to cancel.
     */
    private function failPaymentRequest(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        PaymentMethodInterface $method,
        HttpException $exception,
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
            $responseData['redirect_url'] = $this->finalUrlProvider->getUrl($payment, UrlGeneratorInterface::ABSOLUTE_URL);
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
