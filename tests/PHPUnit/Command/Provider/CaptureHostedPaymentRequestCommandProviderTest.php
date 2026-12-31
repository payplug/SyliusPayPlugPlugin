<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Provider;

use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureAliasPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\Provider\CaptureHostedPaymentRequestCommandProvider;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Resolver\SelectedCardResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\PaymentBundle\Command\Offline\CapturePaymentRequest as OfflineCapturePaymentRequest;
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

final class CaptureHostedPaymentRequestCommandProviderTest extends TestCase
{
    private const SELECTED_CARD_ID = 17;

    private RequestStack $requestStack;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private CaptureHostedPaymentRequestCommandProvider $provider;

    private CustomerInterface $customer;

    private PaymentMethodInterface $method;

    protected function setUp(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->requestStack = new RequestStack();
        $this->requestStack->push($request);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);

        $this->customer = $this->createMock(CustomerInterface::class);
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn('payplug');
        $this->method = $this->createMock(PaymentMethodInterface::class);
        $this->method->method('getGatewayConfig')->willReturn($gatewayConfig);

        $this->provider = new CaptureHostedPaymentRequestCommandProvider(new SelectedCardResolver(
            new CheckoutSessionReader($this->requestStack),
            new PaymentRequestPayloadReader(),
            new SavedCardAccessChecker($this->payplugCardRepository, $this->createConfiguredMock(PayplugFeatureChecker::class, ['isOneClickEnabled' => true])),
        ));
    }

    private function paymentRequestWithDetails(
        array $details,
        mixed $payload = null,
    ): PaymentRequestInterface&MockObject {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($this->customer);

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getDetails')->willReturn($details);
        $payment->method('getOrder')->willReturn($order);
        $payment->method('getMethod')->willReturn($this->method);

        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $paymentRequest->method('getId')->willReturn('1');
        $paymentRequest->method('getPayload')->willReturn($payload);

        return $paymentRequest;
    }

    private function ownedCard(): Card
    {
        return (new Card())->setCustomer($this->customer)->setPaymentMethod($this->method);
    }

    public function testProvide_withNoCardSelected_returnsCaptureHostedPaymentRequest(): void
    {
        $paymentRequest = $this->paymentRequestWithDetails([]);

        self::assertInstanceOf(CaptureHostedPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withOtherCardSentinelSelected_returnsCaptureHostedPaymentRequest(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', 'other');
        $paymentRequest = $this->paymentRequestWithDetails([]);

        self::assertInstanceOf(CaptureHostedPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withExistingCardSelectedAndNotYetCaptured_returnsCaptureAliasPaymentRequest(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($this->ownedCard());
        $paymentRequest = $this->paymentRequestWithDetails([]);

        self::assertInstanceOf(CaptureAliasPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withExistingCardSelectedButAlreadyCaptured_returnsOfflineCaptureRequest(): void
    {
        $card = $this->ownedCard();
        $card->setExternalId('alias_existing_1');

        $this->requestStack->getSession()->set('payplug_payment_method', self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($card);
        $paymentRequest = $this->paymentRequestWithDetails([
            'alias_payment_created_at' => '2026-08-17T10:00:00+00:00',
            'alias_id' => 'alias_existing_1',
        ]);

        self::assertInstanceOf(OfflineCapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withDifferentCardSelectedAfterEarlierAliasAttempt_returnsFreshCaptureAliasPaymentRequest(): void
    {
        $card = $this->ownedCard();
        $card->setExternalId('alias_new');

        $this->requestStack->getSession()->set('payplug_payment_method', self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn($card);
        $paymentRequest = $this->paymentRequestWithDetails([
            'alias_payment_created_at' => '2026-08-17T10:00:00+00:00',
            'alias_id' => 'alias_old',
        ]);

        self::assertInstanceOf(CaptureAliasPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withNoCardSelectedAfterEarlierAliasAttempt_returnsOfflineCaptureRequestInsteadOfADuplicateCapture(): void
    {
        $paymentRequest = $this->paymentRequestWithDetails([
            'alias_payment_created_at' => '2026-08-17T10:00:00+00:00',
            'alias_id' => 'alias_old',
        ]);

        self::assertInstanceOf(OfflineCapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withHostedFieldsTokenAlreadyCaptured_returnsOfflineCaptureRequest(): void
    {
        $paymentRequest = $this->paymentRequestWithDetails(['hosted_fields_created_at' => '2026-08-17T10:00:00+00:00']);

        self::assertInstanceOf(OfflineCapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withSelectedCardIdNoLongerFound_fallsBackToCaptureHostedPaymentRequest(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', self::SELECTED_CARD_ID);
        $this->payplugCardRepository->method('find')->with(self::SELECTED_CARD_ID)->willReturn(null);
        $paymentRequest = $this->paymentRequestWithDetails([]);

        self::assertInstanceOf(CaptureHostedPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withAPayloadCard_returnsCaptureAliasPaymentRequest(): void
    {
        $this->payplugCardRepository->method('find')->with(5)->willReturn($this->ownedCard());
        $paymentRequest = $this->paymentRequestWithDetails([], ['payplug_card_choice' => '5']);

        self::assertInstanceOf(CaptureAliasPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withAPayloadCardOfAnotherCustomer_routesToTheAliasHandlerToRecordTheError(): void
    {
        $card = (new Card())->setCustomer($this->createMock(CustomerInterface::class))->setPaymentMethod($this->method);
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);
        $paymentRequest = $this->paymentRequestWithDetails([], ['payplug_card_choice' => '5']);

        self::assertInstanceOf(CaptureAliasPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withAnInvalidPayload_routesToTheAliasHandlerInsteadOfTheHostedFieldsPath(): void
    {
        $paymentRequest = $this->paymentRequestWithDetails([], ['foo' => 'bar']);

        self::assertInstanceOf(CaptureAliasPaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_withPayloadOther_returnsCaptureHostedPaymentRequest(): void
    {
        $this->requestStack->getSession()->set('payplug_payment_method', (string) self::SELECTED_CARD_ID);
        $this->payplugCardRepository->expects(self::never())->method('find');
        $paymentRequest = $this->paymentRequestWithDetails([], ['payplug_card_choice' => 'other']);

        self::assertInstanceOf(CaptureHostedPaymentRequest::class, $this->provider->provide($paymentRequest));
    }
}
