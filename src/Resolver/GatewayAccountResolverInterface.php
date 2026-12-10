<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use Sylius\Component\Payment\Model\PaymentMethodInterface;

interface GatewayAccountResolverInterface
{
    public function isTestMode(PaymentMethodInterface $paymentMethod): bool;

    public function companyId(PaymentMethodInterface $paymentMethod): string;

    /**
     * @return array{currency: string, minAmount: int, maxAmount: int}|null amounts in minor units
     */
    public function oneyLimits(PaymentMethodInterface $paymentMethod, string $currencyCode): ?array;
}
