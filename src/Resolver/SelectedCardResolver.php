<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Customer\Model\CustomerInterface;
use Sylius\Component\Payment\Model\PaymentInterface as BasePaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

/**
 * Resolves the customer's selected saved card from the payment request payload, or else from the
 * checkout session — shared by CaptureHostedPaymentRequestCommandProvider (routing decision) and
 * CaptureAliasPaymentRequestHandler (actual capture), so both resolve it the same way.
 */
final class SelectedCardResolver
{
    public function __construct(
        private CheckoutSessionReader $checkoutSession,
        private PaymentRequestPayloadReader $payloadReader,
        private SavedCardAccessChecker $savedCardAccessChecker,
    ) {
    }

    /**
     * @throws InvalidPaymentRequestPayloadException when the payload is invalid, or the chosen card
     *                                               cannot pay for this order
     */
    public function resolve(?PaymentRequestInterface $paymentRequest = null): ?Card
    {
        if (null === $paymentRequest) {
            return $this->savedCardAccessChecker->findCard($this->sessionCardId());
        }

        $payment = $paymentRequest->getPayment();
        $payload = $this->payloadReader->read($paymentRequest->getPayload(), $payment->getMethod()?->getGatewayConfig()?->getFactoryName());
        if (null !== $payload->payplugCardChoice) {
            return $this->resolveFromPayload($payload->payplugCardChoice, $payment);
        }

        return $this->resolveFromSession($payment);
    }

    /**
     * @throws InvalidPaymentRequestPayloadException
     */
    private function resolveFromPayload(string $cardId, BasePaymentInterface $payment): ?Card
    {
        if (PayPlugGatewayFactory::CARD_CHOICE_OTHER === $cardId) {
            return null;
        }

        return $this->savedCardAccessChecker->getUsableCard($cardId, $this->payingCustomer($payment), $this->paymentMethod($payment->getMethod()));
    }

    /**
     * @throws InvalidPaymentRequestPayloadException
     */
    private function resolveFromSession(BasePaymentInterface $payment): ?Card
    {
        $card = $this->savedCardAccessChecker->findCard($this->sessionCardId());
        if (null !== $card) {
            $this->savedCardAccessChecker->assertUsable($card, $this->payingCustomer($payment), $this->paymentMethod($payment->getMethod()));
        }

        return $card;
    }

    private function payingCustomer(BasePaymentInterface $payment): ?CustomerInterface
    {
        return SavedCardAccessChecker::payingCustomer($payment instanceof PaymentInterface ? $payment->getOrder() : null);
    }

    private function sessionCardId(): mixed
    {
        return $this->checkoutSession->get('payplug_payment_method');
    }

    private function paymentMethod(?PaymentMethodInterface $method): PaymentMethodInterface
    {
        if (null === $method) {
            throw new \LogicException('Payment method is not set for the payment.');
        }

        return $method;
    }
}
