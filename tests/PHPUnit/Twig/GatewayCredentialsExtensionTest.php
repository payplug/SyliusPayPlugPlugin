<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Twig;

use PayPlug\SyliusPayPlugPlugin\Twig\GatewayCredentialsExtension;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class GatewayCredentialsExtensionTest extends TestCase
{
    private const CLIENT = ['client_id' => 'id', 'client_secret' => 'secret'];

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function configs(): iterable
    {
        yield 'live with live credentials' => [['live' => true, 'live_client' => self::CLIENT], true];
        yield 'test with test credentials' => [['live' => false, 'test_client' => self::CLIENT], true];
        yield 'no mode, test credentials' => [['test_client' => self::CLIENT], true];
        yield 'live with only test credentials' => [['live' => true, 'test_client' => self::CLIENT], false];
        yield 'test with only live credentials' => [['live' => false, 'live_client' => self::CLIENT], false];
        yield 'empty client_id' => [['live' => true, 'live_client' => ['client_id' => '', 'client_secret' => 'secret']], false];
        yield 'empty client_secret' => [['live' => true, 'live_client' => ['client_id' => 'id', 'client_secret' => '']], false];
        yield 'non-string client_id' => [['live' => true, 'live_client' => ['client_id' => 42, 'client_secret' => 'secret']], false];
        yield 'client not an array' => [['live' => true, 'live_client' => 'id'], false];
        yield 'no credentials' => [[], false];
    }

    /**
     * @dataProvider configs
     *
     * @param array<string, mixed> $config
     */
    public function testPayplugIsConnectedChecksTheCredentialsOfTheActiveMode(array $config, bool $expected): void
    {
        $twig = new Environment(new ArrayLoader(['check' => '{{ payplug_is_connected(config) ? "yes" : "no" }}']));
        $twig->addExtension(new GatewayCredentialsExtension());

        self::assertSame($expected ? 'yes' : 'no', $twig->render('check', ['config' => $config]));
    }
}
