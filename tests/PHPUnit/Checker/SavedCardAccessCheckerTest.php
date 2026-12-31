<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Checker;

use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidPaymentRequestPayloadException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;

final class SavedCardAccessCheckerTest extends TestCase
{
    private RepositoryInterface&MockObject $payplugCardRepository;

    private PayplugFeatureChecker&MockObject $featureChecker;

    private SavedCardAccessChecker $checker;

    private CustomerInterface $customer;

    private PaymentMethodInterface $method;

    private Card $card;

    private bool $oneClickEnabled = true;

    protected function setUp(): void
    {
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);
        $this->featureChecker = $this->createMock(PayplugFeatureChecker::class);
        $this->featureChecker->method('isOneClickEnabled')->willReturnCallback(fn (): bool => $this->oneClickEnabled);
        $this->checker = new SavedCardAccessChecker($this->payplugCardRepository, $this->featureChecker);
        $this->customer = $this->createMock(CustomerInterface::class);
        $this->method = $this->createMock(PaymentMethodInterface::class);
        $this->card = (new Card())->setCustomer($this->customer)->setPaymentMethod($this->method);
    }

    public function testTheCustomersOwnCardOnTheSameMethodIsUsable(): void
    {
        self::assertTrue($this->checker->isUsable($this->card, $this->customer, $this->method));
        $this->checker->assertUsable($this->card, $this->customer, $this->method);
    }

    public function testACardOfAnotherCustomerIsNotAvailable(): void
    {
        $anotherCustomer = $this->createMock(CustomerInterface::class);

        self::assertFalse($this->checker->isUsable($this->card, $anotherCustomer, $this->method));
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->checker->assertUsable($this->card, $anotherCustomer, $this->method);
    }

    public function testACardOfAnotherPaymentMethodIsNotAvailable(): void
    {
        $anotherMethod = $this->createMock(PaymentMethodInterface::class);

        self::assertFalse($this->checker->isUsable($this->card, $this->customer, $anotherMethod));
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->checker->assertUsable($this->card, $this->customer, $anotherMethod);
    }

    public function testWithoutCustomerACardRequiresOne(): void
    {
        self::assertFalse($this->checker->isUsable($this->card, null, $this->method));
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER);

        $this->checker->assertUsable($this->card, null, $this->method);
    }

    public function testTheCustomersOwnCardIsNotAvailableWhenOneClickIsDisabledOnTheMethod(): void
    {
        $this->oneClickEnabled = false;
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->checker->assertUsable($this->card, $this->customer, $this->method);
    }

    public function testGetUsableCardReturnsTheOwnedCard(): void
    {
        $this->payplugCardRepository->method('find')->with(5)->willReturn($this->card);

        self::assertSame($this->card, $this->checker->getUsableCard('5', $this->customer, $this->method));
    }

    public function testGetUsableCardRefusesAnUnknownIdWithTheSameCodeAsAForeignCard(): void
    {
        $this->payplugCardRepository->method('find')->with(5)->willReturn(null);
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->checker->getUsableCard('5', $this->customer, $this->method);
    }

    public function testGetUsableCardWithoutCustomerNeverLooksTheCardUp(): void
    {
        $this->payplugCardRepository->expects(self::never())->method('find');
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_REQUIRES_CUSTOMER);

        $this->checker->getUsableCard('5', null, $this->method);
    }

    public function testGetUsableCardIsRefusedWhenOneClickIsDisabledOnTheMethod(): void
    {
        $this->oneClickEnabled = false;
        $this->payplugCardRepository->expects(self::never())->method('find');
        $this->expectViolation(InvalidPaymentRequestPayloadException::CARD_NOT_AVAILABLE);

        $this->checker->getUsableCard('5', $this->customer, $this->method);
    }

    /**
     * @dataProvider idsThatCannotExist
     */
    public function testFindCardNeverQueriesAnIdTheCardTableCannotHold(mixed $cardId): void
    {
        $this->payplugCardRepository->expects(self::never())->method('find');

        self::assertNull($this->checker->findCard($cardId));
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function idsThatCannotExist(): iterable
    {
        yield 'above int4' => ['2147483648'];
        yield '20 digits' => [str_repeat('9', 20)];
        yield 'zero' => ['0'];
        yield 'leading zero' => ['07'];
        yield 'letters' => ['abc'];
        yield 'new card sentinel' => ['other'];
        yield 'null' => [null];
        yield 'negative integer' => [-3];
    }

    public function testFindCardAcceptsAStringOrAnIntegerId(): void
    {
        $this->payplugCardRepository->expects(self::exactly(2))->method('find')->with(2147483647)->willReturn($this->card);

        self::assertSame($this->card, $this->checker->findCard('2147483647'));
        self::assertSame($this->card, $this->checker->findCard(2147483647));
    }

    public function testThePayingCustomerOfAGuestOrderIsNobody(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($this->customer);
        $order->method('isCreatedByGuest')->willReturn(true);

        self::assertNull(SavedCardAccessChecker::payingCustomer($order));
    }

    public function testThePayingCustomerOfAnAuthenticatedOrderIsItsCustomer(): void
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getCustomer')->willReturn($this->customer);
        $order->method('isCreatedByGuest')->willReturn(false);

        self::assertSame($this->customer, SavedCardAccessChecker::payingCustomer($order));
        self::assertNull(SavedCardAccessChecker::payingCustomer(null));
    }

    private function expectViolation(string $code): void
    {
        $this->expectException(InvalidPaymentRequestPayloadException::class);
        $this->expectExceptionMessage($code);
    }
}
