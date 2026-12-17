<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Checker;

use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface as CorePaymentMethodInterface;
use Sylius\Component\Customer\Model\CustomerInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;

/**
 * A saved card can only pay for its own customer, with the payment method it was saved under, while
 * one-click is enabled on that method. Unknown, foreign and wrong-method cards are refused with the
 * same code, so a client cannot tell whether a card id exists.
 */
final class SavedCardAccessChecker
{
    // payplug_cards.id is an `integer` (int4) column: PostgreSQL raises 22003 for a larger value.
    private const MAX_CARD_ID = 2147483647;

    private const CARD_CHOICE_PATH = 'payload.' . PaymentRequestPayloadReader::CARD_CHOICE_KEY;

    public function __construct(
        private RepositoryInterface $payplugCardRepository,
        private PayplugFeatureChecker $payplugFeatureChecker,
    ) {
    }

    /**
     * The customer a saved card may be charged for: none on an order placed as a guest, even when
     * its e-mail belongs to a registered customer.
     */
    public static function payingCustomer(?OrderInterface $order): ?CustomerInterface
    {
        if (null === $order || $order->isCreatedByGuest()) {
            return null;
        }

        return $order->getCustomer();
    }

    public function isUsable(Card $card, ?CustomerInterface $customer, PaymentMethodInterface $method): bool
    {
        return null !== $customer && $card->getCustomer() === $customer && $card->getPaymentMethod() === $method;
    }

    /**
     * @throws InvalidPaymentRequestPayloadException
     */
    public function assertUsable(Card $card, ?CustomerInterface $customer, PaymentMethodInterface $method): void
    {
        if (null === $customer) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER, self::CARD_CHOICE_PATH);
        }

        if (!$this->isOneClickEnabled($method) || !$this->isUsable($card, $customer, $method)) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE, self::CARD_CHOICE_PATH);
        }
    }

    /**
     * @throws InvalidPaymentRequestPayloadException
     */
    public function getUsableCard(string $cardId, ?CustomerInterface $customer, PaymentMethodInterface $method): Card
    {
        if (null === $customer) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER, self::CARD_CHOICE_PATH);
        }

        $card = $this->isOneClickEnabled($method) ? $this->findCard($cardId) : null;
        if (null === $card) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE, self::CARD_CHOICE_PATH);
        }

        $this->assertUsable($card, $customer, $method);

        return $card;
    }

    public function findCard(mixed $cardId): ?Card
    {
        $id = $this->toCardId($cardId);
        if (null === $id) {
            return null;
        }

        $card = $this->payplugCardRepository->find($id);

        return $card instanceof Card ? $card : null;
    }

    private function isOneClickEnabled(PaymentMethodInterface $method): bool
    {
        return $method instanceof CorePaymentMethodInterface && $this->payplugFeatureChecker->isOneClickEnabled($method);
    }

    private function toCardId(mixed $cardId): ?int
    {
        if (\is_string($cardId) && 1 === preg_match('/\A[1-9]\d{0,9}\z/', $cardId)) {
            $cardId = (int) $cardId;
        }

        return \is_int($cardId) && $cardId >= 1 && $cardId <= self::MAX_CARD_ID ? $cardId : null;
    }
}
