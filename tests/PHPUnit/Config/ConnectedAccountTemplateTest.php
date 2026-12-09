<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Twig\GatewayCredentialsExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Renders the admin "connected account" block with the Symfony/Sylius Twig helpers stubbed, to
 * check which account line is shown, when the logout button is offered, and when the not-connected
 * warning is shown.
 */
final class ConnectedAccountTemplateTest extends TestCase
{
    private const TEMPLATE = __DIR__ . '/../../../templates/admin/payment_method/form/connected_account.html.twig';

    private const WARNING = '<div class="alert alert-warning" role="alert">payplug_sylius_payplug_plugin.ui.not_connected_method_disabled</div>';

    private const EMAIL = '<div class="fw-bold">merchant@example.com</div>';

    private const CLIENT = ['client_id' => 'id', 'client_secret' => 'secret'];

    public function testAMethodWithoutCredentialsShowsTheWarningWithoutLogout(): void
    {
        $html = $this->render([]);

        self::assertStringContainsString(self::WARNING, $html);
        self::assertStringNotContainsString('[logout]', $html);
    }

    public function testALiveMethodWithOnlyTestCredentialsShowsTheWarningTheAccountAndLogout(): void
    {
        $html = $this->render(['live' => true, 'test_client' => self::CLIENT, 'account_email' => 'merchant@example.com']);

        self::assertStringContainsString(self::WARNING, $html);
        self::assertStringContainsString(self::EMAIL, $html);
        self::assertStringContainsString('[logout]', $html);
    }

    public function testEmptyStringCredentialsShowTheWarning(): void
    {
        $html = $this->render(['live' => true, 'live_client' => ['client_id' => '', 'client_secret' => '']]);

        self::assertStringContainsString(self::WARNING, $html);
        self::assertStringContainsString('[logout]', $html);
    }

    /**
     * @dataProvider connectedConfigs
     *
     * @param array<string, mixed> $config
     */
    public function testAConnectedMethodShowsNoWarning(array $config, string $expectedAccount): void
    {
        $html = $this->render($config);

        self::assertStringContainsString($expectedAccount, $html);
        self::assertStringContainsString('[logout]', $html);
        self::assertStringNotContainsString(self::WARNING, $html);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function connectedConfigs(): iterable
    {
        yield 'live with live credentials, with email' => [['live' => true, 'live_client' => self::CLIENT, 'account_email' => 'merchant@example.com'], self::EMAIL];
        yield 'test with test credentials, with email' => [['live' => false, 'test_client' => self::CLIENT, 'account_email' => 'merchant@example.com'], self::EMAIL];
        yield 'live with live credentials, no email' => [['live' => true, 'live_client' => self::CLIENT], 'payplug_sylius_payplug_plugin.ui.connected_account_unknown'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function render(array $config): string
    {
        $template = file_get_contents(self::TEMPLATE);
        self::assertIsString($template);

        $twig = new Environment(new ArrayLoader(['connected_account' => $template]));
        $twig->addExtension(new GatewayCredentialsExtension());
        $twig->addFunction(new TwigFunction('path', static fn (): string => '[logout]'));
        $twig->addFunction(new TwigFunction('sylius_csrf_protection_enabled', static fn (): bool => false));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (): string => 'token'));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        return $twig->render('connected_account', [
            'hookable_metadata' => ['context' => ['form' => ['vars' => ['data' => [
                'id' => 42,
                'gatewayConfig' => ['config' => $config],
            ]]]]],
        ]);
    }
}
