<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Oney;

use Doctrine\Common\Collections\ArrayCollection;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\OneyChecker;
use PayPlug\SyliusPayPlugPlugin\Gateway\OneyGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Oney\OneyOrderEligibilityEvaluator;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentMethodRepositoryInterface;
use PayPlug\SyliusPayPlugPlugin\Resolver\GatewayAccountResolver;
use PayPlug\SyliusPayPlugPlugin\Resolver\OneyPaymentMethodsResolverDecorator;
use PayPlug\SyliusPayPlugPlugin\Validator\OneyInvalidDataRetriever;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\OrderItemUnitInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Currency\Context\CurrencyContextInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Resolver\PaymentMethodsResolverInterface;

/**
 * With a single Oney gateway, the Shop API verdict equals the presence of Oney in the payment
 * methods of the order (the contact details being valid, that rule being checked at submission).
 */
final class OneyEligibilityParityTest extends TestCase
{
    /**
     * @dataProvider ordersProvider
     */
    public function testTheVerdictMatchesThePaymentMethodsList(
        bool $permission,
        int $total,
        int $itemUnits,
        ?string $shippingCountry,
        ?string $billingCountry,
    ): void {
        $account = [
            'is_live' => false,
            'permissions' => ['can_use_oney' => $permission],
            'configuration' => ['oney' => [
                'min_amounts' => ['EUR' => 10000],
                'max_amounts' => ['EUR' => 300000],
                'allowed_countries' => ['FR', 'IT'],
            ]],
        ];
        $client = $this->createMock(PayPlugApiClientInterface::class);
        $client->method('getAccount')->willReturn($account);
        $client->method('getPermissions')->willReturn($account['permissions']);

        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn(OneyGatewayFactory::FACTORY_NAME);
        $oneyMethod = $this->createMock(PaymentMethodInterface::class);
        $oneyMethod->method('getGatewayConfig')->willReturn($gatewayConfig);

        $order = $this->order($total, $itemUnits, $shippingCountry, $billingCountry);
        $payment = new Payment();
        $payment->setOrder($order);
        $payment->setAmount($total);
        $payment->setCurrencyCode('EUR');

        $decorated = $this->createMock(PaymentMethodsResolverInterface::class);
        $decorated->method('getSupportedMethods')->willReturn([$oneyMethod]);
        $decorator = new OneyPaymentMethodsResolverDecorator($decorated, $this->createMock(CurrencyContextInterface::class), new OneyChecker($client));

        $paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $paymentMethodRepository->method('findOneEnabledByGatewayNameAndChannel')->willReturn($oneyMethod);
        $apiClientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $apiClientFactory->method('createForPaymentMethod')->willReturn($client);
        $evaluator = new OneyOrderEligibilityEvaluator(
            $paymentMethodRepository,
            new GatewayAccountResolver($apiClientFactory),
            new OneyChecker($client),
            new OneyInvalidDataRetriever(),
        );

        self::assertSame(
            [] !== $decorator->getSupportedMethods($payment),
            $evaluator->evaluate($order)->isEligible(),
        );
    }

    /**
     * @return iterable<string, array{bool, int, int, string|null, string|null}>
     */
    public static function ordersProvider(): iterable
    {
        yield 'eligible' => [true, 50000, 2, 'FR', 'FR'];
        yield 'second allowed country' => [true, 50000, 2, 'IT', 'IT'];
        yield 'no Oney permission' => [false, 50000, 2, 'FR', 'FR'];
        yield 'one cent below the minimum' => [true, 9999, 2, 'FR', 'FR'];
        yield 'exactly the minimum' => [true, 10000, 2, 'FR', 'FR'];
        yield 'exactly the maximum' => [true, 300000, 2, 'FR', 'FR'];
        yield 'one cent above the maximum' => [true, 300001, 2, 'FR', 'FR'];
        yield 'item limit' => [true, 50000, 999, 'FR', 'FR'];
        yield 'one item over the limit' => [true, 50000, 1000, 'FR', 'FR'];
        yield 'different countries' => [true, 50000, 2, 'FR', 'IT'];
        yield 'country not allowed' => [true, 50000, 2, 'BE', 'BE'];
        yield 'no shipping address' => [true, 50000, 2, null, 'FR'];
        yield 'no billing address' => [true, 50000, 2, 'FR', null];
    }

    private function order(
        int $total,
        int $itemUnits,
        ?string $shippingCountry,
        ?string $billingCountry,
    ): OrderInterface {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getChannel')->willReturn($this->createMock(ChannelInterface::class));
        $order->method('getTotal')->willReturn($total);
        $order->method('getCurrencyCode')->willReturn('EUR');
        $order->method('getItemUnits')->willReturn(new ArrayCollection(array_map(
            fn (): OrderItemUnitInterface => $this->createStub(OrderItemUnitInterface::class),
            range(1, $itemUnits),
        )));
        $order->method('getShippingAddress')->willReturn(self::address($shippingCountry));
        $order->method('getBillingAddress')->willReturn(self::address($billingCountry));
        $customer = new Customer();
        $customer->setEmail('shopper@example.test');
        $order->method('getCustomer')->willReturn($customer);

        return $order;
    }

    private static function address(?string $countryCode): ?Address
    {
        if (null === $countryCode) {
            return null;
        }

        $address = new Address();
        $address->setCountryCode($countryCode);
        $address->setPhoneNumber('IT' === $countryCode ? '+393123456789' : '+33612345678');

        return $address;
    }
}
