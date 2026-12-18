<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Command\Handler\AddPaymentRequestHandlerDecorator;
use Sylius\Bundle\ApiBundle\Command\Payment\AddPaymentRequest;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;

/**
 * Boots tests/TestApplication without any database access. The decorated Sylius handler is
 * experimental: this fails as soon as its service id or its Messenger registration changes.
 */
final class AddPaymentRequestDecorationKernelTest extends KernelTestCase
{
    private const DECORATED_ID = 'sylius_api.command_handler.payment.add_payment_request';

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    public function testTheDecoratorReplacesTheSyliusHandler(): void
    {
        self::bootKernel();

        self::assertInstanceOf(AddPaymentRequestHandlerDecorator::class, self::getContainer()->get(self::DECORATED_ID));
    }

    public function testTheCommandBusCallsOnlyTheDecorator(): void
    {
        self::bootKernel();
        $locator = self::getContainer()->get('sylius.command_bus.messenger.handlers_locator');
        self::assertInstanceOf(HandlersLocatorInterface::class, $locator);

        $handlers = [];
        foreach ($locator->getHandlers(new Envelope(new AddPaymentRequest('order_token', 1, 'payplug'))) as $descriptor) {
            self::assertInstanceOf(HandlerDescriptor::class, $descriptor);
            $handlers[] = $descriptor->getName();
        }

        self::assertSame([AddPaymentRequestHandlerDecorator::class . '::__invoke'], $handlers);
    }
}
