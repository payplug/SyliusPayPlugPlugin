<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidHostedFieldsSubmissionException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsFormFields;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPayloadReader;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPaymentProcessorInterface;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Validator\CardSubmissionRefusalFactory;
use Sylius\Bundle\ApiBundle\Command\Payment\AddPaymentRequest;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Bundle\ApiBundle\Exception\PaymentNotFoundException;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\Repository\PaymentRepositoryInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Accepts the Hosted Fields card fields in the payload of a Shop API payment request. They are
 * validated before anything is written, and never reach the payment request, whose payload is stored
 * and returned by the API. A request carrying them without an action is a capture.
 */
#[AsDecorator('sylius_api.command_handler.payment.add_payment_request', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final class AddPaymentRequestHandlerDecorator
{
    private const FIELD_REASONS = [
        HostedFieldsFormFields::TOKEN => 'invalid_token',
        HostedFieldsFormFields::SELECTED_BRAND => 'invalid_brand',
        HostedFieldsFormFields::CARD_HOLDER_NAME => 'invalid_card_holder_name',
    ];

    private const PATHS = [
        'action_not_capture' => 'action',
        'payment_method_mismatch' => 'paymentMethodCode',
    ];

    /** Payment choices that pay without the card fields. */
    private const OTHER_PAYMENT_CHOICES = [
        PaymentRequestPayloadReader::CARD_CHOICE_KEY,
        PaymentRequestPayloadReader::INTEGRATED_PAYMENT_KEY,
    ];

    /** @var \Closure(AddPaymentRequest): PaymentRequestInterface */
    private \Closure $inner;

    /**
     * @param callable(AddPaymentRequest): PaymentRequestInterface $inner
     * @param PaymentRepositoryInterface<PaymentInterface> $paymentRepository
     */
    public function __construct(
        #[AutowireDecorated]
        callable $inner,
        private PaymentRepositoryInterface $paymentRepository,
        private UserContextInterface $userContext,
        private OrderPaymentLocker $paymentLocker,
        private HostedFieldsPayloadReader $payloadReader,
        private HostedFieldsPaymentProcessorInterface $hostedFieldsPaymentProcessor,
        private CardSubmissionRefusalFactory $refusalFactory,
    ) {
        $this->inner = $inner(...);
    }

    public function __invoke(AddPaymentRequest $addPaymentRequest): PaymentRequestInterface
    {
        $payload = $addPaymentRequest->payload;
        if (!$this->payloadReader->hasCardFields($payload)) {
            return ($this->inner)($addPaymentRequest);
        }

        $payment = $this->findAccessiblePayment($addPaymentRequest);
        // Locked with its order until the transaction of the command bus commits, and read again: a capture
        // that ends meanwhile is seen by the checks below, instead of being overwritten by the new card fields.
        $this->paymentLocker->lock($payment);
        $this->refuseUnlessPayableWithACardToken($addPaymentRequest, $payment);
        $captureData = $this->readCardFields($payload, $payment);

        $otherFields = $this->payloadReader->withoutCardFields($payload);
        $paymentRequest = ($this->inner)(new AddPaymentRequest(
            $addPaymentRequest->orderTokenValue,
            $addPaymentRequest->paymentId,
            $addPaymentRequest->paymentMethodCode,
            PaymentRequestInterface::ACTION_CAPTURE,
            [] === $otherFields ? null : $otherFields,
        ));
        // Flushed with the payment request, by the transaction of the command bus.
        $this->hostedFieldsPaymentProcessor->process($payment, $captureData);

        return $paymentRequest;
    }

    /**
     * Applies the access rule of the decorated handler first, so that the validation errors below
     * reveal nothing about an order the caller cannot access.
     */
    private function findAccessiblePayment(AddPaymentRequest $addPaymentRequest): PaymentInterface
    {
        $payment = $this->paymentRepository->findOneByOrderToken($addPaymentRequest->paymentId, $addPaymentRequest->orderTokenValue);
        $order = $payment?->getOrder();
        if (null === $payment || null === $order || !$this->isAccessible($order)) {
            throw new PaymentNotFoundException();
        }

        return $payment;
    }

    private function isAccessible(OrderInterface $order): bool
    {
        $customer = $order->getCustomer();
        $user = $this->userContext->getUser();
        if ($user instanceof ShopUserInterface) {
            return null !== $customer && $user->getCustomer() === $customer;
        }

        return !$customer instanceof CustomerInterface || null === $customer->getUser() || $order->isCreatedByGuest();
    }

    private function refuseUnlessPayableWithACardToken(
        AddPaymentRequest $addPaymentRequest,
        PaymentInterface $payment,
    ): void {
        $method = $payment->getMethod();
        $details = $payment->getDetails();
        $otherChoice = $this->otherPaymentChoice($addPaymentRequest->payload);
        $reason = match (true) {
            PaymentRequestInterface::ACTION_CAPTURE !== ($addPaymentRequest->action ?? PaymentRequestInterface::ACTION_CAPTURE) => 'action_not_capture',
            null !== $otherChoice => 'payment_choice_conflict',
            !PayPlugGatewayFactory::isHostedFieldsConfig($method?->getGatewayConfig()) => 'hosted_fields_not_enabled',
            $method?->getCode() !== $addPaymentRequest->paymentMethodCode => 'payment_method_mismatch',
            PaymentInterface::STATE_NEW !== $payment->getState() => 'payment_not_payable',
            isset($details['hosted_fields_created_at']) || isset($details['alias_payment_created_at']) => 'payment_in_progress',
            default => null,
        };

        if (null !== $reason) {
            $path = null !== $otherChoice && 'payment_choice_conflict' === $reason ? 'payload.' . $otherChoice : (self::PATHS[$reason] ?? 'payload');

            throw $this->refusalFactory->create($payment, $reason, $path);
        }
    }

    private function otherPaymentChoice(mixed $payload): ?string
    {
        $keys = \is_array($payload) ? \array_keys($payload) : [];

        return \array_values(\array_intersect(self::OTHER_PAYMENT_CHOICES, $keys))[0] ?? null;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function readCardFields(
        #[\SensitiveParameter]
        array $payload,
        PaymentInterface $payment,
    ): HostedFieldsCaptureData {
        try {
            return $this->payloadReader->read($payload);
        } catch (InvalidHostedFieldsSubmissionException $e) {
            throw $this->refusalFactory->create($payment, self::FIELD_REASONS[$e->field] ?? 'invalid_field', 'payload.' . $e->field);
        }
    }
}
