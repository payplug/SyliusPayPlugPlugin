<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Resolver;

use Payplug\Exception\ConnectionException;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayAccountUnavailableException;
use PayPlug\SyliusPayPlugPlugin\Exception\GatewayConfigurationException;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\PaymentMethodInterface;

final class GatewayAccountResolverTest extends TestCase
{
    private PayPlugApiClientFactoryInterface&MockObject $apiClientFactory;

    private GatewayAccountResolver $resolver;

    protected function setUp(): void
    {
        $this->apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $this->resolver = new GatewayAccountResolver($this->apiClientFactory);
    }

    public function testIsTestMode_trueWhenAccountIsNotLive(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => false]);

        self::assertTrue($this->resolver->isTestMode($paymentMethod));
    }

    public function testIsTestMode_falseWhenLive(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true]);

        self::assertFalse($this->resolver->isTestMode($paymentMethod));
    }

    public function testIsTestMode_trueWhenTheLiveFlagIsMissing(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['company_ref' => 'cmp_abc123']);

        self::assertTrue($this->resolver->isTestMode($paymentMethod));
    }

    public function testCompanyId_returnsCompanyRef(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true, 'company_ref' => 'cmp_abc123']);

        self::assertSame('cmp_abc123', $this->resolver->companyId($paymentMethod));
    }

    public function testCompanyId_returnsEmptyStringWhenMissing(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true]);

        self::assertSame('', $this->resolver->companyId($paymentMethod));
    }

    public function testCompanyId_returnsEmptyStringWhenNotAString(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true, 'company_ref' => 12345]);

        self::assertSame('', $this->resolver->companyId($paymentMethod));
    }

    public function testOneyLimits_returnsMinMaxForCurrency(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount($this->oneyAccount());

        self::assertSame(
            ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000],
            $this->resolver->oneyLimits($paymentMethod, 'EUR'),
        );
    }

    public function testOneyLimits_returnsNullWhenCurrencyAbsent(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount($this->oneyAccount());

        self::assertNull($this->resolver->oneyLimits($paymentMethod, 'USD'));
    }

    public function testOneyLimits_returnsNullWhenOnlyOneBoundIsKnown(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount([
            'is_live' => true,
            'configuration' => ['oney' => ['min_amounts' => ['EUR' => 10000], 'max_amounts' => []]],
        ]);

        self::assertNull($this->resolver->oneyLimits($paymentMethod, 'EUR'));
    }

    /**
     * @dataProvider numericAmountsProvider
     */
    public function testOneyLimits_castsNumericAmountsToIntegers(mixed $minAmount, mixed $maxAmount): void
    {
        $paymentMethod = $this->paymentMethodWithAccount([
            'is_live' => true,
            'configuration' => ['oney' => ['min_amounts' => ['EUR' => $minAmount], 'max_amounts' => ['EUR' => $maxAmount]]],
        ]);

        self::assertSame(
            ['currency' => 'EUR', 'minAmount' => 10000, 'maxAmount' => 300000],
            $this->resolver->oneyLimits($paymentMethod, 'EUR'),
        );
    }

    /**
     * @dataProvider nonNumericAmountsProvider
     */
    public function testOneyLimits_returnsNullWhenAnAmountIsNotNumeric(mixed $minAmount): void
    {
        $paymentMethod = $this->paymentMethodWithAccount([
            'is_live' => true,
            'configuration' => ['oney' => ['min_amounts' => ['EUR' => $minAmount], 'max_amounts' => ['EUR' => 300000]]],
        ]);

        self::assertNull($this->resolver->oneyLimits($paymentMethod, 'EUR'));
    }

    public function testOneyLimits_returnsNullWhenTheAccountHasNoOneyConfiguration(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true]);

        self::assertNull($this->resolver->oneyLimits($paymentMethod, 'EUR'));
    }

    public function testOneyPermission_trueWhenTheAccountCanUseOney(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true, 'permissions' => ['can_use_oney' => true]]);

        self::assertTrue($this->resolver->oneyPermission($paymentMethod));
    }

    /**
     * @dataProvider missingOneyPermissionProvider
     *
     * @param array<string, mixed> $account
     */
    public function testOneyPermission_falseWhenThePermissionIsNotGranted(array $account): void
    {
        $paymentMethod = $this->paymentMethodWithAccount($account);

        self::assertFalse($this->resolver->oneyPermission($paymentMethod));
    }

    public function testOneyAllowedCountries_returnsTheAccountCountries(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount($this->oneyAccount());

        self::assertSame(['FR', 'IT'], $this->resolver->oneyAllowedCountries($paymentMethod));
    }

    /**
     * @dataProvider malformedAllowedCountriesProvider
     */
    public function testOneyAllowedCountries_returnsNullWhenTheListIsMissingOrMalformed(mixed $allowedCountries): void
    {
        $paymentMethod = $this->paymentMethodWithAccount([
            'is_live' => true,
            'configuration' => ['oney' => ['allowed_countries' => $allowedCountries]],
        ]);

        self::assertNull($this->resolver->oneyAllowedCountries($paymentMethod));
    }

    public function testOneyAllowedCountries_returnsNullWhenTheAccountHasNoOneyConfiguration(): void
    {
        $paymentMethod = $this->paymentMethodWithAccount(['is_live' => true]);

        self::assertNull($this->resolver->oneyAllowedCountries($paymentMethod));
    }

    public function testGetAccountIsCalledOnlyOncePerPaymentMethodWithinTheInstance(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::once())->method('getAccount')->willReturn($this->oneyAccount() + ['company_ref' => 'cmp_abc123']);
        $this->apiClientFactory->expects(self::once())->method('createForPaymentMethod')->with($paymentMethod)->willReturn($apiClient);

        $this->resolver->isTestMode($paymentMethod);
        $this->resolver->companyId($paymentMethod);
        $this->resolver->oneyLimits($paymentMethod, 'EUR');
        $this->resolver->oneyPermission($paymentMethod);
        $this->resolver->oneyAllowedCountries($paymentMethod);
    }

    public function testEachPaymentMethodTriggersItsOwnLookup(): void
    {
        $livePaymentMethod = $this->createMock(PaymentMethodInterface::class);
        $testPaymentMethod = $this->createMock(PaymentMethodInterface::class);
        $liveClient = $this->createMock(PayPlugApiClientInterface::class);
        $liveClient->expects(self::once())->method('getAccount')->willReturn(['is_live' => true]);
        $testClient = $this->createMock(PayPlugApiClientInterface::class);
        $testClient->expects(self::once())->method('getAccount')->willReturn(['is_live' => false]);
        $this->apiClientFactory->expects(self::exactly(2))->method('createForPaymentMethod')
            ->willReturnCallback(static fn (PaymentMethodInterface $paymentMethod): PayPlugApiClientInterface => $paymentMethod === $livePaymentMethod ? $liveClient : $testClient);

        self::assertFalse($this->resolver->isTestMode($livePaymentMethod));
        self::assertTrue($this->resolver->isTestMode($testPaymentMethod));
        self::assertFalse($this->resolver->isTestMode($livePaymentMethod));
    }

    public function testResetForgetsTheMemoizedAccounts(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::exactly(2))->method('getAccount')->willReturn(['is_live' => true]);
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $this->resolver->isTestMode($paymentMethod);
        $this->resolver->reset();
        $this->resolver->isTestMode($paymentMethod);
    }

    public function testFailureOfTheClientFactoryIsNotSwallowed(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $this->apiClientFactory->method('createForPaymentMethod')->willThrowException(new GatewayConfigurationException('No client config found for payplug.'));

        $this->expectException(GatewayConfigurationException::class);

        $this->resolver->isTestMode($paymentMethod);
    }

    public function testFailureOfTheAccountCallIsNotSwallowed(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->method('getAccount')->willThrowException(new ConnectionException('Connection timed out'));
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        $this->expectException(ConnectionException::class);

        $this->resolver->companyId($paymentMethod);
    }

    /**
     * @dataProvider accountReadersProvider
     */
    public function testEmptyAccountFailsClosed(callable $read): void
    {
        $paymentMethod = $this->paymentMethodWithAccount([]);

        $this->expectException(GatewayAccountUnavailableException::class);

        $read($this->resolver, $paymentMethod);
    }

    public function testEmptyAccountIsNotMemoized(): void
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->expects(self::exactly(2))->method('getAccount')->willReturnOnConsecutiveCalls([], ['is_live' => true]);
        $this->apiClientFactory->method('createForPaymentMethod')->willReturn($apiClient);

        try {
            $this->resolver->isTestMode($paymentMethod);
            self::fail('An empty account must not be read as a valid one.');
        } catch (GatewayAccountUnavailableException) {
        }

        self::assertFalse($this->resolver->isTestMode($paymentMethod));
    }

    /**
     * @return iterable<string, array{mixed, mixed}>
     */
    public static function numericAmountsProvider(): iterable
    {
        yield 'numeric strings' => ['10000', '300000'];
        yield 'floats' => [10000.0, 300000.0];
        yield 'int and numeric string' => [10000, '300000'];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonNumericAmountsProvider(): iterable
    {
        yield 'non-numeric string' => ['a lot'];
        yield 'empty string' => [''];
        yield 'boolean' => [true];
        yield 'array' => [[10000]];
        yield 'null' => [null];
    }

    /**
     * @return iterable<string, array{callable}>
     */
    public static function accountReadersProvider(): iterable
    {
        yield 'test mode' => [static fn (GatewayAccountResolver $resolver, PaymentMethodInterface $paymentMethod): bool => $resolver->isTestMode($paymentMethod)];
        yield 'company id' => [static fn (GatewayAccountResolver $resolver, PaymentMethodInterface $paymentMethod): string => $resolver->companyId($paymentMethod)];
        yield 'oney limits' => [static fn (GatewayAccountResolver $resolver, PaymentMethodInterface $paymentMethod): ?array => $resolver->oneyLimits($paymentMethod, 'EUR')];
        yield 'oney permission' => [static fn (GatewayAccountResolver $resolver, PaymentMethodInterface $paymentMethod): bool => $resolver->oneyPermission($paymentMethod)];
        yield 'oney allowed countries' => [static fn (GatewayAccountResolver $resolver, PaymentMethodInterface $paymentMethod): ?array => $resolver->oneyAllowedCountries($paymentMethod)];
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function missingOneyPermissionProvider(): iterable
    {
        yield 'permission false' => [['is_live' => true, 'permissions' => ['can_use_oney' => false]]];
        yield 'permission missing' => [['is_live' => true, 'permissions' => ['can_save_cards' => true]]];
        yield 'no permissions block' => [['is_live' => true]];
        yield 'permissions not an array' => [['is_live' => true, 'permissions' => 'can_use_oney']];
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function malformedAllowedCountriesProvider(): iterable
    {
        yield 'missing' => [null];
        yield 'string' => ['FR'];
        yield 'list with a non-string' => [['FR', 33]];
    }

    /**
     * @param array<string, mixed> $account
     */
    private function paymentMethodWithAccount(array $account): PaymentMethodInterface&MockObject
    {
        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $apiClient = $this->createMock(PayPlugApiClientInterface::class);
        $apiClient->method('getAccount')->willReturn($account);
        $this->apiClientFactory->method('createForPaymentMethod')->with($paymentMethod)->willReturn($apiClient);

        return $paymentMethod;
    }

    /**
     * @return array<string, mixed>
     */
    private function oneyAccount(): array
    {
        return [
            'is_live' => false,
            'configuration' => [
                'oney' => [
                    'min_amounts' => ['EUR' => 10000],
                    'max_amounts' => ['EUR' => 300000],
                    'allowed_countries' => ['FR', 'IT'],
                ],
            ],
        ];
    }
}
