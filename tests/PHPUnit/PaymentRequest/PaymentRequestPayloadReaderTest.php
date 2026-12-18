<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentRequest;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayload;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;

final class PaymentRequestPayloadReaderTest extends TestCase
{
    private const FACTORIES = [
        'payplug',
        'payplug_oney',
        'payplug_bancontact',
        'payplug_american_express',
        'payplug_apple_pay',
        'payplug_scalapay',
        'payplug_wero',
    ];

    private PaymentRequestPayloadReader $reader;

    protected function setUp(): void
    {
        $this->reader = new PaymentRequestPayloadReader();
    }

    /**
     * @dataProvider emptyPayloads
     */
    public function testAnEmptyPayloadReadsAsNoChoice(mixed $payload, ?string $factoryName): void
    {
        self::assertTrue($this->reader->read($payload, $factoryName)->isEmpty());
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string|null}>
     */
    public static function emptyPayloads(): iterable
    {
        foreach ([...self::FACTORIES, null] as $factoryName) {
            yield 'null for ' . ($factoryName ?? 'no factory') => [null, $factoryName];
            yield '{} for ' . ($factoryName ?? 'no factory') => [[], $factoryName];
        }
    }

    /**
     * @dataProvider payloadsOfTheWrongType
     */
    public function testAPayloadThatIsNotAnObjectIsRejected(mixed $payload): void
    {
        $this->assertRejected($payload, 'payplug', [['code' => 'payload.invalid_type', 'path' => 'payload']]);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function payloadsOfTheWrongType(): iterable
    {
        yield 'JSON string' => ['{"payplug_card_choice":"1"}'];
        yield 'empty string' => [''];
        yield 'integer' => [5];
        yield 'boolean' => [true];
        yield 'list' => [['a', 'b']];
        yield 'object' => [new \stdClass()];
    }

    /**
     * @dataProvider unknownKeys
     */
    public function testAKeyOutsideTheMethodSchemaIsRejected(array $payload, string $factoryName, string $key): void
    {
        $this->assertRejected($payload, $factoryName, [['code' => 'payload.unknown_key', 'path' => 'payload.' . $key]]);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function unknownKeys(): iterable
    {
        yield 'unknown key on payplug' => [['foo' => 'x'], 'payplug', 'foo'];
        yield 'oney key on payplug' => [['oney_payment_choice' => 'oney_x4_with_fees'], 'payplug', 'oney_payment_choice'];
        yield 'card key on oney' => [['payplug_card_choice' => '1'], 'payplug_oney', 'payplug_card_choice'];
        yield 'card key on bancontact' => [['payplug_card_choice' => '1'], 'payplug_bancontact', 'payplug_card_choice'];
        yield 'any key on wero' => [['foo' => 'x'], 'payplug_wero', 'foo'];
        yield 'key smuggled toward the PayPlug body' => [['initiator' => 'MERCHANT'], 'payplug', 'initiator'];
        yield 'any key without factory' => [['payplug_card_choice' => '1'], 'offline', 'payplug_card_choice'];
        yield 'integrated payment marker on oney' => [['integrated_payment' => true], 'payplug_oney', 'integrated_payment'];
        yield 'card field on payplug' => [['hostedfields_token' => 'hf_1'], 'payplug', 'hostedfields_token'];
    }

    public function testTheIntegratedPaymentMarkerIsAcceptedOnThePayplugMethod(): void
    {
        self::assertEquals(
            new PaymentRequestPayload(payplugCardChoice: '7', integratedPayment: true),
            $this->reader->read(['integrated_payment' => true, 'payplug_card_choice' => '7', 'return_url' => 'https://front.example/return'], 'payplug'),
        );
    }

    public function testTheIntegratedPaymentMarkerIsOnlyOfferedInTheIntegratedPaymentMode(): void
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName('payplug');
        $gatewayConfig->setConfig(['integratedPayment' => true]);
        $marker = new PaymentRequestPayload(integratedPayment: true);

        $this->reader->assertIntegratedPaymentOffered($marker, $gatewayConfig);
        $this->reader->assertIntegratedPaymentOffered(PaymentRequestPayload::empty(), null);

        $gatewayConfig->setConfig(['hostedFields' => true]);

        try {
            $this->reader->assertIntegratedPaymentOffered($marker, $gatewayConfig);
            self::fail('The marker was accepted.');
        } catch (InvalidPaymentRequestPayloadException $exception) {
            self::assertSame([['code' => 'payload.invalid_value', 'path' => 'payload.integrated_payment']], $exception->getViolations());
        }
    }

    /**
     * @dataProvider invalidIntegratedPaymentMarkers
     */
    public function testAnIntegratedPaymentMarkerOtherThanTrueIsRejected(mixed $value): void
    {
        $this->assertRejected(['integrated_payment' => $value], 'payplug', [['code' => 'payload.invalid_value', 'path' => 'payload.integrated_payment']]);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function invalidIntegratedPaymentMarkers(): iterable
    {
        yield 'false' => [false];
        yield 'string' => ['true'];
        yield 'integer' => [1];
        yield 'null' => [null];
    }

    /**
     * @dataProvider invalidCardChoices
     */
    public function testAnInvalidCardChoiceIsRejected(mixed $value, string $code): void
    {
        $this->assertRejected(['payplug_card_choice' => $value], 'payplug', [['code' => $code, 'path' => 'payload.payplug_card_choice']]);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function invalidCardChoices(): iterable
    {
        yield 'integer id' => [1, 'payload.invalid_value'];
        yield 'null' => [null, 'payload.invalid_value'];
        yield 'array' => [['1'], 'payload.invalid_value'];
        yield 'letters' => ['abc', 'payload.invalid_value'];
        yield 'injection' => ['1 OR 1=1', 'payload.invalid_value'];
        yield 'empty string' => ['', 'payload.invalid_value'];
        yield 'zero' => ['0', 'payload.invalid_value'];
        yield 'negative' => ['-1', 'payload.invalid_value'];
        yield 'trailing newline' => ["1\n", 'payload.invalid_value'];
        yield 'other in upper case' => ['OTHER', 'payload.invalid_value'];
        yield '21 digits' => [str_repeat('1', 21), 'payload.too_long'];
    }

    /**
     * @dataProvider validCardChoices
     */
    public function testAValidCardChoiceIsRead(string $value): void
    {
        self::assertSame($value, $this->reader->read(['payplug_card_choice' => $value], 'payplug')->payplugCardChoice);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validCardChoices(): iterable
    {
        yield 'one digit' => ['1'];
        yield 'two digits' => ['42'];
        yield '20 digits' => [str_repeat('9', 20)];
        yield 'new card' => ['other'];
    }

    /**
     * @dataProvider invalidOneyChoices
     */
    public function testAnInvalidOneyChoiceIsRejected(mixed $value, string $code): void
    {
        $this->assertRejected(['oney_payment_choice' => $value], 'payplug_oney', [['code' => $code, 'path' => 'payload.oney_payment_choice']]);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function invalidOneyChoices(): iterable
    {
        yield 'unknown choice' => ['oney_x5', 'payload.invalid_value'];
        yield 'short choice name' => ['x4_with_fees', 'payload.invalid_value'];
        yield 'integer' => [4, 'payload.invalid_value'];
        yield 'null' => [null, 'payload.invalid_value'];
        yield 'too long' => [str_repeat('x', 33), 'payload.too_long'];
    }

    /**
     * @dataProvider oneyChoices
     */
    public function testEveryOneyChoiceIsRead(string $choice): void
    {
        self::assertSame($choice, $this->reader->read(['oney_payment_choice' => $choice], 'payplug_oney')->oneyPaymentChoice);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function oneyChoices(): iterable
    {
        foreach (OneyGatewayFactory::PAYMENT_CHOICES as $choice) {
            yield $choice => [$choice];
        }
    }

    /**
     * @dataProvider offeredOneyChoices
     */
    public function testAnOneyChoiceOfferedByTheGatewayFeesForIsAccepted(array $config, string $choice): void
    {
        $this->reader->assertOneyChoiceOffered(new PaymentRequestPayload(oneyPaymentChoice: $choice), $this->oneyGatewayConfig($config));

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function offeredOneyChoices(): iterable
    {
        yield 'x3 with fees, fees for client' => [['fees_for' => 'client'], 'oney_x3_with_fees'];
        yield 'x4 with fees, fees for client' => [['fees_for' => 'client'], 'oney_x4_with_fees'];
        yield 'x3 without fees, fees for merchant' => [['fees_for' => 'merchant'], 'oney_x3_without_fees'];
        yield 'x4 without fees, fees for merchant' => [['fees_for' => 'merchant'], 'oney_x4_without_fees'];
        yield 'x3 with fees, fees_for unset' => [[], 'oney_x3_with_fees'];
    }

    /**
     * @dataProvider notOfferedOneyChoices
     */
    public function testAnOneyChoiceNotOfferedByTheGatewayFeesForIsRejected(array $config, string $choice): void
    {
        try {
            $this->reader->assertOneyChoiceOffered(new PaymentRequestPayload(oneyPaymentChoice: $choice), $this->oneyGatewayConfig($config));
        } catch (InvalidPaymentRequestPayloadException $exception) {
            self::assertSame([['code' => 'payload.invalid_value', 'path' => 'payload.oney_payment_choice']], $exception->getViolations());

            return;
        }

        self::fail('The Oney choice was accepted.');
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function notOfferedOneyChoices(): iterable
    {
        yield 'x3 without fees, fees for client' => [['fees_for' => 'client'], 'oney_x3_without_fees'];
        yield 'x4 without fees, fees for client' => [['fees_for' => 'client'], 'oney_x4_without_fees'];
        yield 'x3 with fees, fees for merchant' => [['fees_for' => 'merchant'], 'oney_x3_with_fees'];
        yield 'x4 with fees, fees for merchant' => [['fees_for' => 'merchant'], 'oney_x4_with_fees'];
        yield 'x3 without fees, fees_for unset' => [[], 'oney_x3_without_fees'];
        yield 'unknown fees_for' => [['fees_for' => 'nobody'], 'oney_x3_with_fees'];
    }

    public function testNoOneyChoiceLeavesTheFeesForUnchecked(): void
    {
        $this->reader->assertOneyChoiceOffered(PaymentRequestPayload::empty(), $this->oneyGatewayConfig(['fees_for' => 'merchant']));

        $this->addToAssertionCount(1);
    }

    public function testTheFeesForIsOnlyReadOnAnOneyGateway(): void
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName('payplug');
        $gatewayConfig->setConfig(['fees_for' => 'merchant']);

        $this->reader->assertOneyChoiceOffered(new PaymentRequestPayload(oneyPaymentChoice: 'oney_x3_with_fees'), $gatewayConfig);

        $this->addToAssertionCount(1);
    }

    public function testEveryViolationIsReportedAtOnce(): void
    {
        $this->assertRejected(
            ['payplug_card_choice' => 'abc', 'foo' => 'x'],
            'payplug',
            [
                ['code' => 'payload.invalid_value', 'path' => 'payload.payplug_card_choice'],
                ['code' => 'payload.unknown_key', 'path' => 'payload.foo'],
            ],
        );
    }

    /**
     * @dataProvider frontUrlPayloads
     *
     * @param array<string, mixed> $payload
     */
    public function testTheFrontUrlsAreAcceptedOnEveryPayplugMethod(array $payload): void
    {
        foreach (self::FACTORIES as $factoryName) {
            self::assertTrue($this->reader->read($payload, $factoryName)->isEmpty(), $factoryName);
        }
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function frontUrlPayloads(): iterable
    {
        yield 'return and cancel URLs' => [['return_url' => 'https://front.example/return', 'cancel_url' => 'https://front.example/cancel']];
        yield 'return URL only' => [['return_url' => 'https://front.example/return']];
        yield 'null URLs, read as absent' => [['return_url' => null, 'cancel_url' => null]];
        yield '2048 characters' => [['return_url' => 'https://front.example/' . str_repeat('a', 2026)]];
    }

    public function testTheFrontUrlsComeWithTheChoicesOfTheMethod(): void
    {
        self::assertEquals(
            new PaymentRequestPayload(payplugCardChoice: '7'),
            $this->reader->read(['payplug_card_choice' => '7', 'return_url' => 'https://front.example/return', 'cancel_url' => 'https://front.example/cancel'], 'payplug'),
        );
        self::assertEquals(
            new PaymentRequestPayload(oneyPaymentChoice: 'oney_x3_with_fees'),
            $this->reader->read(['oney_payment_choice' => 'oney_x3_with_fees', 'return_url' => 'https://front.example/return'], 'payplug_oney'),
        );
    }

    /**
     * @dataProvider invalidFrontUrls
     */
    public function testAnInvalidFrontUrlIsRejected(string $key, mixed $value, string $code): void
    {
        $this->assertRejected([$key => $value], 'payplug_bancontact', [['code' => $code, 'path' => 'payload.' . $key]]);
    }

    /**
     * @return iterable<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function invalidFrontUrls(): iterable
    {
        yield 'integer return URL' => ['return_url', 1, 'payload.invalid_value'];
        yield 'array cancel URL' => ['cancel_url', ['https://front.example'], 'payload.invalid_value'];
        yield 'return URL of 2049 characters' => ['return_url', 'https://front.example/' . str_repeat('a', 2027), 'payload.too_long'];
    }

    public function testTheFrontUrlsAreUnknownWithoutPayplugFactory(): void
    {
        $this->assertRejected(['return_url' => 'https://front.example/return'], 'offline', [['code' => 'payload.unknown_key', 'path' => 'payload.return_url']]);
    }

    public function testAValidPayloadMapsToTheObject(): void
    {
        self::assertEquals(new PaymentRequestPayload(payplugCardChoice: '7'), $this->reader->read(['payplug_card_choice' => '7'], 'payplug'));
    }

    public function testOnlyPayplugFactoriesAreSupported(): void
    {
        foreach (self::FACTORIES as $factoryName) {
            self::assertTrue($this->reader->supports($factoryName), $factoryName);
        }
        self::assertFalse($this->reader->supports('offline'));
        self::assertFalse($this->reader->supports(null));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function oneyGatewayConfig(array $config): GatewayConfig
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(OneyGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setConfig($config);

        return $gatewayConfig;
    }

    /**
     * @param list<array{code: string, path: string}> $violations
     */
    private function assertRejected(mixed $payload, string $factoryName, array $violations): void
    {
        try {
            $this->reader->read($payload, $factoryName);
        } catch (InvalidPaymentRequestPayloadException $exception) {
            self::assertSame($violations, $exception->getViolations());

            return;
        }

        self::fail('The payload was accepted.');
    }
}
