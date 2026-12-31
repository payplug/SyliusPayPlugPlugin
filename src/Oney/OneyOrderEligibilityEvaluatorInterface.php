<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Oney;

use Payplug\Exception\PayplugException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use Sylius\Component\Core\Model\OrderInterface;

interface OneyOrderEligibilityEvaluatorInterface
{
    /**
     * @throws GatewayConfigurationException|GatewayAccountUnavailableException|PayplugException when the PayPlug account cannot be read
     */
    public function evaluate(OrderInterface $order): OneyEligibility;
}
