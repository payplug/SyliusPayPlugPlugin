<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration;

use Payplug\Exception\PayplugException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Gateway\AmericanExpressGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayShopConfigurationProvider;
use Psr\Log\LoggerInterface;
use Sylius\Bundle\ApiBundle\Attribute\AsPaymentConfigurationProvider;
use Sylius\Bundle\ApiBundle\Payment\PaymentConfigurationProviderInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

#[AsPaymentConfigurationProvider]
final class PayplugPaymentConfigurationProvider implements PaymentConfigurationProviderInterface
{
    private const SUPPORTED_FACTORIES = [
        PayPlugGatewayFactory::FACTORY_NAME,
        OneyGatewayFactory::FACTORY_NAME,
        BancontactGatewayFactory::FACTORY_NAME,
        ApplePayGatewayFactory::FACTORY_NAME,
        AmericanExpressGatewayFactory::FACTORY_NAME,
        WeroGatewayFactory::FACTORY_NAME,
        ScalapayGatewayFactory::FACTORY_NAME,
    ];

    public function __construct(
        private GatewayAccountResolverInterface $gatewayAccountResolver,
        private string $hostedFieldsSdkUrl,
        private string $integratedPaymentSdkUrl,
        private string $integratedPaymentDomain,
        private LoggerInterface $logger,
        private ScalapayShopConfigurationProvider $scalapayConfigurationProvider,
    ) {
    }

    public function supports(PaymentMethodInterface $paymentMethod): bool
    {
        return \in_array($paymentMethod->getGatewayConfig()?->getFactoryName(), self::SUPPORTED_FACTORIES, true);
    }

    public function provideConfiguration(PaymentInterface $payment): array
    {
        $paymentMethod = $payment->getMethod();
        if (!$paymentMethod instanceof PaymentMethodInterface || !$this->supports($paymentMethod)) {
            return [];
        }
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        if (null === $gatewayConfig) {
            return [];
        }

        $factoryName = (string) $gatewayConfig->getFactoryName();

        try {
            $configuration = [
                PaymentConfigurationKeys::GATEWAY_TYPE => $factoryName,
                PaymentConfigurationKeys::TEST_MODE => $this->gatewayAccountResolver->isTestMode($paymentMethod),
            ];

            $configuration += match ($factoryName) {
                PayPlugGatewayFactory::FACTORY_NAME => $this->displayModeConfiguration($paymentMethod, $gatewayConfig->getConfig()),
                OneyGatewayFactory::FACTORY_NAME => $this->oneyConfiguration($paymentMethod, $payment->getCurrencyCode()),
                ScalapayGatewayFactory::FACTORY_NAME => $this->scalapayConfiguration($paymentMethod, $payment->getOrder()),
                default => [],
            };
        } catch (GatewayConfigurationException | GatewayAccountUnavailableException | PayplugException $exception) {
            $this->logger->warning('PayPlug payment configuration unavailable', [
                'factory' => $factoryName,
                'payment_method' => $paymentMethod->getCode(),
                'reason' => $exception::class,
            ]);

            throw new ServiceUnavailableHttpException(null, 'PayPlug payment configuration is currently unavailable.', $exception);
        }

        return PaymentConfigurationKeys::filter($configuration);
    }

    /**
     * @return array<string, mixed>
     */
    private function displayModeConfiguration(PaymentMethodInterface $paymentMethod, array $config): array
    {
        $displayMode = PayPlugGatewayFactory::resolveExplicitDisplayMode($config);
        $configuration = [PaymentConfigurationKeys::HOSTED_FIELDS_MODE => $displayMode];

        if (PayPlugGatewayFactory::DISPLAY_MODE_HOSTED_FIELDS === $displayMode) {
            $companyId = $this->gatewayAccountResolver->companyId($paymentMethod);
            if ('' === $companyId) {
                throw new GatewayAccountUnavailableException('The PayPlug account has no company reference.');
            }
            $configuration[PaymentConfigurationKeys::COMPANY_ID] = $companyId;
            $configuration[PaymentConfigurationKeys::SDK_URL] = $this->hostedFieldsSdkUrl;
        }

        if (PayPlugGatewayFactory::DISPLAY_MODE_INTEGRATED_PAYMENT === $displayMode) {
            $configuration[PaymentConfigurationKeys::SDK_URL] = $this->integratedPaymentSdkUrl;
            if ('' !== $this->integratedPaymentDomain) {
                $configuration[PaymentConfigurationKeys::SECURED_DOMAIN] = $this->integratedPaymentDomain;
            }
        }

        return $configuration;
    }

    /**
     * @return array<string, mixed>
     */
    private function oneyConfiguration(PaymentMethodInterface $paymentMethod, ?string $currencyCode): array
    {
        if (null === $currencyCode) {
            return [];
        }

        $limits = $this->gatewayAccountResolver->oneyLimits($paymentMethod, $currencyCode);

        return null === $limits ? [] : [PaymentConfigurationKeys::ONEY_LIMITS => $limits];
    }

    /**
     * @return array<string, mixed>
     */
    private function scalapayConfiguration(PaymentMethodInterface $paymentMethod, ?OrderInterface $order): array
    {
        return null === $order ? [] : $this->scalapayConfigurationProvider->forOrder($order, $paymentMethod);
    }
}
