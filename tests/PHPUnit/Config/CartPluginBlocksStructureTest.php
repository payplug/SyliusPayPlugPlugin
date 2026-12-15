<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidget;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The Sylius cart form is a Live Component: the browser merges the new HTML into the old DOM by
 * position and tag. A plugin block that adds or removes a top-level element shifts the following
 * siblings of the zone, and the checkout button is lost when it gets paired with a sibling the merge
 * ignores (`data-live-ignore`). Whatever the state of the Scalapay widget and of Oney, the cart
 * hookables of the plugin render the same top-level elements.
 */
final class CartPluginBlocksStructureTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const EXPECTED = [['div', 'payplug-cart-scalapay'], ['div', 'payplug-cart-oney']];

    /**
     * @dataProvider states
     */
    public function testTheTopLevelElementsDoNotDependOnTheState(
        bool $widget,
        bool $oneyEnabled,
        bool $canShowMea,
        bool $eligible,
    ): void {
        self::assertSame(self::EXPECTED, $this->topLevelElements($widget, $oneyEnabled, $canShowMea, $eligible));
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool, 2: bool, 3: bool}>
     */
    public static function states(): iterable
    {
        foreach (['shown' => true, 'hidden' => false] as $label => $widget) {
            yield \sprintf('widget %s, oney disabled', $label) => [$widget, false, true, true];
            yield \sprintf('widget %s, oney message not shown', $label) => [$widget, true, false, true];
            yield \sprintf('widget %s, oney eligible', $label) => [$widget, true, true, true];
            yield \sprintf('widget %s, oney ineligible', $label) => [$widget, true, true, false];
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function topLevelElements(bool $widget, bool $oneyEnabled, bool $canShowMea, bool $eligible): array
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::ROOT . '/templates', 'PayPlugSyliusPayPlugPlugin');
        $twig = new Environment($loader, ['strict_variables' => true]);

        $scalapay = $widget ? new ScalapayWidget('cart', 'TESTTOKEN1', '["#total"]', 'fr', ',', 'integration') : null;
        $twig->addFunction(new TwigFunction('payplug_scalapay_cart_widget', static fn (): ?ScalapayWidget => $scalapay));
        $twig->addFunction(new TwigFunction('is_oney_enabled', static fn (): bool => $oneyEnabled));
        $twig->addFunction(new TwigFunction('can_show_mea', static fn (): bool => $canShowMea));
        $twig->addFunction(new TwigFunction('oney_cart_eligible', static fn (): bool => $eligible));
        $twig->addFunction(new TwigFunction('is_oney_without_fees', static fn (): bool => false));
        $twig->addFunction(new TwigFunction('oney_ineligible_reasons', static fn (): array => ['reasons' => ['reason.amount'], 'trans_params' => []]));
        $twig->addFunction(new TwigFunction('stimulus_controller', static fn (): string => 'data-controller="oney-popin"', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('stimulus_target', static fn (): string => 'data-target', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('path', static fn (string $route): string => '/' . $route));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/' . $path));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        // Hook order: pay_with_scalapay (priority 50), then pay_with_oney (priority 1).
        $html = $twig->render('@PayPlugSyliusPayPlugPlugin/shop/scalapay/cart/widget.html.twig')
            . $twig->render('@PayPlugSyliusPayPlugPlugin/shop/oney/cart/pay_with_oney.html.twig');

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $elements = [];
        foreach ($document->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = [$node->tagName, $node->getAttribute('id')];
            }
        }

        return $elements;
    }
}
