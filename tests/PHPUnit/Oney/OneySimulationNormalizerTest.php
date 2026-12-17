<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Oney;

use PayPlug\SyliusPayPlugPlugin\Oney\OneySimulationNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

/**
 * The fixtures follow the payload shape the plugin already reads (popin template, Behat stub):
 * no sandbox capture of a real Oney simulation was available.
 */
final class OneySimulationNormalizerTest extends TestCase
{
    private RecordingLogger $logger;

    private OneySimulationNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->normalizer = new OneySimulationNormalizer($this->logger);
    }

    public function testEveryDocumentedFieldIsCopied(): void
    {
        self::assertSame(
            [
                'currency' => 'EUR',
                'currentTotal' => 45845,
                'minAmount' => 10000,
                'maxAmount' => 300000,
                'choices' => [
                    [
                        'code' => 'oney_x3_with_fees',
                        'downPaymentAmount' => 15739,
                        'installments' => [
                            ['amount' => 15281, 'date' => '2020-11-26T01:00:00.000000Z'],
                            ['amount' => 15283, 'date' => '2020-12-26T01:00:00.000000Z'],
                        ],
                        'count' => 3,
                        'totalCost' => 458,
                        'effectiveAnnualPercentageRate' => 20.0,
                    ],
                    [
                        'code' => 'oney_x4_with_fees',
                        'downPaymentAmount' => 11919,
                        'installments' => [
                            ['amount' => 11461, 'date' => '2020-11-26T01:00:00.000000Z'],
                            ['amount' => 11461, 'date' => '2020-12-26T01:00:00.000000Z'],
                            ['amount' => 11462, 'date' => '2021-01-26T01:00:00.000000Z'],
                        ],
                        'count' => 4,
                        'totalCost' => 458,
                        'effectiveAnnualPercentageRate' => 20.0,
                    ],
                ],
            ],
            $this->normalizer->normalize(self::payload(), 'EUR'),
        );
    }

    public function testUnknownFieldsAreDropped(): void
    {
        $payload = self::payload();
        $payload['secret_field'] = 'SENTINEL_UNKNOWN';
        $payload['x3_with_fees']['merchant_reference'] = 'SENTINEL_CHOICE';
        $payload['x3_with_fees']['installments'][0]['customer'] = 'SENTINEL_INSTALLMENT';
        $payload['x12_with_fees'] = $payload['x3_with_fees'];

        $json = json_encode($this->normalizer->normalize($payload, 'EUR'), \JSON_THROW_ON_ERROR);

        self::assertStringNotContainsString('SENTINEL', $json);
        self::assertStringNotContainsString('x12', $json);
    }

    public function testChoicesWithoutFeesAreKept(): void
    {
        $payload = self::payload();
        $payload['x3_without_fees'] = $payload['x3_with_fees'];
        unset($payload['x3_with_fees'], $payload['x4_with_fees']);

        $simulation = $this->normalizer->normalize($payload, 'EUR');

        self::assertNotNull($simulation);
        self::assertSame(['oney_x3_without_fees'], array_column($simulation['choices'], 'code'));
    }

    public function testAnInstallmentWithoutDateKeepsItsAmount(): void
    {
        $payload = self::payload();
        unset($payload['x3_with_fees']['installments'][0]['date']);

        $simulation = $this->normalizer->normalize($payload, 'EUR');

        self::assertNotNull($simulation);
        self::assertSame(['amount' => 15281], $simulation['choices'][0]['installments'][0]);
    }

    /**
     * @dataProvider malformedChoicesProvider
     */
    public function testAMalformedChoiceIsLeftOut(callable $break): void
    {
        $payload = self::payload();
        $payload['x3_with_fees'] = $break($payload['x3_with_fees']);

        $simulation = $this->normalizer->normalize($payload, 'EUR');

        self::assertNotNull($simulation);
        self::assertSame(['oney_x4_with_fees'], array_column($simulation['choices'], 'code'));
        self::assertSame(
            [['level' => 'warning', 'message' => 'PayPlug Oney simulation choice dropped', 'context' => ['choice' => 'oney_x3_with_fees']]],
            $this->logger->records,
        );
    }

    /**
     * @return iterable<string, array{callable}>
     */
    public static function malformedChoicesProvider(): iterable
    {
        yield 'not an array' => [static fn (): string => 'unavailable'];
        yield 'no installments' => [static fn (array $choice): array => array_diff_key($choice, ['installments' => true])];
        yield 'empty installments' => [static fn (array $choice): array => ['installments' => []] + $choice];
        yield 'installment without amount' => [static fn (array $choice): array => ['installments' => [['date' => '2020-11-26']]] + $choice];
        yield 'non-numeric down payment' => [static fn (array $choice): array => ['down_payment_amount' => 'a lot'] + $choice];
        yield 'missing total cost' => [static fn (array $choice): array => array_diff_key($choice, ['total_cost' => true])];
        yield 'non-numeric rate' => [static fn (array $choice): array => ['effective_annual_percentage_rate' => 'unknown'] + $choice];
    }

    /**
     * @dataProvider missingRatesProvider
     */
    public function testAChoiceWithoutFeesMayHaveNoRate(callable $removeRate): void
    {
        $payload = self::payload();
        $payload['x3_without_fees'] = $removeRate($payload['x3_with_fees']);
        unset($payload['x3_with_fees'], $payload['x4_with_fees']);

        $simulation = $this->normalizer->normalize($payload, 'EUR');

        self::assertNotNull($simulation);
        self::assertSame('oney_x3_without_fees', $simulation['choices'][0]['code']);
        self::assertNull($simulation['choices'][0]['effectiveAnnualPercentageRate']);
        self::assertSame([], $this->logger->records);
    }

    /**
     * @return iterable<string, array{callable}>
     */
    public static function missingRatesProvider(): iterable
    {
        yield 'null rate' => [static fn (array $choice): array => ['effective_annual_percentage_rate' => null] + $choice];
        yield 'missing rate' => [static fn (array $choice): array => array_diff_key($choice, ['effective_annual_percentage_rate' => true])];
    }

    public function testAChoiceAbsentFromThePayloadIsNotLogged(): void
    {
        $this->normalizer->normalize(self::payload(), 'EUR');

        self::assertSame([], $this->logger->records);
    }

    public function testNumericStringsAreCast(): void
    {
        $payload = self::payload();
        $payload['current_total'] = '45845';
        $payload['x3_with_fees']['effective_annual_percentage_rate'] = '19.5';
        $payload['x3_with_fees']['installments'][0]['amount'] = '15281';

        $simulation = $this->normalizer->normalize($payload, 'EUR');

        self::assertNotNull($simulation);
        self::assertSame(45845, $simulation['currentTotal']);
        self::assertSame(19.5, $simulation['choices'][0]['effectiveAnnualPercentageRate']);
        self::assertSame(15281, $simulation['choices'][0]['installments'][0]['amount']);
    }

    public function testMissingBoundsAreNull(): void
    {
        $payload = self::payload();
        unset($payload['min_amount'], $payload['max_amount']);

        $simulation = $this->normalizer->normalize($payload, 'EUR');

        self::assertNotNull($simulation);
        self::assertNull($simulation['minAmount']);
        self::assertNull($simulation['maxAmount']);
    }

    public function testAnEmptyPayloadIsUnavailableAndLogged(): void
    {
        self::assertNull($this->normalizer->normalize([], 'EUR'));
        self::assertSame(
            [['level' => 'warning', 'message' => 'PayPlug Oney simulation has no usable choice', 'context' => []]],
            $this->logger->records,
        );
    }

    public function testAPayloadWithoutUsableChoiceIsUnavailableAndLogged(): void
    {
        $payload = self::payload();
        $payload['x3_with_fees']['total_cost'] = 'SENTINEL_AMOUNT';
        unset($payload['x4_with_fees']);

        self::assertNull($this->normalizer->normalize($payload, 'EUR'));
        self::assertSame(
            [
                ['level' => 'warning', 'message' => 'PayPlug Oney simulation choice dropped', 'context' => ['choice' => 'oney_x3_with_fees']],
                ['level' => 'warning', 'message' => 'PayPlug Oney simulation has no usable choice', 'context' => []],
            ],
            $this->logger->records,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(): array
    {
        return [
            'current_total' => 45845,
            'min_amount' => 10000,
            'max_amount' => 300000,
            'x3_with_fees' => [
                'installments' => [
                    ['date' => '2020-11-26T01:00:00.000000Z', 'amount' => 15281],
                    ['date' => '2020-12-26T01:00:00.000000Z', 'amount' => 15283],
                ],
                'total_cost' => 458,
                'nominal_annual_percentage_rate' => 15.0,
                'effective_annual_percentage_rate' => 20.0,
                'down_payment_amount' => 15739,
            ],
            'x4_with_fees' => [
                'installments' => [
                    ['date' => '2020-11-26T01:00:00.000000Z', 'amount' => 11461],
                    ['date' => '2020-12-26T01:00:00.000000Z', 'amount' => 11461],
                    ['date' => '2021-01-26T01:00:00.000000Z', 'amount' => 11462],
                ],
                'total_cost' => 458,
                'nominal_annual_percentage_rate' => 15.0,
                'effective_annual_percentage_rate' => 20,
                'down_payment_amount' => 11919,
            ],
        ];
    }
}
