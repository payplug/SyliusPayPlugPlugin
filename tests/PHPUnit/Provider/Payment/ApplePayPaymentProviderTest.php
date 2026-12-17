<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Provider\Payment;

use Payplug\Exception\BadRequestException;
use Payplug\Payplug;
use Payplug\Resource\Payment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Exception\Payment\PaymentNotCompletedException;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Provider\Payment\ApplePayPaymentProvider;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use Payum\Core\Bridge\Spl\ArrayObject;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfigInterface;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\TokenAssigner\OrderTokenAssignerInterface;
use Sylius\Component\Payment\Factory\PaymentFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class ApplePayPaymentProviderTest extends TestCase
{
    private const APPLE_TOKEN = [
        'paymentData' => ['data' => 'APPLE_ENCRYPTED_CARD_BLOB', 'signature' => 'APPLE_SIGNATURE'],
        'transactionIdentifier' => 'APPLE_TRANSACTION_ID',
    ];

    private const SENSITIVE_VALUES = [
        'APPLE_ENCRYPTED_CARD_BLOB',
        'APPLE_SIGNATURE',
        'APPLE_TRANSACTION_ID',
        'MERCHANT_SESSION_SECRET',
        'shopper@example.test',
        '+33612345678',
    ];

    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private PayPlugPaymentDataCreator&MockObject $paymentDataCreator;

    private PayPlugApiClientInterface&MockObject $applePayClient;

    private StateMachineInterface&MockObject $stateMachine;

    private RecordingLogger $logger;

    private ApplePayPaymentProvider $provider;

    protected function setUp(): void
    {
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->paymentDataCreator = $this->createMock(PayPlugPaymentDataCreator::class);
        $this->applePayClient = $this->createMock(PayPlugApiClientInterface::class);
        $this->applePayClient->method('getConfiguration')->willReturn($this->createMock(Payplug::class));
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->logger = new RecordingLogger();

        $this->provider = new ApplePayPaymentProvider(
            $this->createMock(PaymentFactoryInterface::class),
            $this->stateMachine,
            $this->paymentMethodRepository,
            $this->paymentDataCreator,
            $this->applePayClient,
            $this->createMock(OrderTokenAssignerInterface::class),
            $this->logger,
        );
    }

    public function testPatch_paidPayment_logsNeitherTheAppleTokenNorThePayplugResource(): void
    {
        $payment = $this->applePayPaymentInState(PaymentInterface::STATE_NEW);
        $this->stateMachine->method('getTransitionToState')->willReturn('complete');
        $this->stateMachine->expects(self::once())->method('apply')->with($payment, 'sylius_payment', 'complete');

        $paymentResource = $this->payplugPayment();
        $paymentResource->expects(self::once())
            ->method('update')
            ->with(self::callback(static fn (array $data): bool => self::APPLE_TOKEN === $data['apple_pay']['payment_token']))
            ->willReturn(Payment::fromAttributes($this->paidPaymentAttributes(true)));
        $this->applePayClient->method('retrieve')->with('pay_test_123')->willReturn($paymentResource);

        $result = $this->provider->patch($this->requestWithAppleToken(), $this->orderWithLastNewPayment($payment));

        self::assertSame($payment, $result);
        $this->assertLogsHoldOnlyIdentifiers();
    }

    public function testPatch_refusedPayment_logsNeitherTheAppleTokenNorThePayplugResource(): void
    {
        $payment = $this->applePayPaymentInState(PaymentInterface::STATE_NEW);

        $paymentResource = $this->payplugPayment();
        $paymentResource->method('update')->willReturn(Payment::fromAttributes($this->paidPaymentAttributes(false)));
        $paymentResource->expects(self::once())->method('abort');
        $this->applePayClient->method('retrieve')->willReturn($paymentResource);

        try {
            $this->provider->patch($this->requestWithAppleToken(), $this->orderWithLastNewPayment($payment));
            self::fail('A refused Apple Pay payment must not be returned as completed.');
        } catch (PaymentNotCompletedException) {
        }

        $this->assertLogsHoldOnlyIdentifiers();
        self::assertNotEmpty($this->logger->recordsWithLevel('error'));
    }

    public function testPatch_payplugRejectsTheUpdate_logsNeitherTheAppleTokenNorThePayplugResource(): void
    {
        $payment = $this->applePayPaymentInState(PaymentInterface::STATE_NEW);

        $paymentResource = $this->payplugPayment();
        $paymentResource->method('update')->willThrowException(
            new BadRequestException('Bad request.', '{"message":"invalid token"}', 400),
        );
        $paymentResource->method('abort')->willThrowException(new \RuntimeException('abort failed'));
        $this->applePayClient->method('retrieve')->willReturn($paymentResource);

        $this->expectException(PaymentNotCompletedException::class);

        try {
            $this->provider->patch($this->requestWithAppleToken(), $this->orderWithLastNewPayment($payment));
        } finally {
            $this->assertLogsHoldOnlyIdentifiers();
        }
    }

    /**
     * `payment_id` is the PayPlug payment id in every Apple Pay log; the Sylius id has its own key.
     */
    public function testPatch_abortFails_logsThePayplugAndTheSyliusPaymentIds(): void
    {
        $payment = $this->applePayPaymentInState(PaymentInterface::STATE_NEW);

        $paymentResource = $this->payplugPayment();
        $paymentResource->method('update')->willReturn(Payment::fromAttributes($this->paidPaymentAttributes(false)));
        $paymentResource->method('abort')->willThrowException(new \RuntimeException('abort failed'));
        $this->applePayClient->method('retrieve')->willReturn($paymentResource);

        try {
            $this->provider->patch($this->requestWithAppleToken(), $this->orderWithLastNewPayment($payment));
            self::fail('A refused Apple Pay payment must not be returned as completed.');
        } catch (PaymentNotCompletedException) {
        }

        $abortFailures = array_values(array_filter(
            $this->logger->records,
            static fn (array $record): bool => '[Payplug] ApplePay payment abort failed' === $record['message'],
        ));
        self::assertCount(1, $abortFailures);
        self::assertSame('pay_test_123', $abortFailures[0]['context']['payment_id']);
        self::assertSame(7, $abortFailures[0]['context']['sylius_payment_id']);
    }

    public function testPatch_withoutANewPayment_logsOnlyTheOrderId(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(42);
        $order->method('getLastPayment')->willReturn(null);

        $this->applePayClient->expects(self::never())->method('retrieve');

        try {
            $this->provider->patch($this->requestWithAppleToken(), $order);
            self::fail('An order without a new payment must not be patched.');
        } catch (\LogicException) {
        }

        $this->assertLogsHoldOnlyIdentifiers();
    }

    public function testProvide_logsNeitherTheShopperDataNorTheMerchantSession(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('getHostname')->willReturn('shop.example.test');

        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getState')->willReturn(PaymentInterface::STATE_CART);

        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(42);
        $order->method('getChannel')->willReturn($channel);
        $order->method('getCurrencyCode')->willReturn('EUR');
        $order->method('getLastPayment')->willReturn($payment);
        $order->method('getBillingAddress')->willReturn($this->createMock(AddressInterface::class));

        $this->paymentMethodRepository->method('findOneEnabledByGatewayNameAndChannel')
            ->willReturn($this->applePayPaymentMethod());
        $this->paymentDataCreator->method('create')->willReturn(new ArrayObject([
            'amount' => 1999,
            'currency' => 'EUR',
            'billing' => ['email' => 'shopper@example.test', 'mobile_phone_number' => '+33612345678'],
        ]));
        $this->applePayClient->method('createPayment')->willReturn(Payment::fromAttributes([
            'id' => 'pay_test_123',
            'is_live' => false,
            'billing' => ['email' => 'shopper@example.test'],
            'payment_method' => ['type' => 'apple_pay', 'merchant_session' => ['data' => 'MERCHANT_SESSION_SECRET']],
        ]));

        $payment->expects(self::once())->method('setDetails')->with(self::callback(
            static fn (array $details): bool => ['data' => 'MERCHANT_SESSION_SECRET'] === $details['merchant_session'] &&
                'pay_test_123' === $details['payment_id'],
        ));

        self::assertSame($payment, $this->provider->provide(new Request(), $order));
        $this->assertLogsHoldOnlyIdentifiers();
    }

    public function testCancel_withoutANewPayment_logsOnlyTheOrderId(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(42);
        $order->method('getLastPayment')->willReturn(null);

        $this->provider->cancel($order);

        self::assertCount(1, $this->logger->records);
        self::assertSame(['order_id' => 42], $this->logger->records[0]['context']);
    }

    /**
     * Only scalars (identifiers, statuses) and exceptions may reach the logs: an entity, a PayPlug
     * resource or a request payload would carry the Apple token, the merchant session or the
     * shopper's personal data into every log handler.
     */
    private function assertLogsHoldOnlyIdentifiers(): void
    {
        self::assertNotEmpty($this->logger->records);

        foreach ($this->logger->records as $record) {
            $this->assertHoldsNoSensitiveValue($record['message'], $record['message']);
            self::assertArrayNotHasKey('token', $record['context'], $record['message']);

            foreach ($record['context'] as $key => $value) {
                if ($value instanceof \Throwable) {
                    $this->assertHoldsNoSensitiveValue($value->getMessage(), $record['message']);

                    continue;
                }

                self::assertTrue(
                    null === $value || \is_scalar($value),
                    sprintf('"%s" logs a non-scalar "%s" (%s).', $record['message'], $key, get_debug_type($value)),
                );
                $this->assertHoldsNoSensitiveValue((string) $value, $record['message']);
            }
        }
    }

    private function assertHoldsNoSensitiveValue(string $logged, string $logMessage): void
    {
        foreach (self::SENSITIVE_VALUES as $sensitiveValue) {
            self::assertStringNotContainsString($sensitiveValue, $logged, $logMessage);
        }
    }

    private function requestWithAppleToken(): Request
    {
        return Request::create('/payplug/apple-pay/complete/order-token', 'POST', [], [], [], [], (string) json_encode(['token' => self::APPLE_TOKEN]));
    }

    private function applePayPaymentMethod(): PaymentMethodInterface&MockObject
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn(ApplePayGatewayFactory::FACTORY_NAME);

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        return $paymentMethod;
    }

    private function applePayPaymentInState(string $state): PaymentInterface&MockObject
    {
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getId')->willReturn(7);
        $payment->method('getState')->willReturn($state);
        $payment->method('getMethod')->willReturn($this->applePayPaymentMethod());
        $payment->method('getDetails')->willReturn([
            'payment_id' => 'pay_test_123',
            'merchant_session' => ['data' => 'MERCHANT_SESSION_SECRET'],
            'billing' => ['email' => 'shopper@example.test'],
        ]);

        return $payment;
    }

    private function orderWithLastNewPayment(PaymentInterface $payment): OrderInterface&MockObject
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getId')->willReturn(42);
        $order->method('getLastPayment')->with(PaymentInterface::STATE_NEW)->willReturn($payment);

        return $order;
    }

    private function payplugPayment(): Payment&MockObject
    {
        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['update', 'abort'])
            ->getMock();

        $attributes = [
            'id' => 'pay_test_123',
            'is_paid' => false,
            'metadata' => ['customer_id' => 3],
            'billing' => ['email' => 'shopper@example.test'],
            'payment_method' => ['type' => 'apple_pay', 'merchant_session' => ['data' => 'MERCHANT_SESSION_SECRET']],
        ];
        \Closure::bind(fn () => $this->initialize($attributes), $payment, Payment::class)();

        return $payment;
    }

    /**
     * @return array<string, mixed>
     */
    private function paidPaymentAttributes(bool $isPaid): array
    {
        return [
            'id' => 'pay_test_123',
            'is_paid' => $isPaid,
            'created_at' => 1_700_000_000,
            'billing' => ['email' => 'shopper@example.test', 'mobile_phone_number' => '+33612345678'],
            'payment_method' => ['type' => 'apple_pay', 'merchant_session' => ['data' => 'MERCHANT_SESSION_SECRET']],
        ];
    }
}
