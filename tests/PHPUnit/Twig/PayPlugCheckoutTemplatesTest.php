<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Twig;

use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\CanSaveCardCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolver;
use PayPlug\SyliusPayPlugPlugin\Twig\PayPlugExtension;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Symfony\Component\Yaml\Yaml;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders the Twig checkout templates with the plugin's real Twig extension and the production
 * defaults of config/services.yaml, with only the Symfony helpers stubbed.
 */
final class PayPlugCheckoutTemplatesTest extends TestCase
{
    private const SERVICES_FILE = __DIR__ . '/../../../config/services.yaml';

    private const INTEGRATED_TEMPLATE = __DIR__ . '/../../../templates/shop/integrated/index.html.twig';

    private const HOSTED_FIELDS_TEMPLATE = __DIR__ . '/../../../templates/shop/hosted_fields/index.html.twig';

    public function testTheIntegratedTemplateLoadsTheSameLibraryUrlByDefault(): void
    {
        $html = $this->render(self::INTEGRATED_TEMPLATE, ['is_live' => true]);

        self::assertSame(['https://cdn.payplug.com/js/integrated-payment/v1/index.js'], $this->scriptSources($html));
    }

    public function testTheIntegratedTemplateLoadsTheLibraryFromTheConfiguredUrl(): void
    {
        $html = $this->render(self::INTEGRATED_TEMPLATE, ['is_live' => true], 'https://cdn.staging.example.test/x.js');

        self::assertSame(['https://cdn.staging.example.test/x.js'], $this->scriptSources($html));
    }

    public function testTheIntegratedTemplatePrintsTheTestModeFromTheAccount(): void
    {
        self::assertStringContainsString("is_test_mode: '1'", $this->render(self::INTEGRATED_TEMPLATE, ['is_live' => false]));
        self::assertStringContainsString("is_test_mode: ''", $this->render(self::INTEGRATED_TEMPLATE, ['is_live' => true]));
    }

    public function testTheHostedFieldsTemplatePrintsTheSdkUrlAndTheCompanyIdFromTheAccount(): void
    {
        $html = $this->render(self::HOSTED_FIELDS_TEMPLATE, ['is_live' => false, 'company_ref' => 'cmp_abc123']);

        self::assertSame(['https://js.dalenys.com/hosted-fields/v2.2.0/hosted-fields.min.js'], $this->scriptSources($html));
        self::assertStringContainsString("companyId: 'cmp_abc123'", $html);
        self::assertStringContainsString('allowed_brands', $html);
    }

    public function testTheHostedFieldsTemplateKeepsAnEmptyCompanyIdWhenTheAccountIsEmpty(): void
    {
        self::assertStringContainsString("companyId: ''", $this->render(self::HOSTED_FIELDS_TEMPLATE, []));
    }

    public function testTheExistingTwigFunctionsAreStillRegistered(): void
    {
        $names = array_map(static fn (TwigFunction $function): string => $function->getName(), $this->extension([])->getFunctions());

        foreach ([
            'is_save_card_enabled',
            'is_payplug_test_mode_enabled',
            'payplug_hosted_fields_company_id',
            'payplug_hosted_fields_sdk_url',
            'payplug_display_mode',
        ] as $name) {
            self::assertContains($name, $names);
        }
    }

    /**
     * @return list<string> the script URLs as the browser reads them, attribute entities decoded
     */
    private function scriptSources(string $html): array
    {
        preg_match_all('/<script[^>]* src="([^"]*)"/', $html, $matches);

        return array_map(static fn (string $src): string => html_entity_decode($src, \ENT_QUOTES | \ENT_HTML5), $matches[1]);
    }

    /**
     * @param array<string, mixed> $account
     */
    private function render(string $templateFile, array $account, ?string $integratedPaymentSdkUrl = null): string
    {
        $template = file_get_contents($templateFile);
        self::assertIsString($template);

        $twig = new Environment(new ArrayLoader(['template' => $template]));
        $twig->addExtension($this->extension($account, $integratedPaymentSdkUrl));
        foreach (['stimulus_target', 'asset', 'path', 'payplug_integrated_payment_csrf_token'] as $function) {
            $twig->addFunction(new TwigFunction($function, static fn (): string => '', ['is_safe' => ['html']]));
        }
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getConfig')->willReturn([]);
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getId')->willReturn(1);
        $paymentMethod->method('getCode')->willReturn('payplug');
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        return $twig->render('template', [
            'paymentMethod' => $paymentMethod,
            'hasSavedCards' => false,
            'payment' => ['details' => []],
            'app' => ['request' => ['locale' => 'fr_FR']],
        ]);
    }

    /**
     * @param array<string, mixed> $account
     */
    private function extension(array $account, ?string $integratedPaymentSdkUrl = null): PayPlugExtension
    {
        $parameters = Yaml::parseFile(self::SERVICES_FILE, Yaml::PARSE_CUSTOM_TAGS)['parameters'];

        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->method('getAccount')->willReturn($account);
        $apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        return new PayPlugExtension(
            $this->createMock(CanSaveCardCheckerInterface::class),
            new GatewayAccountResolver($apiClientFactory),
            $parameters['payplug.hosted_fields_sdk_url.default'],
            $integratedPaymentSdkUrl ?? $parameters['payplug.integrated_payment_sdk_url.default'],
        );
    }
}
