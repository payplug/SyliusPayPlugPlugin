<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Symfony\Contracts\Service\ResetInterface;

final class GatewayAccountResolver implements GatewayAccountResolverInterface, ResetInterface
{
    /** @var \WeakMap<PaymentMethodInterface, array> */
    private \WeakMap $accounts;

    public function __construct(
        private PayPlugApiClientFactoryInterface $apiClientFactory,
    ) {
        $this->accounts = new \WeakMap();
    }

    public function isTestMode(PaymentMethodInterface $paymentMethod): bool
    {
        return !(bool) ($this->account($paymentMethod)['is_live'] ?? false);
    }

    public function companyId(PaymentMethodInterface $paymentMethod): string
    {
        $companyId = $this->account($paymentMethod)['company_ref'] ?? '';

        return \is_string($companyId) ? $companyId : '';
    }

    public function oneyLimits(PaymentMethodInterface $paymentMethod, string $currencyCode): ?array
    {
        $configuration = $this->account($paymentMethod)['configuration'] ?? null;
        $oney = \is_array($configuration) ? ($configuration['oney'] ?? null) : null;
        if (!\is_array($oney) || !\is_array($oney['min_amounts'] ?? null) || !\is_array($oney['max_amounts'] ?? null)) {
            return null;
        }

        $minAmount = $oney['min_amounts'][$currencyCode] ?? null;
        $maxAmount = $oney['max_amounts'][$currencyCode] ?? null;
        if (!\is_numeric($minAmount) || !\is_numeric($maxAmount)) {
            return null;
        }

        return ['currency' => $currencyCode, 'minAmount' => (int) $minAmount, 'maxAmount' => (int) $maxAmount];
    }

    public function reset(): void
    {
        $this->accounts = new \WeakMap();
    }

    private function account(PaymentMethodInterface $paymentMethod): array
    {
        if (isset($this->accounts[$paymentMethod])) {
            return $this->accounts[$paymentMethod];
        }

        $account = $this->apiClientFactory->createForPaymentMethod($paymentMethod)->getAccount();
        if ([] === $account) {
            throw new GatewayAccountUnavailableException('PayPlug returned an empty account.');
        }

        return $this->accounts[$paymentMethod] = $account;
    }
}
