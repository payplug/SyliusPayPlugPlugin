<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration;

final class PaymentConfigurationKeys
{
    public const GATEWAY_TYPE = 'gatewayType';

    public const TEST_MODE = 'testMode';

    public const HOSTED_FIELDS_MODE = 'hostedFieldsMode';

    public const COMPANY_ID = 'companyId';

    public const SDK_URL = 'sdkUrl';

    public const SECURED_DOMAIN = 'securedDomain';

    public const ONEY_LIMITS = 'oneyLimits';

    public const MERCHANT_TOKEN = 'merchantToken';

    public const ENVIRONMENT = 'environment';

    public const LANGUAGE = 'language';

    public const WIDGET = 'widget';

    public const ELIGIBILITY = 'eligibility';

    public const ALLOWED = [
        self::GATEWAY_TYPE,
        self::TEST_MODE,
        self::HOSTED_FIELDS_MODE,
        self::COMPANY_ID,
        self::SDK_URL,
        self::SECURED_DOMAIN,
        self::ONEY_LIMITS,
        self::MERCHANT_TOKEN,
        self::ENVIRONMENT,
        self::LANGUAGE,
        self::WIDGET,
        self::ELIGIBILITY,
    ];

    /**
     * @param array<string, mixed> $configuration
     *
     * @return array<string, mixed>
     */
    public static function filter(array $configuration): array
    {
        return array_intersect_key($configuration, array_flip(self::ALLOWED));
    }
}
