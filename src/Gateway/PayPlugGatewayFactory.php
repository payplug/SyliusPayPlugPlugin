<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Gateway;

use Sylius\Component\Payment\Model\GatewayConfigInterface;

final class PayPlugGatewayFactory extends AbstractGatewayFactory
{
    public const FACTORY_NAME = 'payplug';

    public const FACTORY_TITLE = 'PayPlug';

    // Custom gateway configuration keys
    public const ONE_CLICK = 'oneClick';

    // Session-protocol sentinel meaning "the customer chose to pay with a different/new card
    // rather than one of their saved aliases" — shared by PayPlugPaymentDataCreator (legacy SDK
    // flow) and CaptureAliasPaymentRequestHandler (Hosted Fields flow).
    public const CARD_CHOICE_OTHER = 'other';

    public const INTEGRATED_PAYMENT = 'integratedPayment';

    public const DEFERRED_CAPTURE = 'deferredCapture';

    public const HOSTED_FIELDS = 'hostedFields';

    public const HF_IDENTIFIER = 'hfIdentifier';

    // Unmapped admin form field driving INTEGRATED_PAYMENT/HOSTED_FIELDS below
    public const DISPLAY_MODE_FIELD = 'hostedFieldsMode';

    public const DISPLAY_MODE_INTEGRATED_PAYMENT = 'integrated_payment';

    public const DISPLAY_MODE_HOSTED_FIELDS = 'hosted_fields';

    public const DISPLAY_MODE_REDIRECTED = 'redirected';

    /**
     * Derives the admin form radio's initial selection from persisted config.
     * Hosted Fields wins if both flags are somehow true, since only it carries the
     * mandatory Account ID field the merchant would otherwise lose sight of.
     */
    public static function resolveDisplayMode(array $config): ?string
    {
        if (true === ($config[self::HOSTED_FIELDS] ?? false)) {
            return self::DISPLAY_MODE_HOSTED_FIELDS;
        }
        if (true === ($config[self::INTEGRATED_PAYMENT] ?? false)) {
            return self::DISPLAY_MODE_INTEGRATED_PAYMENT;
        }

        return null;
    }

    public static function resolveExplicitDisplayMode(array $config): string
    {
        return self::resolveDisplayMode($config) ?? self::DISPLAY_MODE_REDIRECTED;
    }

    /**
     * Derives the two persisted booleans from the submitted radio value.
     * Always returns both keys explicitly (rather than only the "true" one) so that switching
     * away from a previously-selected mode clears the stale flag instead of leaving it behind.
     *
     * @return array{integratedPayment: bool, hostedFields: bool}
     */
    public static function resolveDisplayModeFlags(?string $displayMode): array
    {
        return [
            self::INTEGRATED_PAYMENT => self::DISPLAY_MODE_INTEGRATED_PAYMENT === $displayMode,
            self::HOSTED_FIELDS => self::DISPLAY_MODE_HOSTED_FIELDS === $displayMode,
        ];
    }

    /**
     * @param array<string, mixed> $rawFormData Display-mode/HF-identifier values as submitted
     *                                          (assembled from the config form's already-submitted
     *                                          child forms at POST_SUBMIT, not PRE_SUBMIT's raw
     *                                          payload).
     *
     * @return list<string> Config keys (HF_IDENTIFIER) that are blank while hosted_fields is
     *                       selected; empty if hosted_fields isn't selected or the field is filled.
     */
    public static function missingHostedFieldsRequirements(array $rawFormData): array
    {
        if (self::DISPLAY_MODE_HOSTED_FIELDS !== ($rawFormData[self::DISPLAY_MODE_FIELD] ?? null)) {
            return [];
        }

        $missing = [];
        if (self::isBlank($rawFormData[self::HF_IDENTIFIER] ?? '')) {
            $missing[] = self::HF_IDENTIFIER;
        }

        return $missing;
    }

    /**
     * True only for a `payplug`-factory gateway config with Hosted Fields selected. Used to
     * decide, within the single `payplug`-tagged command providers shared by every gateway
     * (Capture/Notify/StatusPaymentRequestCommandProvider), whether to delegate to the
     * Hosted-Fields-specific variant instead of the legacy PayPlug SDK flow — other gateways
     * (Oney, Bancontact, ...) never satisfy this check, so their behavior is unaffected.
     */
    public static function isHostedFieldsConfig(?GatewayConfigInterface $gatewayConfig): bool
    {
        return self::FACTORY_NAME === $gatewayConfig?->getFactoryName() &&
            true === ($gatewayConfig->getConfig()[self::HOSTED_FIELDS] ?? false);
    }

    /**
     * True only for a `payplug`-factory gateway config whose display mode is Integrated Payment.
     */
    public static function isIntegratedPaymentConfig(?GatewayConfigInterface $gatewayConfig): bool
    {
        return self::FACTORY_NAME === $gatewayConfig?->getFactoryName() &&
            self::DISPLAY_MODE_INTEGRATED_PAYMENT === self::resolveDisplayMode($gatewayConfig->getConfig());
    }

    /**
     * True for a Hosted Fields config whose merchant opted into deferred capture: its payments are
     * then created as authorizations only (UPC capture=false), captured or cancelled later from the
     * admin order screen. The legacy SDK flow reads the same DEFERRED_CAPTURE flag on its own
     * (PayPlugPaymentDataCreator), so this deliberately excludes it.
     */
    public static function isDeferredCaptureHostedFieldsConfig(?GatewayConfigInterface $gatewayConfig): bool
    {
        return self::isHostedFieldsConfig($gatewayConfig) &&
            true === ($gatewayConfig?->getConfig()[self::DEFERRED_CAPTURE] ?? false);
    }

    private static function isBlank(mixed $value): bool
    {
        if (!is_scalar($value)) {
            return true;
        }

        return '' === trim((string) $value);
    }
}
