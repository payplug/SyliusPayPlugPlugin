<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentProcessing;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidHostedFieldsSubmissionException;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureDataFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCardDetails;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPayloadReader;
use PHPUnit\Framework\TestCase;

final class HostedFieldsPayloadReaderTest extends TestCase
{
    private const TOKEN = 'hf_secret_123';

    private const MINIMAL = ['hostedfields_token' => self::TOKEN, 'hostedfields_card_holder_name' => 'John Doe'];

    private HostedFieldsPayloadReader $reader;

    protected function setUp(): void
    {
        $this->reader = new HostedFieldsPayloadReader(new HostedFieldsCaptureDataFactory());
    }

    public function testHasCardFields(): void
    {
        self::assertTrue($this->reader->hasCardFields(['return_url' => 'https://front.test/', 'hostedfields_token' => '']));
        self::assertTrue($this->reader->hasCardFields(['hostedfields_foo' => null]));
        self::assertFalse($this->reader->hasCardFields(['return_url' => 'https://front.test/', 'hosted' => 1]));
        self::assertFalse($this->reader->hasCardFields(['hostedfields_token']));
        self::assertFalse($this->reader->hasCardFields([]));
        self::assertFalse($this->reader->hasCardFields(null));
        self::assertFalse($this->reader->hasCardFields('hostedfields_token'));
    }

    public function testWithoutCardFields_keepsTheOtherKeys(): void
    {
        self::assertSame(
            ['return_url' => 'https://front.test/', 0 => 'x'],
            $this->reader->withoutCardFields(['return_url' => 'https://front.test/', 'hostedfields_token' => 'a', 'hostedfields_foo' => 1, 0 => 'x']),
        );
    }

    public function testRead_withAFullPayload_returnsTheCaptureData(): void
    {
        self::assertEquals(
            new HostedFieldsCaptureData(self::TOKEN, 'VISA', true, new HostedFieldsCardDetails('4242', 12, 2030, 'FR'), 'John Doe'),
            $this->reader->read([
                ...self::MINIMAL,
                'return_url' => 'https://front.test/',
                'hostedfields_selected_brand' => 'visa',
                'hostedfields_save_card' => true,
                'hostedfields_last4' => '4242',
                'hostedfields_exp_month' => 12,
                'hostedfields_exp_year' => '2030',
                'hostedfields_country' => 'FR',
            ]),
        );
    }

    public function testRead_withOnlyATokenAndAName_returnsNoBrandAndNoCardDetail(): void
    {
        self::assertEquals(
            new HostedFieldsCaptureData(self::TOKEN, '', false, new HostedFieldsCardDetails('', null, null, ''), 'John Doe', true),
            $this->reader->read(self::MINIMAL),
        );
    }

    public function testRead_withTheUnknownBrandOfTheSdk_returnsNoBrand(): void
    {
        self::assertSame('', $this->reader->read([...self::MINIMAL, 'hostedfields_selected_brand' => 'unknown'])->selectedBrand);
    }

    /** @dataProvider provideSaveCardValues */
    public function testRead_withASaveCardValue(bool|string $value, bool $expected): void
    {
        self::assertSame($expected, $this->reader->read([...self::MINIMAL, 'hostedfields_save_card' => $value])->saveCard);
    }

    /** @return iterable<string, array{0: bool|string, 1: bool}> */
    public static function provideSaveCardValues(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield '"true"' => ['true', true];
        yield '"false"' => ['false', false];
    }

    /**
     * @dataProvider provideInvalidPayloads
     *
     * @param array<string, mixed> $payload
     */
    public function testRead_withAnInvalidPayload_namesTheFieldAndNeverTheToken(array $payload, string $field): void
    {
        try {
            $this->reader->read($payload);
            self::fail('The payload must be refused.');
        } catch (InvalidHostedFieldsSubmissionException $e) {
            self::assertSame($field, $e->field);
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
        }
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function provideInvalidPayloads(): iterable
    {
        yield 'missing token' => [['hostedfields_card_holder_name' => 'John Doe'], 'hostedfields_token'];

        $invalidValues = [
            'hostedfields_token' => ['', '   ', null, 123, true, [self::TOKEN], ['a' => self::TOKEN]],
            'hostedfields_selected_brand' => ['AMEX', null, 1, ['VISA']],
            'hostedfields_card_holder_name' => ['', 'abcd', "John\x07Doe", null, 12345, ['John Doe']],
            'hostedfields_last4' => [4242, null, ['4242']],
            'hostedfields_exp_month' => ['abc', '1.5', 1.5, -1, '-1', true, null, [], '99999999999999999999'],
            'hostedfields_exp_year' => ['20 30', null, false],
            'hostedfields_country' => [33, null, ['FR']],
            'hostedfields_save_card' => ['yes', '', 1, 0, null, []],
            'hostedfields_foo' => ['bar', null],
            'hostedfields_TOKEN' => [self::TOKEN],
        ];
        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                yield $field . ' ' . \json_encode($value) => [[...self::MINIMAL, $field => $value], $field];
            }
        }
    }
}
