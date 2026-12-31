<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use PayPlug\SyliusPayPlugPlugin\Command\NotifyHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Handler\HostedFieldsWebhookNotificationHandler;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Exceptions\InvalidNotificationException;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Applies the outcome of the operation recorded on the payment at capture
 * (details['hosted_fields_operation_id']), as read back from PayPlug with the payment method's own
 * account. The received notification only triggers that read; its content is not used.
 */
#[AsMessageHandler]
final class NotifyHostedPaymentRequestHandler
{
    public function __construct(
        private PaymentRequestProviderInterface $paymentRequestProvider,
        private StateMachineInterface $stateMachine,
        private OperationStatusFetcherInterface $operationStatusFetcher,
        private HostedFieldsWebhookNotificationHandler $webhookNotificationHandler,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(NotifyHostedPaymentRequest $notifyHostedPaymentRequest): void
    {
        $paymentRequest = $this->paymentRequestProvider->provide($notifyHostedPaymentRequest);
        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $method = $payment->getMethod();
        if (!$method instanceof PaymentMethodInterface) {
            throw new \LogicException('The payment has no payment method, so its PayPlug account cannot be resolved.');
        }

        $operationId = self::resolveOperationId($payment->getDetails());
        if (null === $operationId) {
            $this->fail($paymentRequest, $payment, null, 'No PayPlug operation id is stored on the payment.');

            return;
        }

        try {
            $body = $this->operationStatusFetcher->getOperation($operationId, $method)['body'];
            $this->webhookNotificationHandler->treat($payment, $body, []);
        } catch (ApiException | InvalidNotificationException $e) {
            $this->fail($paymentRequest, $payment, $operationId, $e->getMessage());

            return;
        }

        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    private function fail(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        ?string $operationId,
        string $error,
    ): void {
        $this->logger->error('[PayPlug][UPC] Hosted payment notification could not be applied.', [
            'sylius_payment_id' => $payment->getId(),
            'hosted_fields_operation_id' => $operationId,
            'error' => $error,
        ]);
        $paymentRequest->setResponseData(['error' => $error]);
        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_FAIL);
    }

    /** @param mixed[] $details */
    private static function resolveOperationId(array $details): ?string
    {
        $operationId = $details['hosted_fields_operation_id'] ?? null;

        return \is_string($operationId) && '' !== $operationId ? $operationId : null;
    }
}
