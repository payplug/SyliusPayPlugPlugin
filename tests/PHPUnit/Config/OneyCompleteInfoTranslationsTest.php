<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class OneyCompleteInfoTranslationsTest extends TestCase
{
    /**
     * @dataProvider locales
     */
    public function testTheEmailUnavailableMessageExists(string $locale): void
    {
        $value = Yaml::parseFile(sprintf('%s/../../../translations/messages.%s.yml', __DIR__, $locale))['payplug_sylius_payplug_plugin'] ?? null;
        foreach (['form', 'complete_info', 'email_unavailable'] as $part) {
            $value = \is_array($value) ? ($value[$part] ?? null) : null;
        }

        self::assertIsString($value, sprintf('messages.%s.yml is missing "form.complete_info.email_unavailable"', $locale));
        self::assertNotSame('', trim($value));
    }

    public static function locales(): iterable
    {
        yield 'en' => ['en'];
        yield 'fr' => ['fr'];
        yield 'it' => ['it'];
    }
}
