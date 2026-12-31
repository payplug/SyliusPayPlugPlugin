<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Resolver;

use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Symfony\Contracts\Service\ResetInterface;

final class GatewayAccountResolver implements GatewayAccountResolverInterface, ResetInterface
{
    private const ONEY_PERMISSION = 'can_use_oney';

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
        $oney = $this->oneyConfiguration($paymentMethod);
        if (!\is_array($oney['min_amounts'] ?? null) || !\is_array($oney['max_amounts'] ?? null)) {
            return null;
        }

        $minAmount = $oney['min_amounts'][$currencyCode] ?? null;
        $maxAmount = $oney['max_amounts'][$currencyCode] ?? null;
        if (!\is_numeric($minAmount) || !\is_numeric($maxAmount)) {
            return null;
        }

        return ['currency' => $currencyCode, 'minAmount' => (int) $minAmount, 'maxAmount' => (int) $maxAmount];
    }

    public function oneyPermission(PaymentMethodInterface $paymentMethod): bool
    {
        $permissions = $this->account($paymentMethod)['permissions'] ?? null;

        return \is_array($permissions) && (bool) ($permissions[self::ONEY_PERMISSION] ?? false);
    }

    public function oneyAllowedCountries(PaymentMethodInterface $paymentMethod): ?array
    {
        $countries = $this->oneyConfiguration($paymentMethod)['allowed_countries'] ?? null;
        if (!\is_array($countries)) {
            return null;
        }

        $codes = [];
        foreach ($countries as $country) {
            if (!\is_string($country)) {
                return null;
            }
            $codes[] = $country;
        }

        return $codes;
    }

    public function reset(): void
    {
        $this->accounts = new \WeakMap();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function oneyConfiguration(PaymentMethodInterface $paymentMethod): array
    {
        $configuration = $this->account($paymentMethod)['configuration'] ?? null;
        $oney = \is_array($configuration) ? ($configuration['oney'] ?? null) : null;

        return \is_array($oney) ? $oney : [];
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
