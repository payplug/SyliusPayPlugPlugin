<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The cart zone is re-merged by position by the Sylius Live Component: the Oney block keeps one
 * top-level container whatever the state, only its content varies.
 */
final class OneyCartTemplateTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testEmptyContainerWhenOneyIsDisabled(): void
    {
        self::assertSame('<div id="payplug-cart-oney"></div>', trim($this->render(false, true, true)));
    }

    public function testEmptyContainerWhenTheMeaCannotBeShown(): void
    {
        self::assertSame('<div id="payplug-cart-oney"></div>', trim($this->render(true, false, true)));
    }

    public function testEligibleCartShowsTheEnabledPopinInsideTheContainer(): void
    {
        $html = trim($this->render(true, true, true));

        self::assertMatchesRegularExpression('#^<div id="payplug-cart-oney">\s*<div\s+class="oney-info[^"]*"#', $html);
        self::assertStringEndsWith('</div>', $html);
        self::assertStringContainsString('oney-popin enabled', $html);
        self::assertStringContainsString('/bundles/payplugsyliuspayplugplugin/assets/oney/3x4x.svg', $html);
        self::assertStringNotContainsString('class="reasons"', $html);
    }

    public function testIneligibleCartShowsTheReasonsInsideTheContainer(): void
    {
        $html = trim($this->render(true, true, false));

        self::assertMatchesRegularExpression('#^<div id="payplug-cart-oney">\s*<div\s+class="oney-info[^"]*"#', $html);
        self::assertStringContainsString('oney-popin disabled', $html);
        self::assertStringContainsString('/bundles/payplugsyliuspayplugplugin/assets/oney/3x4x-alt.svg', $html);
        self::assertStringContainsString('<p class="reasons">reason.amount</p>', $html);
    }

    private function render(bool $enabled, bool $canShowMea, bool $eligible): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::ROOT . '/templates', 'PayPlugSyliusPayPlugPlugin');
        $twig = new Environment($loader, ['strict_variables' => true]);

        $twig->addFunction(new TwigFunction('is_oney_enabled', static fn (): bool => $enabled));
        $twig->addFunction(new TwigFunction('can_show_mea', static fn (): bool => $canShowMea));
        $twig->addFunction(new TwigFunction('oney_cart_eligible', static fn (): bool => $eligible));
        $twig->addFunction(new TwigFunction('is_oney_without_fees', static fn (): bool => false));
        $twig->addFunction(new TwigFunction('oney_ineligible_reasons', static fn (): array => ['reasons' => ['reason.amount'], 'trans_params' => []]));
        $twig->addFunction(new TwigFunction('stimulus_controller', static fn (): string => 'data-controller="oney-popin"', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('stimulus_target', static fn (): string => 'data-target', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/' . $route));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/' . $path));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        return $twig->render('@PayPlugSyliusPayPlugPlugin/shop/oney/cart/pay_with_oney.html.twig');
    }
}
