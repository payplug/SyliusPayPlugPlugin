<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentProcessing;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidHostedFieldsSubmissionException;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureDataFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCardDetails;
use PHPUnit\Framework\TestCase;

final class HostedFieldsCaptureDataFactoryTest extends TestCase
{
    private const REQUIRED_FIELDS = [
        'hostedfields_token' => 'hf_token_abc',
        'hostedfields_selected_brand' => 'VISA',
        'hostedfields_card_holder_name' => 'John Doe',
    ];

    public function testFromFields_readsEveryField(): void
    {
        self::assertEquals(
            new HostedFieldsCaptureData('hf_token_abc', 'VISA', true, new HostedFieldsCardDetails('4242', 12, 2030, 'FR'), 'John Doe'),
            (new HostedFieldsCaptureDataFactory())->fromFields([
                ...self::REQUIRED_FIELDS,
                'hostedfields_save_card' => 'true',
                'hostedfields_last4' => '4242',
                'hostedfields_exp_month' => '12',
                'hostedfields_exp_year' => '2030',
                'hostedfields_country' => 'FR',
            ]),
        );
    }

    public function testFromFields_withoutOptionalFields_usesEmptyStringsAndNullInts(): void
    {
        self::assertEquals(
            new HostedFieldsCaptureData('hf_token_abc', 'VISA', false, new HostedFieldsCardDetails('', null, null, ''), 'John Doe'),
            (new HostedFieldsCaptureDataFactory())->fromFields(self::REQUIRED_FIELDS),
        );
    }

    public function testFromFields_withASaveCardValueOtherThanTrue_doesNotSaveTheCard(): void
    {
        $data = (new HostedFieldsCaptureDataFactory())->fromFields([...self::REQUIRED_FIELDS, 'hostedfields_save_card' => '1']);

        self::assertFalse($data->saveCard);
    }

    /**
     * @dataProvider provideInvalidFields
     *
     * @param array<string, string> $fields
     */
    public function testFromFields_withAnInvalidField_namesIt(array $fields, string $field): void
    {
        try {
            (new HostedFieldsCaptureDataFactory())->fromFields([...self::REQUIRED_FIELDS, ...$fields]);
            self::fail('The submission must be refused.');
        } catch (InvalidHostedFieldsSubmissionException $e) {
            self::assertSame($field, $e->field);
            self::assertStringNotContainsString('hf_token_abc', $e->getMessage());
        }
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string}> */
    public static function provideInvalidFields(): iterable
    {
        yield 'empty token' => [['hostedfields_token' => ''], 'hostedfields_token'];
        yield 'unknown brand' => [['hostedfields_selected_brand' => 'UNKNOWN'], 'hostedfields_selected_brand'];
        yield 'empty brand' => [['hostedfields_selected_brand' => ''], 'hostedfields_selected_brand'];
        yield 'short name' => [['hostedfields_card_holder_name' => 'abcd'], 'hostedfields_card_holder_name'];
        yield 'control character' => [['hostedfields_card_holder_name' => "John\x07Doe"], 'hostedfields_card_holder_name'];
        yield 'invalid UTF-8' => [['hostedfields_card_holder_name' => "John \xFF Doe"], 'hostedfields_card_holder_name'];
    }

    public function testFromFields_withUnknownBrandAllowed_acceptsAMissingBrand(): void
    {
        $fields = \array_diff_key(self::REQUIRED_FIELDS, ['hostedfields_selected_brand' => true]);

        self::assertSame('', (new HostedFieldsCaptureDataFactory())->fromFields($fields, true)->selectedBrand);
    }
}
