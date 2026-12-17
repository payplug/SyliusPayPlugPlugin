<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller\Api;

use PayPlug\SyliusPayPlugPlugin\Controller\Api\ScalapayConfigurationController;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproEligibilityChecker;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetEnvironment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Channel\Context\ChannelNotFoundException;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Locale\Context\LocaleContextInterface;
use Sylius\Component\Locale\Context\LocaleNotFoundException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\JsonResponse;

final class ScalapayConfigurationControllerTest extends TestCase
{
    private ChannelContextInterface&MockObject $channelContext;

    private LocaleContextInterface&MockObject $localeContext;

    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private Channel $channel;

    protected function setUp(): void
    {
        $this->channel = new Channel();
        $this->channel->setCode('WEB_FR');
        $this->channelContext = $this->createMock(ChannelContextInterface::class);
        $this->channelContext->method('getChannel')->willReturn($this->channel);
        $this->localeContext = $this->createMock(LocaleContextInterface::class);
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
    }

    public function testTheScalapayMethodOfTheRequestChannelIsDescribedWithoutVerdict(): void
    {
        $this->localeContext->method('getLocaleCode')->willReturn('es_ES');
        $this->paymentMethodRepository->expects(self::once())->method('findOneEnabledByGatewayNameAndChannel')
            ->with(ScalapayGatewayFactory::FACTORY_NAME, $this->channel)
            ->willReturn(self::scalapayMethod());

        $response = $this->controller()();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [
                'merchantToken' => 'TESTTOKEN1',
                'environment' => 'production',
                'language' => 'es',
                'widget' => [
                    'product' => ['enabled' => true, 'amountSelector' => '.price'],
                    'cart' => ['enabled' => false, 'amountSelector' => null],
                    'checkout' => ['enabled' => false, 'amountSelector' => null],
                ],
                'eligibility' => ['currency' => 'EUR', 'minAmount' => 500, 'maxAmount' => 200000],
            ],
            self::json($response),
        );
    }

    public function testAChannelWithoutEnabledScalapayMethodIsAJsonNotFound(): void
    {
        $this->paymentMethodRepository->method('findOneEnabledByGatewayNameAndChannel')->willReturn(null);

        $response = $this->controller()();

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('scalapay_not_available', self::json($response)['code']);
    }

    public function testNoRequestChannelIsAJsonNotFound(): void
    {
        $channelContext = $this->createMock(ChannelContextInterface::class);
        $channelContext->method('getChannel')->willThrowException(new ChannelNotFoundException());
        $this->channelContext = $channelContext;
        $this->paymentMethodRepository->expects(self::never())->method('findOneEnabledByGatewayNameAndChannel');

        $response = $this->controller()();

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('scalapay_not_available', self::json($response)['code']);
    }

    public function testAnUnknownLocaleFallsBackToEnglish(): void
    {
        $this->localeContext->method('getLocaleCode')->willThrowException(new LocaleNotFoundException());
        $this->paymentMethodRepository->method('findOneEnabledByGatewayNameAndChannel')->willReturn(self::scalapayMethod());

        self::assertSame('en', self::json($this->controller()())['language']);
    }

    private function controller(): ScalapayConfigurationController
    {
        return new ScalapayConfigurationController(
            $this->channelContext,
            $this->localeContext,
            $this->paymentMethodRepository,
            new ScalapayShopConfigurationProvider(
                new PproEligibilityChecker(new NullLogger(), new MockClock('2026-11-19T09:00:00+00:00')),
                new ScalapayWidgetEnvironment('https://api.payplug.com'),
            ),
        );
    }

    private static function scalapayMethod(): PaymentMethod
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(ScalapayGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setGatewayName(ScalapayGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setConfig([
            'live' => true,
            'live_client' => ['client_id' => 'SENTINEL_CLIENT_ID', 'client_secret' => 'SENTINEL_CLIENT_SECRET'],
            'payment_method' => [
                'enabled' => true,
                'default_amount' => ['min' => 500, 'max' => 200000],
                'live' => true,
                'refreshed_at' => '2026-11-19T09:00:00+00:00',
                'merchant_token' => 'TESTTOKEN1',
            ],
            'scalapay_widget' => ['product' => ['enabled' => true, 'amount_selector' => '.price']],
        ]);

        $paymentMethod = new PaymentMethod();
        $paymentMethod->setCode('scalapay');
        $paymentMethod->setGatewayConfig($gatewayConfig);

        return $paymentMethod;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
