<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class CardSubmissionTranslationTest extends TestCase
{
    private const REASONS = [
        'invalid_token',
        'invalid_brand',
        'invalid_card_holder_name',
        'invalid_field',
        'action_not_capture',
        'hosted_fields_not_enabled',
        'payment_method_mismatch',
        'payment_not_payable',
        'payment_in_progress',
        'payment_choice_conflict',
    ];

    /** @dataProvider provideLocales */
    public function testEveryRefusalReasonIsTranslated(string $locale): void
    {
        $messages = Yaml::parseFile(__DIR__ . '/../../../translations/validators.' . $locale . '.yml');
        self::assertIsArray($messages);
        $messages = $messages['payplug_sylius_payplug_plugin']['card_submission'] ?? null;
        self::assertIsArray($messages);

        self::assertEqualsCanonicalizing(self::REASONS, \array_keys($messages));
        foreach ($messages as $message) {
            self::assertIsString($message);
            self::assertNotSame('', \trim($message));
        }
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideLocales(): iterable
    {
        yield 'en' => ['en'];
        yield 'fr' => ['fr'];
        yield 'it' => ['it'];
    }
}
