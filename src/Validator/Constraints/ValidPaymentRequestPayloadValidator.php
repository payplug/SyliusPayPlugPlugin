<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Validator\Constraints;

use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPayloadReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayload;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use Sylius\Bundle\ApiBundle\Command\Payment\AddPaymentRequest;
use Sylius\Bundle\ApiBundle\Command\Payment\UpdatePaymentRequest;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Customer\Model\CustomerInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Request-time check of the payment request payload, where the authenticated shop user is known.
 * The capture handlers check the payload again, against the order's customer, since they may run
 * in a worker. An unknown payment method or payment request is left to Sylius' own validation.
 */
final class ValidPaymentRequestPayloadValidator extends ConstraintValidator
{
    public function __construct(
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private PaymentRequestRepositoryInterface $paymentRequestRepository,
        private PaymentRequestPayloadReader $payloadReader,
        private SavedCardAccessChecker $savedCardAccessChecker,
        private CheckoutSessionReader $checkoutSession,
        private HostedFieldsPayloadReader $hostedFieldsPayloadReader,
        private ?UserContextInterface $userContext = null,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidPaymentRequestPayload) {
            throw new UnexpectedTypeException($constraint, ValidPaymentRequestPayload::class);
        }

        [$method, $action, $payload] = match (true) {
            $value instanceof AddPaymentRequest => $this->fromAddPaymentRequest($value),
            $value instanceof UpdatePaymentRequest => $this->fromUpdatePaymentRequest($value),
            default => [null, null, null],
        };

        $factoryName = $method?->getGatewayConfig()?->getFactoryName();
        if (null === $method || !$this->payloadReader->supports($factoryName) || !$this->readsPayload($action)) {
            return;
        }

        try {
            $this->checkChoices($this->payloadReader->read($payload, $factoryName), $method, $factoryName);
        } catch (InvalidPaymentRequestPayloadException $exception) {
            foreach ($exception->getViolations() as $violation) {
                $this->context->buildViolation(InvalidPaymentRequestPayloadException::translationKey($violation['code']))
                    ->atPath($violation['path'])
                    ->setCode($violation['code'])
                    ->addViolation();
            }
        }
    }

    /**
     * The card fields of a new payment request are left to its handler, which checks them once the
     * caller's access to the order is known, and removes them before the payload is stored.
     *
     * @return array{0: PaymentMethodInterface|null, 1: string|null, 2: mixed}
     */
    private function fromAddPaymentRequest(AddPaymentRequest $command): array
    {
        $method = $this->paymentMethodRepository->findOneBy(['code' => $command->paymentMethodCode]);
        $payload = $command->payload;
        if ($this->hostedFieldsPayloadReader->hasCardFields($payload)) {
            $payload = $this->hostedFieldsPayloadReader->withoutCardFields($payload);
        }

        return [$method instanceof PaymentMethodInterface ? $method : null, $command->action, $payload];
    }

    /**
     * @return array{0: PaymentMethodInterface|null, 1: string|null, 2: mixed}
     */
    private function fromUpdatePaymentRequest(UpdatePaymentRequest $command): array
    {
        $paymentRequest = $this->paymentRequestRepository->find($command->hash);
        if (!$paymentRequest instanceof PaymentRequestInterface) {
            return [null, null, null];
        }

        return [$paymentRequest->getMethod(), $paymentRequest->getAction(), $command->payload];
    }

    private function readsPayload(?string $action): bool
    {
        return null === $action || PaymentRequestInterface::ACTION_CAPTURE === $action;
    }

    /**
     * @throws InvalidPaymentRequestPayloadException
     */
    private function checkChoices(
        PaymentRequestPayload $payload,
        PaymentMethodInterface $method,
        ?string $factoryName,
    ): void {
        $this->payloadReader->assertOneyChoiceOffered($payload, $method->getGatewayConfig());
        $this->payloadReader->assertIntegratedPaymentOffered($payload, $method->getGatewayConfig());

        $cardId = $payload->payplugCardChoice;
        if (null !== $cardId && PayPlugGatewayFactory::CARD_CHOICE_OTHER !== $cardId) {
            $this->savedCardAccessChecker->getUsableCard($cardId, $this->authenticatedCustomer(), $method);
        }

        if (OneyGatewayFactory::FACTORY_NAME === $factoryName && null === $payload->oneyPaymentChoice && !$this->checkoutSession->isAvailable()) {
            throw InvalidPaymentRequestPayloadException::single(
                InvalidPaymentRequestPayloadException::ONEY_CHOICE_REQUIRED,
                'payload.' . PaymentRequestPayloadReader::ONEY_CHOICE_KEY,
            );
        }
    }

    private function authenticatedCustomer(): ?CustomerInterface
    {
        $user = $this->userContext?->getUser();

        return $user instanceof ShopUserInterface ? $user->getCustomer() : null;
    }
}
