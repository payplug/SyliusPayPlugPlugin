<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The popin descriptions and the legal mention are translations holding HTML, rendered raw; only the
 * values placed into them may be escaped.
 */
final class OneyPopinTemplateTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const LEGAL_MENTION = <<<'HTML'
        <small>
            Offre de financement avec apport
            obligatoire, réservée aux particuliers
            et valable pour tout achat de 100,00 € à
            3 000,00 €. Sous réserve d’acceptation par
            Oney Bank. Vous disposez d’un délai
            de 14 jours pour renoncer à votre
            crédit. Oney Bank - SA au capital de
            50 741 215€ - 40 Avenue de Flandre 59

            170 Croix - 546 380 197 RCS Lille Métro-
            pole - n° Orias 07 023 261 www.orias.fr.

            Correspondance : CS 60 006 - 59895
            Lille Cedex - www.oney.fr
        </small>

        HTML;

    /**
     * @dataProvider legitimateDescriptions
     */
    public function testTheDescriptionOfEachChoiceKeepsItsMarkupAndFormattedValues(
        string $locale,
        string $x3,
        string $x4,
    ): void {
        $html = $this->render($locale, $this->simulation(19.5, '7.2'));

        self::assertStringContainsString($x3, $html);
        self::assertStringContainsString($x4, $html);
        self::assertStringNotContainsString('&lt;', $html);
        self::assertStringNotContainsString('&amp;', $html);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function legitimateDescriptions(): iterable
    {
        yield 'fr' => [
            'fr',
            "<p><strong> Apport : 123,45 € <br>\n+ 3 mensualités de : 100,00 €</strong> <br>\nDont coût du financement : 1 234,56 € TAEG : 19.5%</p>\n",
            "<p><strong> Apport : 98,76 € <br>\n+ 4 mensualités de : 75,00 €</strong> <br>\nDont coût du financement : 9,87 € TAEG : 7.2%</p>\n",
        ];
        yield 'en' => [
            'en',
            "<p><strong>Downpayment: 123,45 € <br>\n+ 3 monthly installments of: 100,00 €</strong> <br>\nOf which cost of financing: 1 234,56 € APR: 19.5%</p>\n",
            "<p><strong>Downpayment: 98,76 € <br>\n+ 4 monthly installments of: 75,00 €</strong> <br>\nOf which cost of financing: 9,87 € APR: 7.2%</p>\n",
        ];
        yield 'it' => [
            'it',
            "<p><strong> Apporto: 123,45 € <br>\n+ 3 mensualità: 100,00 €</strong> <br>\ndi cui costo del finanziamento: 1 234,56 € TAEG : 19.5%</p>\n",
            "<p><strong> Apporto: 98,76 € <br>\n+ 4 mensualità: 75,00 €</strong> <br>\ndi cui costo del finanziamento: 9,87 € TAEG : 7.2%</p>\n",
        ];
    }

    public function testAZeroRateIsShownAsZero(): void
    {
        $html = $this->render('fr', $this->simulation(0, '0'));

        self::assertSame(2, substr_count($html, 'TAEG : 0%</p>'));
    }

    /**
     * @dataProvider locales
     */
    public function testTheLegalMentionKeepsItsMarkupAndFormattedAmounts(string $locale): void
    {
        self::assertStringContainsString(self::LEGAL_MENTION, $this->render($locale, $this->simulation(19.5, '7.2')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        yield 'fr' => ['fr'];
        yield 'en' => ['en'];
        yield 'it' => ['it'];
    }

    public function testTheWithoutFeesPopinKeepsItsMarkup(): void
    {
        $html = $this->render('fr', $this->simulation(0, '0', 'without_fees'), true);

        self::assertStringContainsString('<u>sans frais</u>', $html);
        self::assertStringContainsString('<section class="section-x3_without_fees">', $html);
        self::assertStringContainsString("<p><strong> Apport : 123,45 € <br>\n+ 3 mensualités de : 100,00 €</strong> <br>\nDont coût du financement : 1 234,56 € TAEG : 0%</p>\n", $html);
        self::assertStringContainsString(
            str_replace('Offre de financement avec apport', 'Offre de financement sans assurance avec apport', self::LEGAL_MENTION),
            $html,
        );
    }

    public function testAnIneligibleCartShowsTheUnavailableMessage(): void
    {
        $html = $this->render('fr', []);

        self::assertStringContainsString(
            '<p class="reasons">La simulation de votre échéancier est temporairement indisponible. Vous retrouverez cette information à l&#039;étape du paiement.</p>',
            $html,
        );
        self::assertStringNotContainsString('<section', $html);
    }

    public function testAScriptInTheRateIsShownAsText(): void
    {
        $html = $this->render('fr', $this->simulation('<script>alert(1)</script>', '<img src=x onerror=alert(2)>'));

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('TAEG : &lt;script&gt;alert(1)&lt;/script&gt;%</p>', $html);
        self::assertStringContainsString('TAEG : &lt;img src=x onerror=alert(2)&gt;%</p>', $html);
        self::assertStringContainsString('<p><strong> Apport : 123,45 € <br>', $html);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $locale, array $data, bool $withoutFees = false): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::ROOT . '/templates', 'PayPlugSyliusPayPlugPlugin');
        $loader->addPath(self::ROOT . '/vendor/sylius/sylius/src/Sylius/Bundle/ShopBundle/templates', 'SyliusShop');
        $twig = new Environment($loader, ['strict_variables' => true]);

        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', self::ROOT . '/translations/messages.' . $locale . '.yml', $locale);
        $twig->addExtension(new TranslationExtension($translator));

        $twig->addGlobal('sylius', [
            'channel' => ['baseCurrency' => ['code' => 'EUR']],
            'currencyCode' => 'EUR',
            'localeCode' => $locale,
        ]);
        $twig->addFilter(new TwigFilter('sylius_convert_money', static fn (int $amount): int => $amount));
        $twig->addFilter(new TwigFilter('sylius_format_money', static fn (int $amount): string => number_format($amount / 100, 2, ',', ' ') . ' €'));
        foreach (['sylius_calculate_price', 'sylius_calculate_original_price', 'sylius_calculate_lowest_price'] as $unusedMacroFilter) {
            $twig->addFilter(new TwigFilter($unusedMacroFilter, static fn (): int => 0));
        }
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/' . $path));
        $twig->addFunction(new TwigFunction('is_oney_without_fees', static fn (): bool => $withoutFees));
        $twig->addFunction(new TwigFunction('oney_supported_choices', static fn (): array => $withoutFees
            ? ['x3_without_fees', 'x4_without_fees']
            : ['x3_with_fees', 'x4_with_fees']));

        return $twig->render('@PayPlugSyliusPayPlugPlugin/shop/oney/popin.html.twig', [
            'data' => $data,
            'ineligibilityData' => ['reasons' => [], 'trans_params' => []],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function simulation(mixed $x3Rate, mixed $x4Rate, string $fees = 'with_fees'): array
    {
        return [
            'x3_' . $fees => [
                'down_payment_amount' => 12345,
                'installments' => array_fill(0, 3, ['amount' => 10000]),
                'total_cost' => 123456,
                'effective_annual_percentage_rate' => $x3Rate,
            ],
            'x4_' . $fees => [
                'down_payment_amount' => 9876,
                'installments' => array_fill(0, 4, ['amount' => 7500]),
                'total_cost' => 987,
                'effective_annual_percentage_rate' => $x4Rate,
            ],
            'min_amount' => 10000,
            'max_amount' => 300000,
        ];
    }
}
