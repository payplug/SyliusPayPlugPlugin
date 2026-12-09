<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class OauthTranslationsTest extends TestCase
{
    private const LOCALES = ['en', 'fr', 'it'];

    private const NOT_CONNECTED_WARNING = 'payplug_sylius_payplug_plugin.ui.not_connected_method_disabled';

    /**
     * @dataProvider messages
     */
    public function testTheMessageIsTranslated(string $domain, string $key, string $locale): void
    {
        $message = $this->message($domain, $locale, $key);

        self::assertIsString($message, sprintf('%s.%s.yml is missing "%s"', $domain, $locale, $key));
        self::assertNotSame('', trim($message), sprintf('%s.%s.yml has an empty "%s"', $domain, $locale, $key));
    }

    /**
     * @dataProvider locales
     */
    public function testTheNotConnectedWarningNamesTheRenewField(string $locale): void
    {
        $label = $this->message('messages', $locale, 'payplug_sylius_payplug_plugin.ui.renew_oauth');
        $warning = $this->message('messages', $locale, self::NOT_CONNECTED_WARNING);

        self::assertIsString($label);
        self::assertIsString($warning);
        self::assertStringContainsString($label, $warning);
    }

    /**
     * @dataProvider locales
     */
    public function testTheNotConnectedWarningNamesBothModes(string $locale): void
    {
        $warning = $this->message('messages', $locale, self::NOT_CONNECTED_WARNING);

        self::assertIsString($warning);
        self::assertStringContainsString('LIVE', $warning);
        self::assertStringContainsString('TEST', $warning);
    }

    /**
     * The warning is also shown next to a ticked Enabled box, on a method enabled without credentials.
     *
     * @dataProvider stateClaims
     */
    public function testTheNotConnectedWarningDoesNotClaimTheMethodIsDisabled(string $locale, string $claim): void
    {
        $warning = $this->message('messages', $locale, self::NOT_CONNECTED_WARNING);

        self::assertIsString($warning);
        self::assertStringNotContainsStringIgnoringCase($claim, $warning);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function stateClaims(): iterable
    {
        yield 'en' => ['en', 'stays disabled'];
        yield 'fr' => ['fr', 'reste désactivé'];
        yield 'it' => ['it', 'rimane disattivato'];
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function messages(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield 'flashes oauth_failed_method_disabled ' . $locale => ['flashes', 'payplug_sylius_payplug_plugin.admin.oauth_failed_method_disabled', $locale];
            yield 'messages not_connected_method_disabled ' . $locale => ['messages', self::NOT_CONNECTED_WARNING, $locale];
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function locales(): iterable
    {
        foreach (self::LOCALES as $locale) {
            yield $locale => [$locale];
        }
    }

    private function message(string $domain, string $locale, string $key): mixed
    {
        $node = Yaml::parseFile(sprintf('%s/../../../translations/%s.%s.yml', __DIR__, $domain, $locale));

        foreach (explode('.', $key) as $segment) {
            if (!\is_array($node) || !\array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }
}
