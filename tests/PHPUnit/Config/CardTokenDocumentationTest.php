<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Command\Handler\CaptureIntegratedPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsFormFields;
use PHPUnit\Framework\TestCase;

final class CardTokenDocumentationTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../';

    public function testTheUpgradeGuideDocumentsTheWholeApiContract(): void
    {
        $guide = (string) \file_get_contents(self::ROOT . 'UPGRADE.md');
        $start = \strpos($guide, "\n# Card payments on the Shop API (PRE-3959)\n");
        self::assertIsInt($start);
        $section = \substr($guide, $start, (int) \strpos($guide, "\n# ", $start + 1) - $start);

        $cardFields = \array_diff((new \ReflectionClass(HostedFieldsFormFields::class))->getConstants(), [HostedFieldsFormFields::PREFIX]);
        self::assertCount(8, $cardFields);
        $expected = [
            ...$cardFields,
            '"integrated_payment": true',
            CaptureIntegratedPaymentRequestHandler::ERROR_NOT_PAYABLE,
            CaptureIntegratedPaymentRequestHandler::ERROR_ALREADY_PAID,
            CaptureIntegratedPaymentRequestHandler::ERROR_CREATION_FAILED,
            'redirect_html',
            'PAYPLUG_HOSTED_FIELDS_SDK_URL',
            'PAYPLUG_INTEGRATED_PAYMENT_SDK_URL',
            'PAYPLUG_INTEGRATED_PAYMENT_DOMAIN',
        ];
        foreach ($expected as $term) {
            self::assertStringContainsString($term, $section);
        }
    }

    public function testTheReadmeAndTheChangelogPointToTheUpgradeGuide(): void
    {
        self::assertStringContainsString('UPGRADE.md#card-payments-on-the-shop-api-pre-3959', (string) \file_get_contents(self::ROOT . 'README.md'));
        $changelog = (string) \file_get_contents(self::ROOT . 'CHANGELOG.md');
        self::assertStringContainsString('hostedfields_token', $changelog);
        self::assertStringContainsString('integrated_payment', $changelog);
    }
}
