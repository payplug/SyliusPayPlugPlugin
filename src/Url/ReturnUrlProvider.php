<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\FinalUrlProviderInterface;
use Sylius\Bundle\CoreBundle\OrderPay\Provider\UrlProviderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A payment request carrying a front URL returns through the plugin route, which finalises the
 * payment before redirecting to the front. Without one, the Shop after-pay URL is used, so the
 * shop providers are only required when no front URL is sent.
 */
final class ReturnUrlProvider implements ReturnUrlProviderInterface
{
    public const RETURN_ROUTE = 'payplug_payment_request_return';

    public const CANCELED_STATUS = 'canceled';

    public function __construct(
        private FrontUrlResolver $frontUrlResolver,
        private UrlGeneratorInterface $urlGenerator,
        private ?UrlProviderInterface $shopAfterPayUrlProvider = null,
        private ?FinalUrlProviderInterface $shopFinalUrlProvider = null,
    ) {
    }

    public function getReturnUrl(PaymentRequestInterface $paymentRequest): string
    {
        if (!$this->frontUrlResolver->resolve($paymentRequest)->isEmpty()) {
            return $this->urlGenerator->generate(
                self::RETURN_ROUTE,
                ['hash' => (string) $paymentRequest->getHash()],
                UrlGeneratorInterface::ABSOLUTE_URL,
            );
        }

        if (null === $this->shopAfterPayUrlProvider) {
            throw new InvalidFrontUrlException(FrontReturnUrls::RETURN_URL, InvalidFrontUrlException::REASON_MISSING);
        }

        return $this->shopAfterPayUrlProvider->getUrl($paymentRequest, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function getCancelUrl(PaymentRequestInterface $paymentRequest): string
    {
        return UrlQuery::append($this->getReturnUrl($paymentRequest), ['status' => self::CANCELED_STATUS]);
    }

    public function getFinalUrl(PaymentInterface $payment): ?string
    {
        return $this->shopFinalUrlProvider?->getUrl($payment, UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
