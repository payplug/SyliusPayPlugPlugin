<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Oney;

use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;

final class OneyEligibility
{
    /**
     * @param list<array<string, mixed>>                                $reasons each with a `code` from {@see OneyIneligibilityReason}
     * @param array{currency: string, minAmount: int, maxAmount: int}|null $limits  amounts in minor units
     */
    public function __construct(
        public readonly array $reasons,
        public readonly ?array $limits,
        public readonly int $maxItems = OneyGatewayFactory::MAX_ITEMS,
    ) {
    }

    public function isEligible(): bool
    {
        return [] === $this->reasons;
    }

    /**
     * @return array{eligible: bool, reasons: list<array<string, mixed>>, limits: array{currency: string, minAmount: int, maxAmount: int}|null, maxItems: int}
     */
    public function toArray(): array
    {
        return [
            'eligible' => $this->isEligible(),
            'reasons' => $this->reasons,
            'limits' => $this->limits,
            'maxItems' => $this->maxItems,
        ];
    }
}
