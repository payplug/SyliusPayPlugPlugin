<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Provider;

use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureIntegratedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\CapturePaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use Sylius\Bundle\PaymentBundle\Command\Offline\CapturePaymentRequest as OfflineCapturePaymentRequest;
use Sylius\Bundle\PaymentBundle\CommandProvider\PaymentRequestCommandProviderInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug_oney',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug_bancontact',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug_american_express',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug_apple_pay',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug_scalapay',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
#[AutoconfigureTag(
    'payplug_sylius_payplug_plugin.command_provider.payplug_wero',
    ['action' => PaymentRequestInterface::ACTION_CAPTURE],
)]
final class CapturePaymentRequestCommandProvider implements PaymentRequestCommandProviderInterface
{
    use DelegatesToHostedFieldsCommandProviderTrait;

    public function __construct(
        #[Autowire(service: CaptureHostedPaymentRequestCommandProvider::class)]
        private PaymentRequestCommandProviderInterface $hostedFieldsCommandProvider,
    ) {
    }

    public function supports(PaymentRequestInterface $paymentRequest): bool
    {
        return $paymentRequest->getAction() === PaymentRequestInterface::ACTION_CAPTURE;
    }

    public function provide(PaymentRequestInterface $paymentRequest): object
    {
        $hostedFieldsResult = $this->delegateToHostedFieldsCommandProvider($paymentRequest, $this->hostedFieldsCommandProvider);
        if (null !== $hostedFieldsResult) {
            return $hostedFieldsResult;
        }

        return match (true) {
            $this->isIntegratedPaymentRequested($paymentRequest) => new CaptureIntegratedPaymentRequest($paymentRequest->getId()),
            // The payment has already been created, let's use the offline capture request to be redirected to the thank-you page
            $this->isAlreadyCreated($paymentRequest) => new OfflineCapturePaymentRequest($paymentRequest->getId()),
            default => new CapturePaymentRequest($paymentRequest->getId()),
        };
    }

    /**
     * The marker tells a front paying with the Integrated Payment library from a shopper sent to the
     * PayPlug page, which an Integrated Payment method also supports.
     */
    private function isIntegratedPaymentRequested(PaymentRequestInterface $paymentRequest): bool
    {
        $payload = $paymentRequest->getPayload();
        $gatewayConfig = $paymentRequest->getPayment()->getMethod()?->getGatewayConfig();

        return \is_array($payload) &&
            true === ($payload[PaymentRequestPayloadReader::INTEGRATED_PAYMENT_KEY] ?? null) &&
            PayPlugGatewayFactory::isIntegratedPaymentConfig($gatewayConfig);
    }

    private function isAlreadyCreated(PaymentRequestInterface $paymentRequest): bool
    {
        $payment = $paymentRequest->getPayment();
        $details = $payment->getDetails();
        if (
            isset($details['status'], $details['payment_id']) &&
            PayPlugApiClientInterface::STATUS_CREATED !== $details['status']
        ) {
            return true;
        }

        if (
            array_key_exists('status', $details) &&
            PayPlugApiClientInterface::STATUS_CAPTURED === $details['status']
        ) {
            return true;
        }

        return false;
    }
}
