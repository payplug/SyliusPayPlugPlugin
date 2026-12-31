<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Controller\Api\OneyEligibilityController;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\OneySimulationController;
use PayPlug\SyliusPayPlugPlugin\Controller\Api\ScalapayConfigurationController;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * Boots tests/TestApplication without database: the PayPlug Shop API routes resolve under the
 * Sylius Shop API prefix, without locale, behind the anonymous Shop API firewall.
 */
final class ShopApiPayplugRoutesKernelTest extends KernelTestCase
{
    /**
     * @dataProvider routesProvider
     */
    public function testTheRouteResolvesToItsControllerWithoutLocale(
        string $path,
        string $name,
        string $controller,
    ): void {
        self::bootKernel();
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $match = $router->match($path);

        self::assertSame($name, $match['_route']);
        self::assertSame($controller, $match['_controller']);
        self::assertArrayNotHasKey('_locale', $match);
        self::assertSame(['GET'], $router->getRouteCollection()->get($name)?->getMethods());
    }

    /**
     * @dataProvider routesProvider
     */
    public function testTheRouteIsServedByTheAnonymousShopApiFirewall(string $path): void
    {
        self::bootKernel();
        $request = Request::create($path);
        $firewallMap = self::getContainer()->get('security.firewall.map');
        self::assertInstanceOf(FirewallMap::class, $firewallMap);
        $accessMap = self::getContainer()->get('security.access_map');
        self::assertInstanceOf(AccessMapInterface::class, $accessMap);

        self::assertSame('api_shop', $firewallMap->getFirewallConfig($request)?->getName());
        self::assertTrue($firewallMap->getFirewallConfig($request)->isStateless());
        self::assertSame(['PUBLIC_ACCESS'], $accessMap->getPatterns($request)[0]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function routesProvider(): iterable
    {
        yield 'Oney eligibility' => [
            '/api/v2/shop/orders/tok_123/payplug/oney/eligibility',
            'payplug_sylius_shop_api_oney_eligibility',
            OneyEligibilityController::class,
        ];
        yield 'Oney simulation' => [
            '/api/v2/shop/orders/tok_123/payplug/oney/simulation',
            'payplug_sylius_shop_api_oney_simulation',
            OneySimulationController::class,
        ];
        yield 'Scalapay configuration' => [
            '/api/v2/shop/payplug/scalapay/configuration',
            'payplug_sylius_shop_api_scalapay_configuration',
            ScalapayConfigurationController::class,
        ];
    }

    public function testTheControllersAreRegisteredServices(): void
    {
        self::bootKernel();

        foreach ([OneyEligibilityController::class, OneySimulationController::class, ScalapayConfigurationController::class] as $controller) {
            self::assertInstanceOf($controller, self::getContainer()->get($controller));
        }
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }
}
