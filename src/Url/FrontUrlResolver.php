<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Url;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;

final class FrontUrlResolver
{
    public function __construct(private FrontUrlValidator $frontUrlValidator)
    {
    }

    /**
     * @throws InvalidFrontUrlException
     */
    public function resolve(PaymentRequestInterface $paymentRequest): FrontReturnUrls
    {
        $payload = $paymentRequest->getPayload();
        if (
            !\is_array($payload) ||
            (!\array_key_exists(FrontReturnUrls::RETURN_URL, $payload) && !\array_key_exists(FrontReturnUrls::CANCEL_URL, $payload))
        ) {
            return new FrontReturnUrls();
        }

        $payment = $paymentRequest->getPayment();
        $channelCode = $payment instanceof PaymentInterface ? $payment->getOrder()?->getChannel()?->getCode() : null;

        return $this->resolveValues($payload, $channelCode);
    }

    /**
     * @param array<mixed> $values
     *
     * @throws InvalidFrontUrlException
     */
    public function resolveValues(array $values, ?string $channelCode): FrontReturnUrls
    {
        $returnUrl = $this->validate($values, FrontReturnUrls::RETURN_URL, $channelCode);
        $cancelUrl = $this->validate($values, FrontReturnUrls::CANCEL_URL, $channelCode);

        if (null === $returnUrl && null !== $cancelUrl) {
            throw new InvalidFrontUrlException(FrontReturnUrls::RETURN_URL, InvalidFrontUrlException::REASON_MISSING);
        }

        return new FrontReturnUrls($returnUrl, $cancelUrl);
    }

    /**
     * @param array<mixed> $values
     */
    private function validate(array $values, string $field, ?string $channelCode): ?string
    {
        if (!\array_key_exists($field, $values)) {
            return null;
        }

        return $this->frontUrlValidator->assertAllowed($values[$field], $channelCode, $field);
    }
}
