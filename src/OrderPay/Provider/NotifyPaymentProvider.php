<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\OrderPay\Provider;

use Sylius\Bundle\PaymentBundle\Attribute\AsNotifyPaymentProvider;
use Sylius\Bundle\PaymentBundle\Provider\NotifyPaymentProviderInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Repository\OrderRepositoryInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * This provider is used to retrieve the payment from the order based on the request payload that Payplug sends.
 *
 * @see \Sylius\Bundle\PaymentBundle\Action\PaymentMethodNotifyAction
 */
#[AsNotifyPaymentProvider]
final class NotifyPaymentProvider implements NotifyPaymentProviderInterface
{
    // Sylius maps sylius_order.id as `integer` (int4): a larger value can never be an order id,
    // and PostgreSQL would raise 22003 instead of returning no row.
    private const MAX_ORDER_ID = 2147483647;

    public function __construct(
        private OrderRepositoryInterface $orderRepository,
    ) {
    }

    public function getPayment(Request $request, PaymentMethodInterface $paymentMethod): PaymentInterface
    {
        /** @var mixed $orderNumber */
        $orderNumber = $request->getPayload()->all('metadata')['order_number'] ?? null;
        if (!\is_string($orderNumber) && !\is_int($orderNumber)) {
            throw new \InvalidArgumentException('Order number not found in request payload');
        }
        $order = $this->getOrderFromReference((string) $orderNumber);

        $payId = $request->getPayload()->getString('id');
        $payment = $order->getPayments()->filter(function (PaymentInterface $payment) use ($payId) {
            return $payId === ($payment->getDetails()['payment_id'] ?? null);
        })->first();
        if (false === $payment) {
            throw new \InvalidArgumentException(sprintf('Payment with ID "%s" not found in order "%s"', $payId, $orderNumber));
        }

        return $payment;
    }

    public function supports(Request $request, PaymentMethodInterface $paymentMethod): bool
    {
        return \str_contains($paymentMethod->getGatewayConfig()?->getFactoryName() ?? '', 'payplug') &&
            $request->getPayload()->has('id') &&
            $request->getPayload()->has('metadata') &&
            $request->getPayload()->has('object') &&
            $request->getPayload()->get('object') === 'payment';
    }

    private function getOrderFromReference(string $orderReference): OrderInterface
    {
        $order = $this->orderRepository->findOneBy(['number' => $orderReference]);
        if (null === $order) {
            // @see \PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator order_number can be number/token or id
            $order = $this->orderRepository->findOneBy(['tokenValue' => $orderReference]);
        }
        if (null === $order && null !== $orderId = $this->toOrderId($orderReference)) {
            $order = $this->orderRepository->findOneBy(['id' => $orderId]);
        }
        if (!$order instanceof OrderInterface) {
            throw new \InvalidArgumentException(sprintf('Order with reference "%s" not found', $orderReference));
        }

        return $order;
    }

    private function toOrderId(string $reference): ?int
    {
        if (!ctype_digit($reference) || (string) (int) $reference !== $reference) {
            return null;
        }
        $orderId = (int) $reference;

        return $orderId >= 1 && $orderId <= self::MAX_ORDER_ID ? $orderId : null;
    }
}
