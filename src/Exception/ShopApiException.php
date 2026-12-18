<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Exception;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * An error answered by a PayPlug Shop API endpoint as `{code, message}` plus optional details.
 * The message is an English debug text; `code` is the contract.
 */
final class ShopApiException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
    private function __construct(
        private string $errorCode,
        string $message,
        private int $statusCode,
        private array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function orderNotFound(): self
    {
        return new self('order_not_found', 'The order was not found.', 404);
    }

    public static function orderNotInCartState(): self
    {
        return new self('order_not_in_cart_state', 'The order is no longer a cart.', 409);
    }

    /**
     * @param list<array<string, mixed>> $reasons
     */
    public static function oneyOrderIneligible(array $reasons): self
    {
        return new self('oney_order_ineligible', 'The order cannot be paid with Oney.', 422, ['reasons' => $reasons]);
    }

    public static function oneySimulationUnavailable(): self
    {
        return new self('oney_simulation_unavailable', 'The Oney simulation is currently unavailable.', 502);
    }

    public static function payplugUnavailable(): self
    {
        return new self('payplug_unavailable', 'PayPlug is currently unavailable.', 503);
    }

    public static function scalapayNotAvailable(): self
    {
        return new self('scalapay_not_available', 'Scalapay is not available on this channel.', 404);
    }

    public function toResponse(): JsonResponse
    {
        return new JsonResponse(['code' => $this->errorCode, 'message' => $this->getMessage()] + $this->details, $this->statusCode);
    }
}
