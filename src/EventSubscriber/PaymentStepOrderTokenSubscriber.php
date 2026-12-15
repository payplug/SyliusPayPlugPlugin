<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\TokenAssigner\OrderTokenAssignerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The Apple Pay routes address the cart by its token, which Sylius only assigns when the order is
 * placed: on a channel offering Apple Pay, the token is stored before the payment step renders the
 * Apple Pay button.
 */
final class PaymentStepOrderTokenSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private OrderTokenAssignerInterface $orderTokenAssigner,
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private EntityManagerInterface $entityManager,
        private RequestStack $requestStack,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'sylius.order.initialize_payment' => 'assignOrderToken',
        ];
    }

    public function assignOrderToken(ResourceControllerEvent $event): void
    {
        $order = $event->getSubject();
        if (
            !$this->isSafeMainRequest() ||
            !$order instanceof OrderInterface ||
            null !== $order->getTokenValue() ||
            !$this->channelOffersApplePay($order)
        ) {
            return;
        }

        $this->orderTokenAssigner->assignTokenValue($order);
        $this->entityManager->flush();
    }

    /**
     * The payment step is also rendered after an invalid PUT, once the form has written the
     * submitted data into the cart: a flush then would persist them.
     */
    private function isSafeMainRequest(): bool
    {
        return true === $this->requestStack->getMainRequest()?->isMethodSafe();
    }

    private function channelOffersApplePay(OrderInterface $order): bool
    {
        $channel = $order->getChannel();

        return $channel instanceof ChannelInterface &&
            null !== $this->paymentMethodRepository->findOneEnabledByGatewayNameAndChannel(ApplePayGatewayFactory::FACTORY_NAME, $channel);
    }
}
