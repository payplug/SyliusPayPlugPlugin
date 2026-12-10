<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Resolver;

use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PHPUnit\Framework\TestCase;

final class PaymentReferencesResolverTest extends TestCase
{
    private PaymentReferencesResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new PaymentReferencesResolver();
    }

    public function testFromDetails_withALegacyPayment_returnsItsPaymentId(): void
    {
        self::assertSame(['pay_abc'], $this->resolver->fromDetails(['payment_id' => 'pay_abc', 'status' => 'created']));
    }

    public function testFromDetails_withAHostedFieldsPayment_returnsItsPaymentAndOperationIds(): void
    {
        self::assertSame(['pay_h', 'op_1'], $this->resolver->fromDetails([
            'hosted_fields_payment_id' => 'pay_h',
            'hosted_fields_operation_id' => 'op_1',
        ]));
    }

    public function testFromDetails_returnsRefundCaptureAndCancellationOperationIds(): void
    {
        $references = $this->resolver->fromDetails([
            'hosted_fields_payment_id' => 'pay_h',
            'refunds' => [
                ['id' => 'ref_1', 'internal_id' => null, 'amount' => 100],
                ['id' => null, 'internal_id' => 3, 'amount' => 50],
            ],
            AuthorizationDetails::CAPTURES => [['id' => 'cap_1', 'amount' => 100]],
            AuthorizationDetails::CANCELLATIONS => [['id' => 'can_1', 'amount' => 100, 'failed' => true]],
        ]);

        self::assertSame(['pay_h', 'ref_1', 'cap_1', 'can_1'], $references);
    }

    /**
     * NullHostedFieldsPaymentProcessor stores the Sylius payment's own integer id under payment_id:
     * it is not a PayPlug id and must never become a reference.
     */
    public function testFromDetails_ignoresNonStringAndEmptyIds(): void
    {
        self::assertSame([], $this->resolver->fromDetails(['payment_id' => 12]));
        self::assertSame([], $this->resolver->fromDetails(['payment_id' => '', 'hosted_fields_operation_id' => null]));
    }

    public function testFromDetails_deduplicatesIds(): void
    {
        self::assertSame(['pay_1'], $this->resolver->fromDetails([
            'payment_id' => 'pay_1',
            'hosted_fields_payment_id' => 'pay_1',
            'refunds' => [['id' => 'pay_1']],
        ]));
    }

    public function testFromDetails_ignoresTokensAndRawResponses(): void
    {
        self::assertSame([], $this->resolver->fromDetails([
            'hosted_fields_token' => 'tok_secret',
            'payplug_response' => ['id' => 'pay_from_response'],
            'redirect_url' => 'https://example.com/pay_1',
        ]));
    }

    public function testFromDetails_withMalformedOperationLists_returnsNothingWithoutFailing(): void
    {
        self::assertSame([], $this->resolver->fromDetails([
            'refunds' => 'oops',
            AuthorizationDetails::CAPTURES => [null, 'x', ['id' => 42], ['amount' => 100]],
            AuthorizationDetails::CANCELLATIONS => null,
        ]));
    }

    public function testFromDetails_withEmptyDetails_returnsNothing(): void
    {
        self::assertSame([], $this->resolver->fromDetails([]));
    }
}
