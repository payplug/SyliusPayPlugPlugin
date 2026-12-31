<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller\Api;

use Payplug\Exception\PayplugException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Exception\ShopApiException;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluatorInterface;
use PayPlug\SyliusPayPlugPlugin\Oney\OneySimulationNormalizer;
use PayPlug\SyliusPayPlugPlugin\Provider\OneySimulation\OneySimulationDataProviderInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\ShopApiCartResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OneySimulationController
{
    public function __construct(
        private ShopApiCartResolver $cartResolver,
        private OneyOrderEligibilityEvaluatorInterface $eligibilityEvaluator,
        private OneySimulationDataProviderInterface $simulationDataProvider,
        private OneySimulationNormalizer $simulationNormalizer,
        private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/api/v2/shop/orders/{tokenValue}/payplug/oney/simulation',
        name: 'payplug_sylius_shop_api_oney_simulation',
        methods: ['GET'],
    )]
    public function __invoke(string $tokenValue): JsonResponse
    {
        try {
            return new JsonResponse($this->simulate($tokenValue));
        } catch (ShopApiException $exception) {
            return $exception->toResponse();
        } catch (GatewayConfigurationException | GatewayAccountUnavailableException | PayplugException $exception) {
            $this->logger->warning('PayPlug Oney simulation unavailable', ['reason' => $exception::class]);

            return ShopApiException::payplugUnavailable()->toResponse();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function simulate(string $tokenValue): array
    {
        $order = $this->cartResolver->resolve($tokenValue);

        $eligibility = $this->eligibilityEvaluator->evaluate($order);
        if (!$eligibility->isEligible()) {
            throw ShopApiException::oneyOrderIneligible($eligibility->reasons);
        }

        $localeCode = $order->getLocaleCode() ?? 'fr_FR';
        if ('' === (\explode('_', $localeCode)[1] ?? '')) {
            $this->logger->warning('PayPlug Oney simulation unavailable for a locale without region', ['localeCode' => $localeCode]);

            throw ShopApiException::oneySimulationUnavailable();
        }

        $simulation = $this->simulationNormalizer->normalize(
            $this->simulationDataProvider->getForCart($order),
            (string) $order->getCurrencyCode(),
        );

        return $simulation ?? throw ShopApiException::oneySimulationUnavailable();
    }
}
