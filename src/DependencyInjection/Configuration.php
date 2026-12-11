<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('pay_plug_sylius_pay_plug');

        $treeBuilder->getRootNode()
            ->children()
                ->arrayNode('headless')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('allowed_return_urls')
                            ->info('Per channel code, the front URLs a payment request may send the shopper back to: same scheme, host and port, and a path under the base one.')
                            ->example(['WEB_FR' => ['https://shop.example.fr/checkout/return']])
                            ->useAttributeAsKey('channel_code')
                            ->normalizeKeys(false)
                            ->arrayPrototype()
                                ->scalarPrototype()
                                    ->validate()
                                        ->ifTrue(static fn (mixed $value): bool => !\is_string($value))
                                        ->thenInvalid('An allowed return URL must be a string, got %s.')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $treeBuilder;
    }
}
