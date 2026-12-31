<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Oney;

use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use Psr\Log\LoggerInterface;

/**
 * Builds the Shop API simulation from the data of {@see \PayPlug\SyliusPayPlugPlugin\Provider\OneySimulation\OneySimulationDataProviderInterface},
 * copying only the documented fields. Amounts are in minor units.
 */
final class OneySimulationNormalizer
{
    private const CHOICES = [...OneyGatewayFactory::ONEY_WITH_FEES_CHOICES, ...OneyGatewayFactory::ONEY_WITHOUT_FEES_CHOICES];

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array{currency: string, currentTotal: int|null, minAmount: int|null, maxAmount: int|null, choices: non-empty-list<array<string, mixed>>}|null
     *         null when the payload holds no usable choice
     */
    public function normalize(array $payload, string $currencyCode): ?array
    {
        $choices = [];
        foreach (self::CHOICES as $choice) {
            if (!isset($payload[$choice])) {
                continue;
            }

            $normalized = $this->choice($choice, $payload[$choice]);
            if (null === $normalized) {
                $this->logger->warning('PayPlug Oney simulation choice dropped', ['choice' => 'oney_' . $choice]);

                continue;
            }
            $choices[] = $normalized;
        }

        if ([] === $choices) {
            $this->logger->warning('PayPlug Oney simulation has no usable choice');

            return null;
        }

        return [
            'currency' => $currencyCode,
            'currentTotal' => self::integer($payload['current_total'] ?? null),
            'minAmount' => self::integer($payload['min_amount'] ?? null),
            'maxAmount' => self::integer($payload['max_amount'] ?? null),
            'choices' => $choices,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function choice(string $code, mixed $simulation): ?array
    {
        if (!\is_array($simulation)) {
            return null;
        }

        $installments = $this->installments($simulation['installments'] ?? null);
        $downPaymentAmount = self::integer($simulation['down_payment_amount'] ?? null);
        $totalCost = self::integer($simulation['total_cost'] ?? null);
        $rate = $simulation['effective_annual_percentage_rate'] ?? null;

        if (null === $installments || null === $downPaymentAmount || null === $totalCost || (null !== $rate && !is_numeric($rate))) {
            return null;
        }

        return [
            'code' => 'oney_' . $code,
            'downPaymentAmount' => $downPaymentAmount,
            'installments' => $installments,
            'count' => \count($installments) + 1,
            'totalCost' => $totalCost,
            'effectiveAnnualPercentageRate' => null === $rate ? null : (float) $rate,
        ];
    }

    /**
     * @return non-empty-list<array{amount: int, date?: string}>|null
     */
    private function installments(mixed $installments): ?array
    {
        if (!\is_array($installments) || [] === $installments) {
            return null;
        }

        $normalized = [];
        foreach ($installments as $installment) {
            $amount = \is_array($installment) ? self::integer($installment['amount'] ?? null) : null;
            if (null === $amount) {
                return null;
            }
            $date = \is_array($installment) ? ($installment['date'] ?? null) : null;
            $normalized[] = \is_string($date) ? ['amount' => $amount, 'date' => $date] : ['amount' => $amount];
        }

        return $normalized;
    }

    private static function integer(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
