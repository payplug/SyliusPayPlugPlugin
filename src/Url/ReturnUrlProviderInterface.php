<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

/**
 * Builds every URL PayPlug sends the shopper back to after a payment request, from the front URLs
 * already resolved for it. Without a front URL and without the Sylius ShopBundle there is none:
 * `return_url` is then reported as missing.
 */
interface ReturnUrlProviderInterface
{
    /**
     * @throws InvalidFrontUrlException
     */
    public function getReturnUrl(PaymentRequestInterface $paymentRequest, FrontReturnUrls $frontUrls): string;

    /**
     * @throws InvalidFrontUrlException
     */
    public function getCancelUrl(PaymentRequestInterface $paymentRequest, FrontReturnUrls $frontUrls): string;

    public function getFinalUrl(PaymentInterface $payment): ?string;
}
