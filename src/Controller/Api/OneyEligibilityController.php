<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller\Api;

use Payplug\Exception\PayplugException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Exception\ShopApiException;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluatorInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\ShopApiCartResolver;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final class OneyEligibilityController
{
    public function __construct(
        private ShopApiCartResolver $cartResolver,
        private OneyOrderEligibilityEvaluatorInterface $eligibilityEvaluator,
        private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/api/v2/shop/orders/{tokenValue}/payplug/oney/eligibility',
        name: 'payplug_sylius_shop_api_oney_eligibility',
        methods: ['GET'],
    )]
    public function __invoke(string $tokenValue): JsonResponse
    {
        try {
            $order = $this->cartResolver->resolve($tokenValue);

            return new JsonResponse($this->eligibilityEvaluator->evaluate($order)->toArray());
        } catch (ShopApiException $exception) {
            return $exception->toResponse();
        } catch (GatewayConfigurationException | GatewayAccountUnavailableException | PayplugException $exception) {
            $this->logger->warning('PayPlug Oney eligibility unavailable', ['reason' => $exception::class]);

            return ShopApiException::payplugUnavailable()->toResponse();
        }
    }
}
