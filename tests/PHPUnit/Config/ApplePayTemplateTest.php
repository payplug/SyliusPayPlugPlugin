<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use Sylius\TestApplication\Kernel;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ApplePayTemplateTest extends KernelTestCase
{
    private const TEMPLATE = __DIR__ . '/../../../templates/shop/select_payment/_apple_pay.html.twig';

    private const ORDER_TOKEN = 'the-order-token';

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routeAttributes(): iterable
    {
        yield 'prepare' => ['data-validate-merchant-route', '/payplug/apple-pay/prepare/'];
        yield 'complete' => ['data-payment-authorized-route', '/payplug/apple-pay/complete/'];
        yield 'cancel' => ['data-session-cancel-route', '/payplug/apple-pay/cancel/'];
    }

    /**
     * @dataProvider routeAttributes
     */
    public function testTheApplePayButtonCallsTheRouteOfTheOrderByItsToken(string $attribute, string $path): void
    {
        self::assertSame(
            1,
            substr_count($this->render(), sprintf('%s="%s%s"', $attribute, $path, self::ORDER_TOKEN)),
        );
    }

    private function render(): string
    {
        $template = file_get_contents(self::TEMPLATE);
        self::assertIsString($template);

        $twig = new Environment(new ArrayLoader(['apple_pay' => $template]), ['strict_variables' => true]);
        self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $twig->addExtension(new RoutingExtension($router));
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
