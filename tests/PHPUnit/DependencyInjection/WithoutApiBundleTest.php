<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\DependencyInjection;

use PayPlug\SyliusPayPlugPlugin\Command\Handler\AddPaymentRequestHandlerDecorator;
use PayPlug\SyliusPayPlugPlugin\DependencyInjection\PayPlugSyliusPayPlugExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class WithoutApiBundleTest extends TestCase
{
    public function testTheShopApiDecoratorIsDroppedWithoutTheSyliusApiBundle(): void
    {
        $plugin = new ContainerBuilder();
        (new PayPlugSyliusPayPlugExtension())->load([], $plugin);
        $definition = $plugin->getDefinition(AddPaymentRequestHandlerDecorator::class);
        // The bindings of the plugin prototype target services this container leaves out.
        $definition->setBindings([]);

        $container = new ContainerBuilder();
        $container->setDefinition(AddPaymentRequestHandlerDecorator::class, $definition)->setPublic(true);
        $container->compile();

        self::assertFalse($container->has(AddPaymentRequestHandlerDecorator::class));
    }
}
