<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Scalapay;

use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidgetLanguage;
use PHPUnit\Framework\TestCase;

final class ScalapayWidgetLanguageTest extends TestCase
{
    /**
     * @dataProvider localesProvider
     */
    public function testTheLanguageOfTheLocaleIsUsedWhenTheWidgetSpeaksIt(string $localeCode, string $language): void
    {
        self::assertSame($language, ScalapayWidgetLanguage::fromLocaleCode($localeCode));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function localesProvider(): iterable
    {
        yield 'French' => ['fr_FR', 'fr'];
        yield 'Italian with a dash' => ['it-IT', 'it'];
        yield 'upper case' => ['DE_DE', 'de'];
        yield 'language only' => ['pt', 'pt'];
        yield 'unsupported language' => ['nl_NL', 'en'];
        yield 'empty' => ['', 'en'];
    }
}
