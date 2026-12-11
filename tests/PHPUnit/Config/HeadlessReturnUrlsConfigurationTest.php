<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\DependencyInjection\Configuration;
use PayPlug\SyliusPayPlugPlugin\DependencyInjection\PayPlugSyliusPayPlugExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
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
     * @param array<array<string, mixed>> $configs
     *
     * @return array<string, mixed>
     */
    private function process(array $configs): array
    {
        return (new Processor())->processConfiguration(new Configuration(), $configs);
    }
}
