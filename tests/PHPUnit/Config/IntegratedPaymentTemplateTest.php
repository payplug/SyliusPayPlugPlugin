<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Renders the Integrated Payment form with the Symfony/Sylius Twig helpers stubbed and the plugin's
 * real translations, to check what the Stimulus controller reads from the page.
 */
final class IntegratedPaymentTemplateTest extends TestCase
{
    private const MESSAGE_KEY = 'payplug_sylius_payplug_plugin.ui.integrated_payment.payment_error.';

    /**
     * @dataProvider locales
     */
    public function testTheErrorMessagesAreGivenToTheScriptInTheShopperLanguage(string $locale): void
    {
        $translator = $this->translator($locale);
        $html = $this->render($translator, ['id' => 3]);

        foreach (['generic', 'order_already_paid'] as $name) {
            self::assertTrue($translator->getCatalogue($locale)->defines(self::MESSAGE_KEY . $name));
            self::assertSame($translator->trans(self::MESSAGE_KEY . $name), $this->scriptString($html, $name));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en'];
        yield 'fr' => ['fr'];
        yield 'it' => ['it'];
    }

    /**
     * @dataProvider orders
     *
     * @param array<string, mixed> $order
     */
    public function testTheCsrfTokenOfTheOrderIsGivenToTheScriptAndKeptOutOfTheUrl(
        array $order,
        string $expectedRoute,
    ): void {
        $html = $this->render($this->translator('en'), $order);

        self::assertSame('token-of-order-3', $this->scriptString($html, 'csrf_token'));
        self::assertStringContainsString("init_payment: '" . $expectedRoute . "'", $html);
        self::assertSame(1, substr_count($html, 'order\\u002D3'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function orders(): iterable
    {
        yield 'cart without a token value' => [['id' => 3, 'tokenValue' => null, 'getCheckoutCompletedAt' => null], '[init paymentMethodId]'];
        yield 'placed order paid again' => [['id' => 3, 'tokenValue' => 'abc', 'getCheckoutCompletedAt' => 'now'], '[init paymentMethodId,orderToken]'];
    }

    public function testNoCsrfTokenIsGivenToTheScriptWhenTheProtectionIsOff(): void
    {
        $html = $this->render($this->translator('en'), ['id' => 3], static fn (): ?string => null);

        self::assertStringNotContainsString('csrf_token', $html);
        self::assertStringContainsString('init_payment:', $html);
    }

    public function testTheErrorAreaIsAnEmptyAlert(): void
    {
        self::assertMatchesRegularExpression(
            '#<div\s+class="payplugIntegratedPayment__error payplugIntegratedPayment__error--payment payplugIntegratedPayment__error--hide"\s+role="alert"\s+\[target error\]\s*></div>#',
            $this->render($this->translator('en'), ['id' => 3]),
        );
    }

    private function scriptString(string $html, string $name): mixed
    {
        self::assertSame(1, preg_match(sprintf("/\\b%s: '([^']*)'/", $name), $html, $matches), $name . ' is missing');

        return json_decode('"' . preg_replace('/\\\\x([0-9A-F]{2})/', '\\\\u00$1', $matches[1]) . '"');
    }

    private function translator(string $locale): Translator
    {
        $translator = new Translator($locale);
        $translator->addLoader('yml', new YamlFileLoader());
        $translator->addResource('yml', sprintf('%s/../../../translations/messages.%s.yml', __DIR__, $locale), $locale);

        return $translator;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function render(Translator $translator, array $order, ?\Closure $csrfToken = null): string
    {
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../../templates/shop/integrated'), ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension($translator));

        $functions = [
            'path' => static fn (string $name, array $parameters): string => sprintf('[init %s]', implode(',', array_keys($parameters))),
            'asset' => static fn (string $path): string => $path,
            'is_payplug_test_mode_enabled' => static fn (): bool => true,
            'is_save_card_enabled' => static fn (): bool => false,
            'stimulus_target' => static fn (string $controller, string $target): string => sprintf('[target %s]', $target),
            'payplug_integrated_payment_csrf_token' => $csrfToken ?? static fn (array $order): string => 'token-of-order-' . $order['id'],
            'payplug_integrated_payment_sdk_url' => static fn (): string => 'https://cdn.payplug.com/js/integrated-payment/v1/index.js',
        ];
        foreach ($functions as $name => $function) {
            $twig->addFunction(new TwigFunction($name, $function));
        }

        return $twig->render('index.html.twig', [
            'order' => $order + ['tokenValue' => null, 'getCheckoutCompletedAt' => null],
            'payment' => null,
            'hasSavedCards' => false,
            'paymentMethod' => ['id' => 42, 'code' => 'payplug', 'gatewayConfig' => ['config' => []]],
        ]);
    }
}
