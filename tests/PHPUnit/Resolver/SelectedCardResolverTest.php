<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Resolver;

use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Resolver\SelectedCardResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SelectedCardResolverTest extends TestCase
{
    private const SELECTED_CARD_ID = 17;

    private RequestStack $requestStack;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private SelectedCardResolver $resolver;

    private CustomerInterface $customer;

    private PaymentMethodInterface $method;

    private bool $oneClickEnabled = true;

    protected function setUp(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);
        $this->customer = $this->createMock(CustomerInterface::class);
        $this->method = $this->createMock(PaymentMethodInterface::class);
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn('payplug');
        $this->method->method('getGatewayConfig')->willReturn($gatewayConfig);

        $featureChecker = $this->createMock(PayplugFeatureChecker::class);
        $featureChecker->method('isOneClickEnabled')->willReturnCallback(fn (): bool => $this->oneClickEnabled);

        $this->resolver = new SelectedCardResolver(
            new CheckoutSessionReader($this->requestStack),
            new PaymentRequestPayloadReader(),
            new SavedCardAccessChecker($this->payplugCardRepository, $featureChecker),
        );
    }

    public function testResolve_withNoCardIdInSession_returnsNull(): void
    {
        self::assertNull($this->resolver->resolve());
    }

    public function testResolve_withOtherCardSentinelSelected_returnsNull(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', 'other');

        self::assertNull($this->resolver->resolve());
    }

    public function testResolve_withSelectedCardIdFound_returnsTheCard(): void
    {
        $card = new Card();
        $this->requestStack->getSession()->set('payplug_payment_method', self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($card);

        self::assertSame($card, $this->resolver->resolve());
    }

    public function testResolve_withSelectedCardIdNoLongerFound_returnsNull(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn(null);

        self::assertNull($this->resolver->resolve());
    }

    public function testResolve_payloadCardChoiceWinsOverTheSession(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', '99');
        $card = $this->ownedCard();
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);

        self::assertSame($card, $this->resolver->resolve($this->paymentRequest(['payplug_card_choice' => '5'])));
    }

    public function testResolve_payloadOtherMeansANewCardEvenWhenTheSessionHasOne(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', (string) self::SELECTED_CARD_ID);
        $this->payplugCardRepository->expects(self::never())->method('find');

        self::assertNull($this->resolver->resolve($this->paymentRequest(['payplug_card_choice' => 'other'])));
    }

    public function testResolve_withoutPayloadOrSessionOnAStatelessRequest_returnsNullWithoutError(): void
    {
        $this->requestStack->getCurrentRequest()?->attributes->set('_stateless', true);

        self::assertNull($this->resolver->resolve($this->paymentRequest(null)));
        self::assertFalse($this->requestStack->getSession()->isStarted());
    }

    public function testResolve_withoutAnyRequest_returnsNullWithoutError(): void
    {
        $this->requestStack->pop();

        self::assertNull($this->resolver->resolve($this->paymentRequest(null)));
    }

    public function testResolve_payloadCardOfAnotherCustomerIsNotAvailable(): void
    {
        $card = (new Card())->setCustomer($this->createMock(CustomerInterface::class))->setPaymentMethod($this->method);
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);

        $this->expectCode(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->resolver->resolve($this->paymentRequest(['payplug_card_choice' => '5']));
    }

    public function testResolve_payloadCardOfAnotherMethodIsNotAvailable(): void
    {
        $card = (new Card())->setCustomer($this->customer)->setPaymentMethod($this->createMock(PaymentMethodInterface::class));
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);

        $this->expectCode(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->resolver->resolve($this->paymentRequest(['payplug_card_choice' => '5']));
    }

    public function testResolve_unknownPayloadCardIdIsNotAvailable(): void
    {
        $this->payplugCardRepository->method('find')->willReturn(null);

        $this->expectCode(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->resolver->resolve($this->paymentRequest(['payplug_card_choice' => '5']));
    }

    public function testResolve_payloadCardOnAGuestOrderRequiresACustomer(): void
    {
        $this->payplugCardRepository->expects(self::never())->method('find');

        $this->expectCode(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER);

        $this->resolver->resolve($this->paymentRequest(['payplug_card_choice' => '5'], createdByGuest: true));
    }

    public function testResolve_invalidPayloadIsRejected(): void
    {
        $this->expectCode(InvalidPaymentRequestPayloadException::UNKNOWN_KEY);

        $this->resolver->resolve($this->paymentRequest(['oney_payment_choice' => 'oney_x4_with_fees']));
    }

    public function testResolve_sessionCardOfAnotherCustomerIsNotAvailable(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', (string) self::SELECTED_CARD_ID);
        $card = (new Card())->setCustomer($this->createMock(CustomerInterface::class))->setPaymentMethod($this->method);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($card);

        $this->expectCode(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->resolver->resolve($this->paymentRequest(null));
    }

    public function testResolve_sessionCardOfThePayingCustomerIsReturned(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', (string) self::SELECTED_CARD_ID);
        $card = $this->ownedCard();
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($card);

        self::assertSame($card, $this->resolver->resolve($this->paymentRequest(null)));
    }

    public function testResolve_sessionCardIsNotAvailableWhenOneClickIsDisabledOnTheMethod(): void
    {
        $this->oneClickEnabled = false;
        $this->requestStack->getSession()->set('payplug_payment_method', (string) self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($this->ownedCard());

        $this->expectCode(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->resolver->resolve($this->paymentRequest(null));
    }

    public function testResolve_unknownSessionCardIdStillReturnsNull(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', (string) self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->willReturn(null);

        self::assertNull($this->resolver->resolve($this->paymentRequest(null)));
    }

    private function ownedCard(): Card
    {
        return (new Card())->setCustomer($this->customer)->setPaymentMethod($this->method);
    }

    private function paymentRequest(?array $payload, bool $createdByGuest = false): PaymentRequestInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($this->customer);
        $order->method('isCreatedByGuest')->willReturn($createdByGuest);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethod')->willReturn($this->method);

        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $paymentRequest->method('getPayload')->willReturn($payload);

        return $paymentRequest;
    }

    private function expectCode(string $code): void
    {
        $this->expectException(InvalidPaymentRequestPayloadException::class);
        $this->expectExceptionMessage($code);
    }
}
