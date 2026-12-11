<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class InvalidReturnUrlTranslationTest extends TestCase
{
    /**
     * @dataProvider locales
     */
    public function testTheErrorKeyIsTranslated(string $locale): void
    {
        $messages = Yaml::parseFile(__DIR__ . '/../../../translations/messages.' . $locale . '.yml');
        $message = $messages;
        foreach (explode('.', InvalidFrontUrlException::MESSAGE) as $segment) {
            self::assertIsArray($message);
            $message = $message[$segment] ?? null;
        }

        self::assertIsString($message, sprintf('messages.%s.yml is missing "%s"', $locale, InvalidFrontUrlException::MESSAGE));
        self::assertNotSame('', trim($message));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en'];
        yield 'fr' => ['fr'];
        yield 'it' => ['it'];
    }
}
