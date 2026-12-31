<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller\Api;

use PayPlug\SyliusPayPlugPlugin\Exception\ShopApiException;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Channel\Context\ChannelNotFoundException;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Locale\Context\LocaleContextInterface;
use Sylius\Component\Locale\Context\LocaleNotFoundException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Scalapay widget settings and amount bounds of the request channel, for the pages that have
 * no order yet (product, cart).
 */
#[AsController]
final class ScalapayConfigurationController
{
    public function __construct(
        private ChannelContextInterface $channelContext,
        private LocaleContextInterface $localeContext,
        private PaymentMethodRepositoryInterface $paymentMethodRepository,
        private ScalapayShopConfigurationProvider $configurationProvider,
    ) {
    }

    #[Route(
        path: '/api/v2/shop/payplug/scalapay/configuration',
        name: 'payplug_sylius_shop_api_scalapay_configuration',
        methods: ['GET'],
    )]
    public function __invoke(): JsonResponse
    {
        $paymentMethod = $this->scalapayMethod();
        if (null === $paymentMethod) {
            return ShopApiException::scalapayNotAvailable()->toResponse();
        }

        return new JsonResponse($this->configurationProvider->forChannel($paymentMethod, $this->localeCode()));
    }

    private function scalapayMethod(): ?PaymentMethodInterface
    {
        try {
            $channel = $this->channelContext->getChannel();
        } catch (ChannelNotFoundException) {
            return null;
        }

        return $channel instanceof ChannelInterface
            ? $this->paymentMethodRepository->findOneEnabledByGatewayNameAndChannel(ScalapayGatewayFactory::FACTORY_NAME, $channel)
            : null;
    }

    private function localeCode(): string
    {
        try {
            return $this->localeContext->getLocaleCode();
        } catch (LocaleNotFoundException) {
            return '';
        }
    }
}
