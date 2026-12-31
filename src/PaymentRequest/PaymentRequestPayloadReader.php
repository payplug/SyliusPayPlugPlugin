<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentRequest;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\AmericanExpressGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ApplePayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\BancontactGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use Sylius\Component\Payment\Model\GatewayConfigInterface;

/**
 * The only reader of the payment request payload sent by the shopper. Each PayPlug payment method
 * accepts its own keys and nothing else: an unknown key, a value of the wrong type, too long or out
 * of its allowed set is rejected, never ignored.
 *
 * Every PayPlug method also accepts the front `return_url` and `cancel_url`: this reader
 * only checks their type and length, their allowlist is checked by the code that uses them.
 */
final class PaymentRequestPayloadReader
{
    public const CARD_CHOICE_KEY = 'payplug_card_choice';

    public const ONEY_CHOICE_KEY = 'oney_payment_choice';

    public const RETURN_URL_KEY = 'return_url';

    public const CANCEL_URL_KEY = 'cancel_url';

    /** Asks for a PayPlug payment paid with the Integrated Payment library; `true` is its only value. */
    public const INTEGRATED_PAYMENT_KEY = 'integrated_payment';

    private const FACTORIES = [
        PayPlugGatewayFactory::FACTORY_NAME,
        OneyGatewayFactory::FACTORY_NAME,
        BancontactGatewayFactory::FACTORY_NAME,
        AmericanExpressGatewayFactory::FACTORY_NAME,
        ApplePayGatewayFactory::FACTORY_NAME,
        ScalapayGatewayFactory::FACTORY_NAME,
        WeroGatewayFactory::FACTORY_NAME,
    ];

    private const CARD_CHOICE_MAX_LENGTH = 20;

    private const ONEY_CHOICE_MAX_LENGTH = 32;

    private const FRONT_URL_MAX_LENGTH = 2048;

    public function supports(?string $factoryName): bool
    {
        return \in_array($factoryName, self::FACTORIES, true);
    }

    /**
     * @throws InvalidPaymentRequestPayloadException
     */
    public function read(mixed $payload, ?string $factoryName): PaymentRequestPayload
    {
        if (null === $payload || [] === $payload) {
            return PaymentRequestPayload::empty();
        }

        if (!\is_array($payload) || array_is_list($payload)) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::INVALID_TYPE, 'payload');
        }

        $schema = $this->schema($factoryName);
        $violations = [];
        foreach ($payload as $key => $value) {
            $key = (string) $key;
            $code = $this->validateKey($key, $value, $schema, $factoryName);
            if (null !== $code) {
                $violations[] = ['code' => $code, 'path' => 'payload.' . $key];
            }
        }

        if ([] !== $violations) {
            throw InvalidPaymentRequestPayloadException::fromViolations($violations);
        }

        return new PaymentRequestPayload(
            oneyPaymentChoice: $this->stringValue($payload, self::ONEY_CHOICE_KEY),
            payplugCardChoice: $this->stringValue($payload, self::CARD_CHOICE_KEY),
            integratedPayment: true === ($payload[self::INTEGRATED_PAYMENT_KEY] ?? null),
        );
    }

    /**
     * An Oney gateway only offers the instalment plans of its `fees_for` setting, as the Twig
     * checkout does.
     *
     * @throws InvalidPaymentRequestPayloadException
     */
    public function assertOneyChoiceOffered(
        PaymentRequestPayload $payload,
        ?GatewayConfigInterface $gatewayConfig,
    ): void {
        $choice = $payload->oneyPaymentChoice;
        if (null === $choice || null === $gatewayConfig || OneyGatewayFactory::FACTORY_NAME !== $gatewayConfig->getFactoryName()) {
            return;
        }

        $feesFor = $gatewayConfig->getConfig()[OneyGatewayFactory::FEES_FOR] ?? OneyGatewayFactory::CLIENT_FEES;
        $plans = OneyGatewayFactory::PAYMENT_CHOICES_FEES_FOR[$feesFor] ?? [];
        if (!\in_array($choice, array_map(static fn (string $plan): string => 'oney_' . $plan, $plans), true)) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::INVALID_VALUE, 'payload.' . self::ONEY_CHOICE_KEY);
        }
    }

    /**
     * Only a `payplug` gateway in the Integrated Payment display mode pays with the Integrated
     * Payment library.
     *
     * @throws InvalidPaymentRequestPayloadException
     */
    public function assertIntegratedPaymentOffered(
        PaymentRequestPayload $payload,
        ?GatewayConfigInterface $gatewayConfig,
    ): void {
        if ($payload->integratedPayment && !PayPlugGatewayFactory::isIntegratedPaymentConfig($gatewayConfig)) {
            throw InvalidPaymentRequestPayloadException::single(InvalidPaymentRequestPayloadException::INVALID_VALUE, 'payload.' . self::INTEGRATED_PAYMENT_KEY);
        }
    }

    private function stringValue(array $payload, string $key): ?string
    {
        return \is_string($payload[$key] ?? null) ? $payload[$key] : null;
    }

    /**
     * @return array<string, array{0: int, 1: callable(string): bool, 2?: bool}>
     */
    private function schema(?string $factoryName): array
    {
        if (!$this->supports($factoryName)) {
            return [];
        }

        $frontUrl = [self::FRONT_URL_MAX_LENGTH, static fn (string $value): bool => true, true];

        return [self::RETURN_URL_KEY => $frontUrl, self::CANCEL_URL_KEY => $frontUrl] + match ($factoryName) {
            PayPlugGatewayFactory::FACTORY_NAME => [
                self::CARD_CHOICE_KEY => [
                    self::CARD_CHOICE_MAX_LENGTH,
                    static fn (string $value): bool => PayPlugGatewayFactory::CARD_CHOICE_OTHER === $value || 1 === preg_match('/\A[1-9]\d*\z/', $value),
                ],
            ],
            OneyGatewayFactory::FACTORY_NAME => [
                self::ONEY_CHOICE_KEY => [
                    self::ONEY_CHOICE_MAX_LENGTH,
                    static fn (string $value): bool => \in_array($value, OneyGatewayFactory::PAYMENT_CHOICES, true),
                ],
            ],
            default => [],
        };
    }

    /**
     * @param array<string, array{0: int, 1: callable(string): bool, 2?: bool}> $schema
     */
    private function validateKey(string $key, mixed $value, array $schema, ?string $factoryName): ?string
    {
        if (isset($schema[$key])) {
            return $this->validate($value, ...$schema[$key]);
        }

        if (self::INTEGRATED_PAYMENT_KEY === $key && PayPlugGatewayFactory::FACTORY_NAME === $factoryName) {
            return true === $value ? null : InvalidPaymentRequestPayloadException::INVALID_VALUE;
        }

        return InvalidPaymentRequestPayloadException::UNKNOWN_KEY;
    }

    /**
     * @param callable(string): bool $isAllowed
     * @param bool $nullable whether null is read as an absent key
     */
    private function validate(mixed $value, int $maxLength, callable $isAllowed, bool $nullable = false): ?string
    {
        if (!\is_string($value)) {
            return $nullable && null === $value ? null : InvalidPaymentRequestPayloadException::INVALID_VALUE;
        }

        if (mb_strlen($value) > $maxLength) {
            return InvalidPaymentRequestPayloadException::TOO_LONG;
        }

        return $isAllowed($value) ? null : InvalidPaymentRequestPayloadException::INVALID_VALUE;
    }
}
