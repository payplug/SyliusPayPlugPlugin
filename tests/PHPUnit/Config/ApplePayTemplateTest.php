<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ApplePayTemplateTest extends TestCase
{
    private const TEMPLATE = __DIR__ . '/../../../templates/shop/select_payment/_apple_pay.html.twig';

    private const ORDER_TOKEN = 'the-order-token';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routeAttributes(): iterable
    {
        yield 'prepare' => ['data-validate-merchant-route', 'payplug_shop_checkout_apple_prepare'];
        yield 'complete' => ['data-payment-authorized-route', 'payplug_shop_checkout_apple_confirm'];
        yield 'cancel' => ['data-session-cancel-route', 'payplug_shop_checkout_apple_cancel'];
    }

    /**
     * @dataProvider routeAttributes
     */
    public function testTheApplePayButtonCallsTheRouteOfTheOrderByItsToken(string $attribute, string $route): void
    {
        self::assertSame(
            1,
            substr_count($this->render(), sprintf('%s="/%s?tokenValue=%s"', $attribute, $route, self::ORDER_TOKEN)),
        );
    }

    private function render(): string
    {
        $template = file_get_contents(self::TEMPLATE);
        self::assertIsString($template);

        $twig = new Environment(new ArrayLoader(['apple_pay' => $template]), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction(
            'path',
            static fn (string $name, array $parameters = []): string => '/' . $name . '?' . http_build_query($parameters),
        ));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/' . $path));
        $twig->addFunction(new TwigFunction(
            'stimulus_controller',
            static fn (string $name): string => 'data-controller="' . $name . '"',
            ['is_safe' => ['html']],
        ));
        $twig->addFilter(new TwigFilter(
            'stimulus_controller',
            static fn (string $attributes, string $name): string => $attributes . ' data-controller-' . $name,
            ['is_safe' => ['html']],
        ));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        return $twig->render('apple_pay', [
            'hookable_metadata' => ['context' => [
                'form' => ['vars' => ['id' => 'sylius_shop_checkout_select_payment_payments_0_method_0']],
                'order' => ['total' => 4250, 'tokenValue' => self::ORDER_TOKEN],
            ]],
            'sylius' => ['channel' => [
                'name' => 'Fashion Web Store',
                'hostname' => 'shop.example.com',
                'defaultLocale' => ['code' => 'fr_FR'],
                'baseCurrency' => ['code' => 'EUR'],
            ]],
            'app' => ['request' => ['locale' => 'fr_FR']],
        ]);
    }
}
