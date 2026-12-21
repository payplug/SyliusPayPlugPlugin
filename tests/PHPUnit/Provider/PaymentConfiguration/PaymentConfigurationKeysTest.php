<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Provider\PaymentConfiguration;

use PayPlug\SyliusPayPlugPlugin\Provider\PaymentConfiguration\PaymentConfigurationKeys;
use PHPUnit\Framework\TestCase;

final class PaymentConfigurationKeysTest extends TestCase
{
    public function testAllowedContainsExactlyTheDocumentedKeys(): void
    {
        self::assertSame(
            ['gatewayType', 'testMode', 'hostedFieldsMode', 'companyId', 'sdkUrl', 'securedDomain', 'oneyLimits', 'merchantToken', 'environment', 'language', 'widget', 'eligibility'],
            PaymentConfigurationKeys::ALLOWED,
        );
    }

    public function testFilterDropsEveryKeyOutsideTheAllowlist(): void
    {
        $filtered = PaymentConfigurationKeys::filter([
            'live_client' => ['client_id' => 'id', 'client_secret' => 'secret'],
            'test_client' => ['client_id' => 'id', 'client_secret' => 'secret'],
            'client_secret' => 'secret',
            'hfIdentifier' => 'hf-account',
            'hostedFieldsIdentifier' => 'hf-account',
            'hfSubMerchantId' => 'sub-merchant',
            'token' => 'token',
            PaymentConfigurationKeys::GATEWAY_TYPE => 'payplug',
        ]);

        self::assertSame([PaymentConfigurationKeys::GATEWAY_TYPE => 'payplug'], $filtered);
    }

    public function testFilterKeepsAllowedValuesUntouched(): void
    {
        $configuration = [
            PaymentConfigurationKeys::GATEWAY_TYPE => 'payplug_oney',
            PaymentConfigurationKeys::TEST_MODE => false,
            PaymentConfigurationKeys::HOSTED_FIELDS_MODE => 'hosted_fields',
            PaymentConfigurationKeys::COMPANY_ID => 'cmp_123',
            PaymentConfigurationKeys::SDK_URL => 'https://sdk.example.test/sdk.js',
            PaymentConfigurationKeys::SECURED_DOMAIN => 'https://secure.example.test',
            PaymentConfigurationKeys::ONEY_LIMITS => ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000],
            PaymentConfigurationKeys::MERCHANT_TOKEN => 'TESTTOKEN1',
            PaymentConfigurationKeys::ENVIRONMENT => 'production',
            PaymentConfigurationKeys::LANGUAGE => 'fr',
            PaymentConfigurationKeys::WIDGET => ['checkout' => ['enabled' => true, 'amountSelector' => '#total']],
            PaymentConfigurationKeys::ELIGIBILITY => ['eligible' => true, 'reasons' => []],
        ];

        self::assertSame($configuration, PaymentConfigurationKeys::filter($configuration));
    }
}
