<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Provider;

use PayPlug\SyliusPayPlugPlugin\Command\CaptureHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureIntegratedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\CapturePaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\Provider\CapturePaymentRequestCommandProvider;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\PaymentBundle\Command\Offline\CapturePaymentRequest as OfflineCapturePaymentRequest;
use Sylius\Bundle\PaymentBundle\CommandProvider\PaymentRequestCommandProviderInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

final class CapturePaymentRequestCommandProviderTest extends TestCase
{
    use PaymentRequestWithGatewayConfigTrait;

    private PaymentRequestCommandProviderInterface&MockObject $hostedFieldsCommandProvider;

    private CapturePaymentRequestCommandProvider $provider;

    protected function setUp(): void
    {
        $this->hostedFieldsCommandProvider = $this->createMock(PaymentRequestCommandProviderInterface::class);
        $this->provider = new CapturePaymentRequestCommandProvider($this->hostedFieldsCommandProvider);
    }

    public function testProvide_forPayplugWithHostedFieldsEnabled_delegatesToHostedFieldsProvider(): void
    {
        $paymentRequest = $this->paymentRequestWithConfig([
            'factoryName' => PayPlugGatewayFactory::FACTORY_NAME,
            'config' => [PayPlugGatewayFactory::HOSTED_FIELDS => true],
        ]);

        $expected = new CaptureHostedPaymentRequest('1');
        $this->hostedFieldsCommandProvider->expects(self::once())->method('provide')
            ->with($paymentRequest)->willReturn($expected);

        self::assertSame($expected, $this->provider->provide($paymentRequest));
    }

    public function testProvide_forPayplugWithoutHostedFields_usesLegacyFlow(): void
    {
        $paymentRequest = $this->paymentRequestWithConfig([
            'factoryName' => PayPlugGatewayFactory::FACTORY_NAME,
            'config' => [PayPlugGatewayFactory::HOSTED_FIELDS => false],
        ]);

        $this->hostedFieldsCommandProvider->expects(self::never())->method('provide');

        self::assertInstanceOf(CapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    /**
     * Other gateways (Oney, Bancontact, ...) never satisfy the Hosted Fields check regardless of
     * their own config shape, since it's gated on the `payplug` factory name first — behavior for
     * them must stay exactly as it was before this delegation was introduced.
     */
    public function testProvide_forOtherGatewayFactory_neverDelegatesEvenIfConfigHappensToHaveHostedFieldsKey(): void
    {
        $paymentRequest = $this->paymentRequestWithConfig([
            'factoryName' => 'payplug_oney',
            'config' => [PayPlugGatewayFactory::HOSTED_FIELDS => true],
        ]);

        $this->hostedFieldsCommandProvider->expects(self::never())->method('provide');

        self::assertInstanceOf(CapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_whenNoGatewayConfig_usesLegacyFlow(): void
    {
        $paymentRequest = $this->paymentRequestWithConfig(null);

        $this->hostedFieldsCommandProvider->expects(self::never())->method('provide');

        self::assertInstanceOf(CapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    public function testProvide_whenAlreadyCreated_returnsOfflineCaptureRequest(): void
    {
        $paymentRequest = $this->paymentRequestWithConfig(
            ['factoryName' => PayPlugGatewayFactory::FACTORY_NAME, 'config' => [PayPlugGatewayFactory::HOSTED_FIELDS => false]],
            ['status' => 'captured', 'payment_id' => 'pay_1'],
        );

        self::assertInstanceOf(OfflineCapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    /**
     * @dataProvider provideDetailsOfAnIntegratedPayment
     *
     * @param array<string, mixed> $details
     */
    public function testProvide_withTheMarkerInIntegratedPaymentMode_createsTheIntegratedPayment(array $details): void
    {
        $command = $this->provider->provide($this->paymentRequestWithConfig(
            ['factoryName' => PayPlugGatewayFactory::FACTORY_NAME, 'config' => [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]],
            $details,
            ['integrated_payment' => true],
        ));

        self::assertInstanceOf(CaptureIntegratedPaymentRequest::class, $command);
        self::assertSame('1', $command->getHash());
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function provideDetailsOfAnIntegratedPayment(): iterable
    {
        yield 'first attempt' => [[]];
        yield 'already created' => [['status' => 'created', 'payment_id' => 'pay_1']];
        yield 'already captured' => [['status' => 'captured', 'payment_id' => 'pay_1']];
    }

    /**
     * @dataProvider provideRequestsWithoutIntegratedPayment
     *
     * @param array<string, mixed> $config
     */
    public function testProvide_withoutTheMarkerOrTheIntegratedPaymentMode_usesLegacyFlow(
        string $factoryName,
        array $config,
        mixed $payload,
    ): void {
        $paymentRequest = $this->paymentRequestWithConfig(['factoryName' => $factoryName, 'config' => $config], payload: $payload);

        self::assertInstanceOf(CapturePaymentRequest::class, $this->provider->provide($paymentRequest));
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2: mixed}> */
    public static function provideRequestsWithoutIntegratedPayment(): iterable
    {
        $integrated = [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true];

        yield 'integrated mode, no payload' => [PayPlugGatewayFactory::FACTORY_NAME, $integrated, null];
        yield 'integrated mode, other payload' => [PayPlugGatewayFactory::FACTORY_NAME, $integrated, ['return_url' => 'https://front.test/']];
        yield 'integrated mode, string marker' => [PayPlugGatewayFactory::FACTORY_NAME, $integrated, ['integrated_payment' => 'true']];
        yield 'integrated mode, integer marker' => [PayPlugGatewayFactory::FACTORY_NAME, $integrated, ['integrated_payment' => 1]];
        yield 'integrated mode, false marker' => [PayPlugGatewayFactory::FACTORY_NAME, $integrated, ['integrated_payment' => false]];
        yield 'integrated mode, string payload' => [PayPlugGatewayFactory::FACTORY_NAME, $integrated, 'integrated_payment'];
        yield 'redirected mode' => [PayPlugGatewayFactory::FACTORY_NAME, [], ['integrated_payment' => true]];
        yield 'another PayPlug method' => ['payplug_oney', $integrated, ['integrated_payment' => true]];
    }

    public function testProvide_withTheMarkerInHostedFieldsMode_stillDelegatesToTheHostedFieldsProvider(): void
    {
        $paymentRequest = $this->paymentRequestWithConfig(
            ['factoryName' => PayPlugGatewayFactory::FACTORY_NAME, 'config' => [PayPlugGatewayFactory::HOSTED_FIELDS => true, PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]],
            payload: ['integrated_payment' => true],
        );
        $expected = new CaptureHostedPaymentRequest('1');
        $this->hostedFieldsCommandProvider->expects(self::once())->method('provide')->willReturn($expected);

        self::assertSame($expected, $this->provider->provide($paymentRequest));
    }

    public function testSupports_onlyForCaptureAction(): void
    {
        $captureRequest = $this->createMock(PaymentRequestInterface::class);
        $captureRequest->method('getAction')->willReturn(PaymentRequestInterface::ACTION_CAPTURE);
        self::assertTrue($this->provider->supports($captureRequest));

        $notifyRequest = $this->createMock(PaymentRequestInterface::class);
        $notifyRequest->method('getAction')->willReturn(PaymentRequestInterface::ACTION_NOTIFY);
        self::assertFalse($this->provider->supports($notifyRequest));
    }
}
