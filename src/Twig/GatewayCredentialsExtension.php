<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Twig;

use PayPlug\SyliusPayPlugPlugin\Gateway\GatewayCredentials;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class GatewayCredentialsExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('payplug_is_connected', $this->isConnected(...)),
        ];
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public function isConnected(array $config): bool
    {
        return GatewayCredentials::isConnected($config);
    }
}
