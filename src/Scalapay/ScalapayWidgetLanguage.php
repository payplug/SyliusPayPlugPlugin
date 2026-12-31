<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Scalapay;

final class ScalapayWidgetLanguage
{
    /** Languages the Scalapay widget is written in; any other shop language gets English. */
    public const SUPPORTED_LOCALES = ['en', 'it', 'fr', 'es', 'de', 'pt'];

    private const DEFAULT_LOCALE = 'en';

    public static function fromLocaleCode(string $localeCode): string
    {
        $language = strtolower(explode('_', str_replace('-', '_', $localeCode))[0]);

        return \in_array($language, self::SUPPORTED_LOCALES, true) ? $language : self::DEFAULT_LOCALE;
    }
}
