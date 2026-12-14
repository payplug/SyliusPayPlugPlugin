<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Twig;

use PayPlug\SyliusPayPlugPlugin\Checker\CanSaveCardCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PayPlugExtension extends AbstractExtension
{
    public function __construct(
        private CanSaveCardCheckerInterface $canSaveCardChecker,
        private GatewayAccountResolverInterface $gatewayAccountResolver,
        private string $hostedFieldsSdkUrl,
        private string $integratedPaymentSdkUrl,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('is_save_card_enabled', $this->isSaveCardAllowed(...)),
            new TwigFunction('is_payplug_test_mode_enabled', $this->isTest(...)),
            new TwigFunction('payplug_hosted_fields_company_id', $this->hostedFieldsCompanyId(...)),
            new TwigFunction('payplug_hosted_fields_sdk_url', $this->hostedFieldsSdkUrl(...)),
            new TwigFunction('payplug_integrated_payment_sdk_url', $this->integratedPaymentSdkUrl(...)),
            new TwigFunction('payplug_display_mode', $this->displayMode(...)),
        ];
    }

    public function hostedFieldsSdkUrl(): string
    {
        return $this->hostedFieldsSdkUrl;
    }

    public function integratedPaymentSdkUrl(): string
    {
        return $this->integratedPaymentSdkUrl;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function displayMode(array $config): ?string
    {
        return PayPlugGatewayFactory::resolveDisplayMode($config);
    }

    public function isSaveCardAllowed(PaymentMethodInterface $paymentMethod): bool
    {
        return $this->canSaveCardChecker->isAllowed($paymentMethod);
    }

    public function isTest(PaymentMethodInterface $paymentMethod): bool
    {
        try {
            return $this->gatewayAccountResolver->isTestMode($paymentMethod);
        } catch (GatewayAccountUnavailableException) {
            return true;
        }
    }

    public function hostedFieldsCompanyId(PaymentMethodInterface $paymentMethod): string
    {
        try {
            return $this->gatewayAccountResolver->companyId($paymentMethod);
        } catch (GatewayAccountUnavailableException) {
            return '';
        }
    }
}
