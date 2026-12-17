<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

final class OneyTwigRoutesContractTest extends KernelTestCase
{
    /**
     * @dataProvider twigRoutesProvider
     *
     * @param list<string> $methods
     */
    public function testTheTwigOneyRouteKeepsItsPathAndMethods(string $name, string $path, array $methods): void
    {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $route = $router->getRouteCollection()->get($name);

        self::assertNotNull($route);
        self::assertSame($path, $route->getPath());
        self::assertSame($methods, $route->getMethods());
        self::assertStringNotContainsString('/api/', $route->getPath());
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function twigRoutesProvider(): iterable
    {
        yield 'product eligibility' => ['payplug_sylius_oney_is_product_eligible', '/{_locale}/payplug/oney/is-product-eligible', ['GET']];
        yield 'simulation popin' => ['payplug_sylius_oney_simulation_popin', '/{_locale}/payplug/oney_popin', ['GET']];
        yield 'complete info' => ['payplug_sylius_oney_complete_info', '/{_locale}/payplug/oney_complete_info', ['GET', 'POST']];
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }
}
