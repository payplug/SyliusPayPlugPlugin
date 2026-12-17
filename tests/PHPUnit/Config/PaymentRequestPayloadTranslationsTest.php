<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class PaymentRequestPayloadTranslationsTest extends TestCase
{
    private const LOCALES = ['en', 'fr', 'it'];

    /**
     * @dataProvider violationCodes
     */
    public function testEveryViolationCodeIsTranslated(string $code): void
    {
        foreach (self::LOCALES as $locale) {
            $message = $this->message($locale, InvalidPaymentRequestPayloadException::translationKey($code));

            self::assertIsString($message, sprintf('validators.%s.yml has no message for "%s"', $locale, $code));
            self::assertNotSame('', trim($message));
            self::assertDoesNotMatchRegularExpression('/%[a-z_]+%/', $message, 'The messages never repeat the submitted value.');
        }
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function violationCodes(): iterable
    {
        foreach (InvalidPaymentRequestPayloadException::CODES as $code) {
            yield $code => [$code];
        }
    }

    private function message(string $locale, string $key): mixed
    {
        $node = Yaml::parseFile(sprintf('%s/../../../translations/validators.%s.yml', __DIR__, $locale));

        foreach (explode('.', $key) as $segment) {
            if (!\is_array($node) || !\array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return $node;
    }
}
