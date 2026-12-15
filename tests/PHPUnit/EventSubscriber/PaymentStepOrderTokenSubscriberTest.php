<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\EventSubscriber\PaymentStepOrderTokenSubscriber;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\TokenAssigner\OrderTokenAssignerInterface;

final class PaymentStepOrderTokenSubscriberTest extends TestCase
{
    private OrderTokenAssignerInterface&MockObject $orderTokenAssigner;

    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private EntityManagerInterface&MockObject $entityManager;

    private PaymentStepOrderTokenSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->orderTokenAssigner = $this->createMock(OrderTokenAssignerInterface::class);
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $this->subscriber = new PaymentStepOrderTokenSubscriber(
            $this->orderTokenAssigner,
            $this->paymentMethodRepository,
            $this->entityManager,
        );
    }

    /**
     * Sylius only assigns a token when the order is placed, but the Apple Pay routes address the
     * cart by its token while it is still at the payment step.
     */
    public function testItListensToTheRenderingOfThePaymentStep(): void
    {
        self::assertSame(
            ['sylius.order.initialize_payment' => 'assignOrderToken'],
            PaymentStepOrderTokenSubscriber::getSubscribedEvents(),
        );
    }

    public function testACartOnAChannelWithApplePayGetsATokenStoredBeforeThePageIsRendered(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $cart = $this->cart(null, $channel);

        $this->paymentMethodRepository->expects(self::once())
            ->method('findOneEnabledByGatewayNameAndChannel')
            ->with(ApplePayGatewayFactory::FACTORY_NAME, $channel)
            ->willReturn($this->createMock(PaymentMethodInterface::class));
        $this->orderTokenAssigner->expects(self::once())->method('assignTokenValue')->with($cart);
        $this->entityManager->expects(self::once())->method('flush');

        $this->subscriber->assignOrderToken(new ResourceControllerEvent($cart));
    }

    public function testACartOnAChannelWithoutApplePayGetsNoTokenAndNothingIsWritten(): void
    {
        $channel = $this->createMock(ChannelInterface::class);

        $this->paymentMethodRepository->expects(self::once())
            ->method('findOneEnabledByGatewayNameAndChannel')
            ->with(ApplePayGatewayFactory::FACTORY_NAME, $channel)
            ->willReturn(null);
        $this->orderTokenAssigner->expects(self::never())->method(self::anything());
        $this->entityManager->expects(self::never())->method('flush');

        $this->subscriber->assignOrderToken(new ResourceControllerEvent($this->cart(null, $channel)));
    }

    public function testACartWithoutChannelGetsNoTokenAndNothingIsWritten(): void
    {
        $this->paymentMethodRepository->expects(self::never())->method(self::anything());
        $this->orderTokenAssigner->expects(self::never())->method(self::anything());
        $this->entityManager->expects(self::never())->method('flush');

        $this->subscriber->assignOrderToken(new ResourceControllerEvent($this->cart(null, null)));
    }

    public function testACartThatAlreadyHasATokenKeepsItWithoutLookingUpApplePay(): void
    {
        $this->paymentMethodRepository->expects(self::never())->method(self::anything());
        $this->orderTokenAssigner->expects(self::never())->method(self::anything());
        $this->entityManager->expects(self::never())->method('flush');

        $this->subscriber->assignOrderToken(new ResourceControllerEvent(
            $this->cart('existing-token', $this->createMock(ChannelInterface::class)),
        ));
    }

    public function testASubjectThatIsNotAnOrderIsIgnored(): void
    {
        $this->paymentMethodRepository->expects(self::never())->method(self::anything());
        $this->orderTokenAssigner->expects(self::never())->method(self::anything());
        $this->entityManager->expects(self::never())->method('flush');

        $this->subscriber->assignOrderToken(new ResourceControllerEvent(new \stdClass()));
    }

    private function cart(?string $tokenValue, ?ChannelInterface $channel): OrderInterface&MockObject
    {
        $cart = $this->createMock(OrderInterface::class);
        $cart->method('getTokenValue')->willReturn($tokenValue);
        $cart->method('getChannel')->willReturn($channel);

        return $cart;
    }
}
