<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\DependencyInjection\Configuration;
use PayPlug\SyliusPayPlugPlugin\DependencyInjection\PayPlugSyliusPayPlugExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\ValidateEnvPlaceholdersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class HeadlessReturnUrlsConfigurationTest extends TestCase
{
    private const PARAMETER = 'payplug_sylius_payplug_plugin.headless.allowed_return_urls';

    public function testWithoutConfigurationNothingIsAllowed(): void
    {
        self::assertSame(['headless' => ['allowed_return_urls' => []]], $this->process([]));
    }

    public function testBasesAreKeptPerChannelCodeWithoutKeyNormalisation(): void
    {
        $config = $this->process([[
            'headless' => [
                'allowed_return_urls' => [
                    'WEB_FR' => ['https://shop.example.fr/checkout/return'],
                    'WEB-US' => ['https://shop.example.com/', 'https://m.example.com/'],
                ],
            ],
        ]]);

        self::assertSame([
            'WEB_FR' => ['https://shop.example.fr/checkout/return'],
            'WEB-US' => ['https://shop.example.com/', 'https://m.example.com/'],
        ], $config['headless']['allowed_return_urls']);
    }

    public function testABaseMustBeAString(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process([['headless' => ['allowed_return_urls' => ['WEB_FR' => [['nested']]]]]]);
    }

    /**
     * A base the validator would skip at runtime would fail every payment request of its channel
     * with `not_allowed`: the container does not compile instead.
     *
     * @dataProvider invalidBases
     */
    public function testAnInvalidBaseFailsWithTheUrlAndTheReason(string $base, string $reason): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf(
            'Invalid configuration for path "pay_plug_sylius_pay_plug.headless.allowed_return_urls.WEB_FR.0": The allowed return URL "%s" %s.',
            $base,
            $reason,
        ));

        $this->process([['headless' => ['allowed_return_urls' => ['WEB_FR' => [$base]]]]]);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function invalidBases(): iterable
    {
        $https = 'must use https (http is only allowed for localhost and 127.0.0.1)';
        $notAbsolute = 'is not an absolute http or https URL';

        yield 'http on a public host' => ['http://shop.example.fr/', $https];
        yield 'query' => ['https://shop.example.fr/?x=1', 'must not contain a query or a fragment'];
        yield 'fragment' => ['https://shop.example.fr/#top', 'must not contain a query or a fragment'];
        yield 'user info' => ['https://user:secret@shop.example.fr/', 'must not contain user info'];
        yield 'unparsable' => ['not a url', $notAbsolute];
        yield 'relative' => ['/checkout/return', $notAbsolute];
        yield 'other scheme' => ['ftp://shop.example.fr/', $notAbsolute];
        yield 'dot segment' => ['https://shop.example.fr/a/../b', $notAbsolute];
    }

    /**
     * @dataProvider validBases
     */
    public function testAValidBaseIsKept(string $base): void
    {
        self::assertSame([$base], $this->process([['headless' => ['allowed_return_urls' => ['WEB_FR' => [$base]]]]])['headless']['allowed_return_urls']['WEB_FR']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validBases(): iterable
    {
        yield 'https with a path' => ['https://shop.example.fr/checkout/return'];
        yield 'https origin only' => ['https://shop.example.fr'];
        yield 'https with a port' => ['https://shop.example.fr:8443/pay'];
        yield 'http on localhost' => ['http://localhost:3010/'];
        yield 'http on 127.0.0.1' => ['http://127.0.0.1/'];
    }

    /**
     * An environment variable is only known at runtime: its value is not checked here, its default
     * is.
     */
    public function testABaseFromAnEnvironmentVariableCompiles(): void
    {
        $container = $this->containerWithAllowlist(['WEB_FR' => ['%env(FRONT_RETURN_URL)%']]);

        (new MergeExtensionConfigurationPass())->process($container);
        (new ValidateEnvPlaceholdersPass())->process($container);

        self::assertCount(1, $container->getParameter(self::PARAMETER)['WEB_FR']);
    }

    public function testAnInvalidDefaultOfAnEnvironmentVariableFails(): void
    {
        $container = $this->containerWithAllowlist(['WEB_FR' => ['%env(FRONT_RETURN_URL)%']]);
        $container->setParameter('env(FRONT_RETURN_URL)', 'http://shop.example.fr/');
        (new MergeExtensionConfigurationPass())->process($container);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('must use https');

        (new ValidateEnvPlaceholdersPass())->process($container);
    }

    public function testTheExtensionExposesTheAllowlistAsAParameter(): void
    {
        $container = new ContainerBuilder();
        (new PayPlugSyliusPayPlugExtension())->load([
            ['headless' => ['allowed_return_urls' => ['WEB_FR' => ['https://shop.example.fr/']]]],
        ], $container);

        self::assertSame(['WEB_FR' => ['https://shop.example.fr/']], $container->getParameter(self::PARAMETER));
    }

    public function testTheParameterIsEmptyWithoutConfiguration(): void
    {
        $container = new ContainerBuilder();
        (new PayPlugSyliusPayPlugExtension())->load([], $container);

        self::assertSame([], $container->getParameter(self::PARAMETER));
    }

    public function testTheExtensionAliasIsTheConfigurationRoot(): void
    {
        self::assertSame('pay_plug_sylius_pay_plug', (new PayPlugSyliusPayPlugExtension())->getAlias());
    }

    /**
     * @param array<string, list<string>> $allowlist
     */
    private function containerWithAllowlist(array $allowlist): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new PayPlugSyliusPayPlugExtension());
        $container->loadFromExtension('pay_plug_sylius_pay_plug', ['headless' => ['allowed_return_urls' => $allowlist]]);

        return $container;
    }

    /**
     * @param array<array<string, mixed>> $configs
     *
     * @return array<string, mixed>
     */
    private function process(array $configs): array
    {
        return (new Processor())->processConfiguration(new Configuration(), $configs);
    }
}
