<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\ScalapayGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayProductWidget;
use PayPlug\SyliusPayPlugPlugin\Scalapay\ScalapayWidget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;
use Symfony\UX\StimulusBundle\Helper\StimulusHelper;
use Symfony\UX\StimulusBundle\Twig\StimulusTwigExtension;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Renders the storefront Scalapay templates with the widget functions stubbed. The CCD2 rules of
 * the widget are checked on the output: the v5 module script only, the tag alone with no text,
 * class or style around it, and attributes escaped. In the cart, the tag sits alone in a container
 * that only has an id, rendered even without widget. At checkout, the tag sits in a
 * checkout-select-payment trigger container that only toggles its visibility (inline `display`,
 * hidden until the Scalapay method is selected, a choice validated by the PO in PRE-3945), with no
 * other text or styling. On the product page the tag is rendered hidden in the element of the
 * controller that shows it for unit price x quantity: whether it is shown is the only thing set
 * from outside.
 */
final class ScalapayWidgetShopTemplatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const SCRIPT_TAG = '<script type="module" src="https://cdn.scalapay.com/widget/v5/js/scalapay-widget.js"></script>';

    private ?ScalapayWidget $widget = null;

    private ?ScalapayProductWidget $productWidget = null;

    private bool $scriptRequired = false;

    /** @var list<mixed> */
    private array $calls = [];

    public function testScriptIsTheV5ModuleScript(): void
    {
        $this->scriptRequired = true;

        self::assertSame(self::SCRIPT_TAG, trim($this->render('shop/scalapay/script.html.twig')));
    }

    public function testNoScriptWhenNoWidgetCanBeShown(): void
    {
        self::assertSame('', trim($this->render('shop/scalapay/script.html.twig')));
    }

    public function testProductWidgetIsTheBareTagHiddenInItsController(): void
    {
        $this->productWidget = new ScalapayProductWidget(
            new ScalapayWidget('product', 'TESTTOKEN1', '["[data-payplug-scalapay-no-amount-node]"]', 'fr', ',', 'integration'),
            3000,
            5000,
            150000,
        );

        $html = trim($this->render('shop/scalapay/product/widget.html.twig', ['variant' => 'variant-1']));

        self::assertSame(['variant-1'], $this->calls);
        self::assertMatchesRegularExpression('#^<div [^>]*>\s*<scalapay-widget[^>]*></scalapay-widget>\s*</div>$#', $html);
        self::assertSame([
            'data-controller' => 'payplug--sylius-payplug-plugin--scalapay-product-widget',
            'data-payplug--sylius-payplug-plugin--scalapay-product-widget-unit-amount-value' => '3000',
            'data-payplug--sylius-payplug-plugin--scalapay-product-widget-min-amount-value' => '5000',
            'data-payplug--sylius-payplug-plugin--scalapay-product-widget-max-amount-value' => '150000',
        ], $this->attributes($html, 'div'));
        self::assertSame([
            'type' => 'product',
            'merchant-token' => 'TESTTOKEN1',
            'amount-selectors' => '["[data-payplug-scalapay-no-amount-node]"]',
            'locale' => 'fr',
            'amount-separator' => ',',
            'environment' => 'integration',
            'style' => 'display:none',
        ], $this->attributes($html));
    }

    /**
     * @dataProvider cartAndCheckoutTemplates
     */
    public function testCartAndCheckoutWidgetsAreTheBareTagWithoutStyle(
        string $type,
        string $template,
        string $markup,
    ): void {
        $this->widget = new ScalapayWidget($type, 'TESTTOKEN1', '["#total"]', 'fr', ',', 'integration');

        $html = trim($this->render($template, ['order' => 'order-1', 'factory' => ScalapayGatewayFactory::FACTORY_NAME]));

        self::assertMatchesRegularExpression($markup, $html);
        self::assertSame(
            ['type', 'merchant-token', 'amount-selectors', 'locale', 'amount-separator', 'environment'],
            array_keys($this->attributes($html)),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string}>
     */
    public static function cartAndCheckoutTemplates(): iterable
    {
        yield 'cart' => ['cart', 'shop/scalapay/cart/widget.html.twig', '#^<div id="payplug-cart-scalapay">\s*<scalapay-widget[^>]*></scalapay-widget>\s*</div>$#'];
        yield 'checkout' => [
            'checkout',
            'shop/scalapay/checkout/widget.html.twig',
            '#^<div\s+data-target\s+data-payment-input-id="method_1"\s+style="display: none"\s*>\s*<scalapay-widget[^>]*></scalapay-widget>\s*</div>$#',
        ];
    }

    public function testOptionalAttributesAreLeftOut(): void
    {
        $this->widget = new ScalapayWidget('cart', 'TESTTOKEN1', '["#total"]', 'en', null, null);

        $attributes = $this->attributes($this->render('shop/scalapay/cart/widget.html.twig'));

        self::assertSame(['type', 'merchant-token', 'amount-selectors', 'locale'], array_keys($attributes));
    }

    public function testAttributeValuesAreEscaped(): void
    {
        $this->widget = new ScalapayWidget('cart', 'TOKEN"><b>x</b>', '["a\' onload=\'x"]', 'en', null, null);

        $html = $this->render('shop/scalapay/cart/widget.html.twig');

        self::assertStringNotContainsString('<b>', $html);
        self::assertSame('TOKEN"><b>x</b>', $this->attributes($html)['merchant-token']);
        self::assertSame('["a\' onload=\'x"]', $this->attributes($html)['amount-selectors']);
    }

    /**
     * @dataProvider pageTemplates
     */
    public function testNothingIsRenderedWithoutWidget(string $template): void
    {
        self::assertSame('', trim($this->render($template, ['variant' => null, 'order' => 'order-1', 'factory' => ScalapayGatewayFactory::FACTORY_NAME])));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function pageTemplates(): iterable
    {
        yield 'product' => ['shop/scalapay/product/widget.html.twig'];
        yield 'cart' => ['shop/scalapay/cart/widget.html.twig'];
        yield 'checkout' => ['shop/scalapay/checkout/widget.html.twig'];
    }

    /**
     * The cart zone is re-merged by position by the Sylius Live Component: the container is rendered
     * in every state so that the blocks after it, such as the checkout button, keep their place.
     */
    public function testCartRendersAnEmptyContainerWithoutWidget(): void
    {
        self::assertSame('<div id="payplug-cart-scalapay"></div>', trim($this->render('shop/scalapay/cart/widget.html.twig')));
    }

    public function testCheckoutWidgetIsRenderedInTheScalapayRowForTheOrder(): void
    {
        $this->widget = new ScalapayWidget('checkout', 'TESTTOKEN1', '["#sylius-shop-checkout-summary-order-total"]', 'fr', ',', null);

        $html = $this->render('shop/scalapay/checkout/widget.html.twig', ['order' => 'order-1', 'factory' => ScalapayGatewayFactory::FACTORY_NAME]);

        self::assertSame(['order-1'], $this->calls);
        self::assertSame('checkout', $this->attributes($html)['type']);
    }

    public function testCheckoutWidgetIsNotRenderedInTheRowOfAnotherMethod(): void
    {
        $this->widget = new ScalapayWidget('checkout', 'TESTTOKEN1', '["#total"]', 'fr', ',', null);

        self::assertSame('', trim($this->render('shop/scalapay/checkout/widget.html.twig', ['order' => 'order-1', 'factory' => OneyGatewayFactory::FACTORY_NAME])));
        self::assertSame([], $this->calls);
    }

    public function testTheV5ScriptIsTheOnlyScalapayScriptShipped(): void
    {
        $finder = (new Finder())->files()
            ->in([self::ROOT . '/templates', self::ROOT . '/assets', self::ROOT . '/public', self::ROOT . '/src', self::ROOT . '/config'])
            ->exclude('node_modules')
            ->contains('/scalapay\.com|scalapay-widget-loader|scalapay\.js|scalapay\.min\.js/i');

        $files = [];
        foreach ($finder as $file) {
            $files[] = $file->getRelativePathname();
            self::assertSame(1, substr_count($file->getContents(), 'cdn.scalapay.com'), $file->getRelativePathname());
            self::assertStringContainsString(self::SCRIPT_TAG, $file->getContents());
        }

        self::assertSame(['shop/scalapay/script.html.twig'], $files);
    }

    public function testNoStylesheetTargetsTheWidget(): void
    {
        $finder = (new Finder())->files()
            ->in([self::ROOT . '/assets', self::ROOT . '/public', self::ROOT . '/templates'])
            ->exclude('node_modules')
            ->name(['*.css', '*.scss', '*.less', '*.js'])
            ->notName(['scalapay-product-widget_controller.js', 'scalapay-product-widget_controller.test.js'])
            ->contains('scalapay-widget');

        self::assertCount(0, $finder);
    }

    /**
     * The product page controller only shows or hides the widget and gives it the amount.
     */
    public function testTheProductControllerOnlySetsTheAmountAndTheDisplayOfTheWidget(): void
    {
        $controller = (string) file_get_contents(self::ROOT . '/assets/shop/controllers/scalapay-product-widget_controller.js');

        preg_match_all('/\bwidget\.([\w.]+)/', $controller, $matches);
        $accesses = array_values(array_unique($matches[1]));
        sort($accesses);

        self::assertSame(['getAttribute', 'removeAttribute', 'setAttribute', 'style.display'], $accesses);
        preg_match_all('/\bwidget\.removeAttribute\(([^)]*)\)/', $controller, $removed);
        self::assertSame(["'style'"], array_values(array_unique($removed[1])));
        self::assertDoesNotMatchRegularExpression('/classList|className|innerHTML|textContent|style\.(?!display)/', $controller);
    }

    public function testTheWidgetsAreHookedAlongsideOney(): void
    {
        $hooks = Yaml::parseFile(self::ROOT . '/config/twig_hooks/shop.yaml')['sylius_twig_hooks']['hooks'];
        $product = $hooks['sylius_shop.product.show.content.info.summary'];
        $cart = $hooks['sylius_shop.cart.index.content.form.sections.general#right'];

        self::assertSame('@PayPlugSyliusPayPlugPlugin/shop/scalapay/script.html.twig', $hooks['sylius_shop.base.head']['payplug_scalapay_widget_script']['template'] ?? null);
        self::assertSame('@PayPlugSyliusPayPlugPlugin/shop/scalapay/product/widget.html.twig', $product['pay_with_scalapay']['template'] ?? null);
        self::assertSame('@PayPlugSyliusPayPlugPlugin/shop/scalapay/cart/widget.html.twig', $cart['pay_with_scalapay']['template'] ?? null);
        self::assertSame(
            '@PayPlugSyliusPayPlugPlugin/shop/scalapay/checkout/widget.html.twig',
            $hooks['sylius_shop.shared.form.select_payment.payment.choice.' . ScalapayGatewayFactory::FACTORY_NAME]['scalapay_widget']['template'] ?? null,
        );

        // Between the price (Sylius, 200) and the add-to-cart form (Sylius, 100), next to Oney.
        self::assertGreaterThan($product['pay_with_oney']['priority'], $product['pay_with_scalapay']['priority']);
        self::assertLessThan(200, $product['pay_with_scalapay']['priority']);
        // Between the summary (Sylius, 100) and the checkout button (Sylius, 0), next to Oney.
        self::assertGreaterThan($cart['pay_with_oney']['priority'], $cart['pay_with_scalapay']['priority']);
        self::assertLessThan(100, $cart['pay_with_scalapay']['priority']);
    }

    /**
     * The payment details are rendered inside the <label> of the payment card: a widget there would
     * select the payment method when clicked.
     */
    public function testTheCheckoutWidgetIsNotInThePaymentDetails(): void
    {
        $hooks = Yaml::parseFile(self::ROOT . '/config/twig_hooks/shop.yaml')['sylius_twig_hooks']['hooks'];

        $templates = [];
        foreach ($hooks as $hookName => $hookables) {
            if (str_starts_with($hookName, 'sylius_shop.shared.form.select_payment.payment.choice.details')) {
                $templates = [...$templates, ...array_column($hookables, 'template')];
            }
        }

        self::assertNotContains('@PayPlugSyliusPayPlugPlugin/shop/scalapay/checkout/widget.html.twig', $templates);
    }

    /**
     * @param array{variant?: mixed, order?: mixed, factory?: string} $context
     */
    private function render(string $template, array $context = []): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::ROOT . '/templates', 'PayPlugSyliusPayPlugPlugin');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new StimulusTwigExtension(new StimulusHelper($twig)));

        $twig->addFunction(new TwigFunction('payplug_scalapay_widget_script_required', fn (): bool => $this->scriptRequired));
        $twig->addFunction(new TwigFunction('payplug_scalapay_product_widget', $this->productWidgetFor(...)));
        $twig->addFunction(new TwigFunction('payplug_scalapay_cart_widget', $this->widgetFor(...)));
        $twig->addFunction(new TwigFunction('payplug_scalapay_checkout_widget', $this->widgetFor(...)));
        $twig->addFunction(new TwigFunction('stimulus_target', static fn (): string => 'data-target', ['is_safe' => ['html']]));

        $hookContext = [];
        if (\array_key_exists('variant', $context)) {
            $hookContext['variant'] = $context['variant'];
        }
        if (\array_key_exists('order', $context)) {
            $hookContext['order'] = $context['order'];
            $hookContext['method'] = ['gatewayConfig' => ['factoryName' => $context['factory'] ?? ScalapayGatewayFactory::FACTORY_NAME]];
            $hookContext['form'] = ['vars' => ['id' => 'method_1']];
        }

        return $twig->render('@PayPlugSyliusPayPlugPlugin/' . $template, ['hookable_metadata' => ['context' => $hookContext]]);
    }

    private function widgetFor(mixed $subject = null): ?ScalapayWidget
    {
        if (null !== $subject) {
            $this->calls[] = $subject;
        }

        return $this->widget;
    }

    private function productWidgetFor(mixed $variant = null): ?ScalapayProductWidget
    {
        if (null !== $variant) {
            $this->calls[] = $variant;
        }

        return $this->productWidget;
    }

    /**
     * @return array<string, string>
     */
    private function attributes(string $html, string $tag = 'scalapay-widget'): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<!DOCTYPE html><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $element = $document->getElementsByTagName($tag)->item(0);
        self::assertNotNull($element);

        $attributes = [];
        foreach ($element->attributes ?? [] as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }
}
