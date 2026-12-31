<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use Payplug\Exception\NotFoundException;
use Payplug\Exception\PayplugException;
use Payplug\Resource\APIResource;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureIntegratedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\PayPlugPaymentDetails;
use PayPlug\SyliusPayPlugPlugin\Resolver\LockedPaymentRequestResolver;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Creates the PayPlug payment a decoupled front pays with the Integrated Payment library, and
 * returns its id. The amount, the currency and the id always come from the server.
 */
#[AsMessageHandler]
final class CaptureIntegratedPaymentRequestHandler
{
    public const ERROR_NOT_PAYABLE = 'payment_not_payable';

    public const ERROR_ALREADY_PAID = 'payment_already_paid';

    public const ERROR_CREATION_FAILED = 'payment_creation_failed';

    private const FAILURE_ABORTED = 'aborted';

    private const SETTLED_STATUSES = [
        PayPlugApiClientInterface::STATUS_CAPTURED,
        PayPlugApiClientInterface::STATUS_AUTHORIZED,
    ];

    public function __construct(
        private LockedPaymentRequestResolver $paymentRequestResolver,
        private StateMachineInterface $stateMachine,
        private PayPlugApiClientFactoryInterface $apiClientFactory,
        private PayPlugPaymentDataCreator $paymentDataCreator,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(CaptureIntegratedPaymentRequest $captureIntegratedPaymentRequest): void
    {
        $paymentRequest = $this->paymentRequestResolver->resolve($captureIntegratedPaymentRequest);
        if (null === $paymentRequest) {
            return;
        }

        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $responseData = $this->resolveResponseData($payment);
        $paymentRequest->setResponseData($responseData);
        $this->stateMachine->apply(
            $paymentRequest,
            PaymentRequestTransitions::GRAPH,
            isset($responseData['error']) ? PaymentRequestTransitions::TRANSITION_FAIL : PaymentRequestTransitions::TRANSITION_COMPLETE,
        );
    }

    /** @return array<string, mixed> */
    private function resolveResponseData(PaymentInterface $payment): array
    {
        $isSettled = \in_array($payment->getDetails()['status'] ?? null, self::SETTLED_STATUSES, true);
        if ($isSettled || PaymentInterface::STATE_NEW !== $payment->getState()) {
            return $this->refuse($payment, self::ERROR_NOT_PAYABLE);
        }

        try {
            return $this->reuseOrCreate($payment);
        } catch (PayplugException $e) {
            $this->logger->error('[PayPlug] Integrated payment creation failed.', [
                'sylius_payment_id' => $payment->getId(),
                'exception_class' => $e::class,
                'code' => $e->getCode(),
                'error' => $e->getMessage(),
            ]);

            return ['error' => self::ERROR_CREATION_FAILED];
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PayplugException
     */
    private function reuseOrCreate(PaymentInterface $payment): array
    {
        $method = $payment->getMethod() ?? throw new \LogicException('Payment method is not set for the payment.');
        $client = $this->apiClientFactory->createForPaymentMethod($method);
        $storedId = $payment->getDetails()['payment_id'] ?? null;
        $stored = \is_string($storedId) && '' !== $storedId ? $this->retrieveStored($storedId, $client) : null;

        return match (true) {
            null === $stored => $this->create($payment, $client),
            $this->isPaid($stored) => $this->refuse($payment, self::ERROR_ALREADY_PAID),
            $this->isReusable($stored, $payment) => [...$this->describe($stored), 'retry' => true],
            $this->isPaid($this->abort($stored, $client)) => $this->refuse($payment, self::ERROR_ALREADY_PAID),
            default => $this->create($payment, $client),
        };
    }

    /**
     * A stored PayPlug payment that PayPlug does not know, created with another account or mode, or
     * deleted, is replaced by a new one.
     *
     * @throws PayplugException
     */
    private function retrieveStored(string $id, PayPlugApiClientInterface $client): ?PayplugPayment
    {
        try {
            return $client->retrieve($id);
        } catch (NotFoundException $e) {
            $this->logger->warning('[PayPlug] The stored integrated payment is unknown to PayPlug: another one is created.', [
                'payplug_payment_id' => $id,
                'exception_class' => $e::class,
                'code' => $e->getCode(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Once replaced, the PayPlug payment is no longer in the payment details: paid then, it would be
     * money taken for an order that stays unpaid. An abort PayPlug refuses may mean that it has just
     * been paid, so its state is read again; when that fails too, no other payment is created.
     *
     * @throws PayplugException
     */
    private function abort(PayplugPayment $payplugPayment, PayPlugApiClientInterface $client): PayplugPayment
    {
        if (self::FAILURE_ABORTED === $this->read($this->read($payplugPayment, 'failure'), 'code')) {
            return $payplugPayment;
        }

        /** @var string $id */
        $id = $payplugPayment->__get('id');

        try {
            return $client->abortPayment($id);
        } catch (PayplugException $e) {
            $this->logger->warning('[PayPlug] The replaced integrated payment could not be aborted.', [
                'payplug_payment_id' => $id,
                'exception_class' => $e::class,
                'code' => $e->getCode(),
                'error' => $e->getMessage(),
            ]);

            return $client->retrieve($id);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PayplugException
     */
    private function create(PaymentInterface $payment, PayPlugApiClientInterface $client): array
    {
        $data = $this->paymentDataCreator->create($payment)->getArrayCopy();
        $data['integration'] = PayPlugApiClientInterface::INTEGRATED_PAYMENT_INTEGRATION;
        $description = $this->describe($client->createPayment($data));

        $payment->setDetails([
            ...\array_diff_key($payment->getDetails(), PayPlugPaymentDetails::DESCRIBING_ONE_PAYMENT),
            ...$description,
            'status' => PayPlugApiClientInterface::STATUS_CREATED,
            'factory_name' => $payment->getMethod()?->getGatewayConfig()?->getFactoryName(),
            'integration' => PayPlugApiClientInterface::INTEGRATED_PAYMENT_INTEGRATION,
        ]);

        return $description;
    }

    /** @return array{payment_id: mixed, is_live: mixed} */
    private function describe(PayplugPayment $payplugPayment): array
    {
        return [
            'payment_id' => $payplugPayment->__get('id'),
            'is_live' => $payplugPayment->__get('is_live'),
        ];
    }

    private function isPaid(PayplugPayment $payplugPayment): bool
    {
        return true === $this->read($payplugPayment, 'is_paid') ||
            null !== $this->read($this->read($payplugPayment, 'authorization'), 'expires_at');
    }

    /**
     * Sylius updates the amount of a payment when its order changes, without touching its details:
     * the PayPlug payment they point to may have been created for another amount.
     */
    private function isReusable(PayplugPayment $payplugPayment, PaymentInterface $payment): bool
    {
        $details = $payment->getDetails();
        $amount = $this->read($this->read($payplugPayment, 'authorization'), 'authorized_amount')
            ?? $this->read($payplugPayment, 'amount');

        return PayPlugApiClientInterface::INTEGRATED_PAYMENT_INTEGRATION === ($details['integration'] ?? null) &&
            !isset($details['failure']) &&
            null === $this->read($payplugPayment, 'failure') &&
            $amount === $payment->getAmount() &&
            $this->read($payplugPayment, 'currency') === $payment->getCurrencyCode();
    }

    private function read(mixed $resource, string $attribute): mixed
    {
        return $resource instanceof APIResource && $resource->__isset($attribute) ? $resource->__get($attribute) : null;
    }

    /**
     * A PayPlug payment already paid while the order payment is still new is money the order does not
     * count yet: it is logged as an error, for reconciliation.
     *
     * @return array{error: string}
     */
    private function refuse(PaymentInterface $payment, string $error): array
    {
        $this->logger->log(self::ERROR_ALREADY_PAID === $error ? LogLevel::ERROR : LogLevel::WARNING, '[PayPlug] Integrated payment not created.', [
            'sylius_payment_id' => $payment->getId(),
            'reason' => $error,
        ]);

        return ['error' => $error];
    }
}
