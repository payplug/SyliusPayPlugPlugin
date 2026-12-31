<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Oney;

use Doctrine\Common\Collections\ArrayCollection;
use PayPlug\SyliusPayPlugPlugin\Checker\OneyCheckerInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluator;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolverInterface;
use PayPlug\SyliusPayPlugPlugin\Validator\OneyInvalidDataRetriever;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemUnitInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;

final class OneyOrderEligibilityEvaluatorTest extends TestCase
{
    private const LIMITS = ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000];

    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private GatewayAccountResolverInterface&MockObject $accountResolver;

    private OneyCheckerInterface&MockObject $oneyChecker;

    private PaymentMethodInterface&MockObject $oneyMethod;

    private ChannelInterface&MockObject $channel;

    private OneyOrderEligibilityEvaluator $evaluator;

    protected function setUp(): void
    {
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->accountResolver = $this->createMock(GatewayAccountResolverInterface::class);
        $this->oneyChecker = $this->createMock(OneyCheckerInterface::class);
        $this->oneyMethod = $this->createMock(PaymentMethodInterface::class);
        $this->channel = $this->createMock(ChannelInterface::class);

        $this->paymentMethodRepository->method('findOneEnabledByGatewayNameAndChannel')
            ->with('payplug_oney', $this->channel)
            ->willReturn($this->oneyMethod);
        $this->oneyChecker->method('isNumberOfProductEligible')->willReturnCallback(static fn (int $count): bool => $count <= 999);

        $this->evaluator = new OneyOrderEligibilityEvaluator(
            $this->paymentMethodRepository,
            $this->accountResolver,
            $this->oneyChecker,
            new OneyInvalidDataRetriever(),
        );
    }

    public function testAnOrderMatchingEveryRuleIsEligible(): void
    {
        $this->givenAccount();

        $eligibility = $this->evaluator->evaluate($this->order());

        self::assertTrue($eligibility->isEligible());
        self::assertSame(
            ['eligible' => true, 'reasons' => [], 'limits' => self::LIMITS, 'maxItems' => 999],
            $eligibility->toArray(),
        );
    }

    public function testTheChannelWithoutAnEnabledOneyMethodIsNotEnabled(): void
    {
        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneEnabledByGatewayNameAndChannel')->willReturn(null);
        $this->accountResolver->expects(self::never())->method('oneyPermission');
        $evaluator = new OneyOrderEligibilityEvaluator($paymentMethodRepository, $this->accountResolver, $this->oneyChecker, new OneyInvalidDataRetriever());

        self::assertSame(
            ['eligible' => false, 'reasons' => [['code' => 'oney_not_enabled']], 'limits' => null, 'maxItems' => 999],
            $evaluator->evaluate($this->order())->toArray(),
        );
    }

    public function testAnOrderWithoutChannelIsNotEnabled(): void
    {
        $order = $this->order(channel: false);
        $this->accountResolver->expects(self::never())->method('oneyPermission');

        self::assertSame([['code' => 'oney_not_enabled']], $this->evaluator->evaluate($order)->reasons);
    }

    public function testAnAccountWithoutTheOneyPermissionIsNotEnabled(): void
    {
        $this->givenAccount(permission: false);
        $this->accountResolver->expects(self::never())->method('oneyLimits');

        self::assertSame([['code' => 'oney_not_enabled']], $this->evaluator->evaluate($this->order())->reasons);
    }

    /**
     * @dataProvider amountsProvider
     *
     * @param list<array<string, mixed>> $expectedReasons
     */
    public function testTheTotalIsComparedToTheAccountLimitsInclusively(int $total, array $expectedReasons): void
    {
        $this->givenAccount();

        self::assertSame($expectedReasons, $this->evaluator->evaluate($this->order(total: $total))->reasons);
    }

    /**
     * @return iterable<string, array{int, list<array<string, mixed>>}>
     */
    public static function amountsProvider(): iterable
    {
        yield 'one cent below the minimum' => [9999, [['code' => 'oney_amount_below_minimum', 'minAmount' => 10000, 'currency' => 'EUR']]];
        yield 'zero' => [0, [['code' => 'oney_amount_below_minimum', 'minAmount' => 10000, 'currency' => 'EUR']]];
        yield 'exactly the minimum' => [10000, []];
        yield 'exactly the maximum' => [300000, []];
        yield 'one cent above the maximum' => [300001, [['code' => 'oney_amount_above_maximum', 'maxAmount' => 300000, 'currency' => 'EUR']]];
    }

    public function testTheLimitsAreReadInTheOrderCurrency(): void
    {
        $this->accountResolver->method('oneyPermission')->willReturn(true);
        $this->accountResolver->method('oneyAllowedCountries')->willReturn(['FR']);
        $this->accountResolver->expects(self::once())->method('oneyLimits')->with($this->oneyMethod, 'USD')->willReturn(null);

        self::assertSame(
            [['code' => 'oney_currency_not_supported']],
            $this->evaluator->evaluate($this->order(currencyCode: 'USD'))->reasons,
        );
    }

    public function testAnOrderWithoutCurrencyIsNotSupported(): void
    {
        $this->givenAccount();
        $this->accountResolver->expects(self::never())->method('oneyLimits');

        $eligibility = $this->evaluator->evaluate($this->order(currencyCode: null));

        self::assertSame([['code' => 'oney_currency_not_supported']], $eligibility->reasons);
        self::assertNull($eligibility->limits);
    }

    public function testMoreItemUnitsThanOneyAcceptsAreRefused(): void
    {
        $this->givenAccount();

        self::assertSame([['code' => 'oney_too_many_items', 'maxItems' => 999]], $this->evaluator->evaluate($this->order(itemUnits: 1000))->reasons);
        self::assertSame([], $this->evaluator->evaluate($this->order(itemUnits: 999))->reasons);
    }

    public function testAMissingAddressIsReportedWithoutCheckingTheContactDetails(): void
    {
        $this->givenAccount();

        self::assertSame(
            [['code' => 'oney_address_missing']],
            $this->evaluator->evaluate($this->order(billingAddress: null))->reasons,
        );
        self::assertSame(
            [['code' => 'oney_address_missing']],
            $this->evaluator->evaluate($this->order(shippingAddress: null, customer: null))->reasons,
        );
    }

    /**
     * @dataProvider ineligibleCountriesProvider
     */
    public function testCountriesMustMatchAndBeAllowed(string $shippingCountry, string $billingCountry): void
    {
        $this->givenAccount();

        self::assertSame(
            [['code' => 'oney_country_not_eligible', 'allowedCountries' => ['FR']]],
            $this->evaluator->evaluate($this->order(
                shippingAddress: self::address($shippingCountry, '+33612345678'),
                billingAddress: self::address($billingCountry, '+33612345678'),
            ))->reasons,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ineligibleCountriesProvider(): iterable
    {
        yield 'shipping and billing differ' => ['FR', 'BE'];
        yield 'both outside the allowed list' => ['BE', 'BE'];
    }

    public function testAnAccountWithoutCountryListAcceptsNoCountry(): void
    {
        $this->givenAccount(allowedCountries: null);

        self::assertSame(
            [['code' => 'oney_country_not_eligible', 'allowedCountries' => []]],
            $this->evaluator->evaluate($this->order())->reasons,
        );
    }

    public function testAnAddressWithoutCountryIsNotEligible(): void
    {
        $this->givenAccount();
        $address = new Address();
        $address->setPhoneNumber('+33612345678');

        self::assertSame(
            'oney_country_not_eligible',
            $this->evaluator->evaluate($this->order(shippingAddress: $address))->reasons[0]['code'],
        );
    }

    public function testEachInvalidContactDetailIsReported(): void
    {
        $this->givenAccount();

        self::assertSame(
            [['code' => 'oney_email_invalid'], ['code' => 'oney_shipping_phone_invalid'], ['code' => 'oney_billing_phone_invalid']],
            $this->evaluator->evaluate($this->order(
                shippingAddress: self::address('FR', '0145678901'),
                billingAddress: self::address('FR', null),
                customer: self::customer('shopper+oney@example.test'),
            ))->reasons,
        );
    }

    public function testAnOrderWithoutCustomerHasNoValidEmail(): void
    {
        $this->givenAccount();

        self::assertSame([['code' => 'oney_email_invalid']], $this->evaluator->evaluate($this->order(customer: null))->reasons);
    }

    public function testEveryFailedRuleIsReported(): void
    {
        $this->givenAccount();

        self::assertSame(
            ['oney_amount_above_maximum', 'oney_too_many_items', 'oney_country_not_eligible', 'oney_billing_phone_invalid'],
            array_column($this->evaluator->evaluate($this->order(
                total: 500000,
                itemUnits: 1200,
                billingAddress: self::address('BE', null),
            ))->reasons, 'code'),
        );
    }

    public function testAnAccountFailureIsNotSwallowed(): void
    {
        $this->accountResolver->method('oneyPermission')->willThrowException(new GatewayAccountUnavailableException('empty account'));

        $this->expectException(GatewayAccountUnavailableException::class);

        $this->evaluator->evaluate($this->order());
    }

    private function givenAccount(bool $permission = true, ?array $allowedCountries = ['FR']): void
    {
        $this->accountResolver->method('oneyPermission')->with($this->oneyMethod)->willReturn($permission);
        $this->accountResolver->method('oneyAllowedCountries')->willReturn($allowedCountries);
        $this->accountResolver->method('oneyLimits')->willReturnCallback(
            static fn (PaymentMethodInterface $paymentMethod, string $currencyCode): ?array => 'EUR' === $currencyCode ? self::LIMITS : null,
        );
    }

    private function order(
        int $total = 50000,
        ?string $currencyCode = 'EUR',
        int $itemUnits = 2,
        Address|false|null $shippingAddress = false,
        Address|false|null $billingAddress = false,
        Customer|false|null $customer = false,
        bool $channel = true,
    ): OrderInterface&MockObject {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getChannel')->willReturn($channel ? $this->channel : null);
        $order->method('getTotal')->willReturn($total);
        $order->method('getCurrencyCode')->willReturn($currencyCode);
        $order->method('getItemUnits')->willReturn(new ArrayCollection(array_map(
            fn (): OrderItemUnitInterface => $this->createStub(OrderItemUnitInterface::class),
            range(1, $itemUnits),
        )));
        $order->method('getShippingAddress')->willReturn(false !== $shippingAddress ? $shippingAddress : self::address('FR', '+33612345678'));
        $order->method('getBillingAddress')->willReturn(false !== $billingAddress ? $billingAddress : self::address('FR', '+33612345678'));
        $order->method('getCustomer')->willReturn(false !== $customer ? $customer : self::customer('shopper@example.test'));

        return $order;
    }

    private static function address(string $countryCode, ?string $phoneNumber): Address
    {
        $address = new Address();
        $address->setCountryCode($countryCode);
        $address->setPhoneNumber($phoneNumber);

        return $address;
    }

    private static function customer(string $email): Customer
    {
        $customer = new Customer();
        $customer->setEmail($email);

        return $customer;
    }
}
