<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use Sylius\Bundle\PaymentBundle\Checker\FinalizedPaymentRequestCheckerInterface;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The capture handlers rely on the Sylius checker, which reads the payment request state machine, to
 * ignore a redelivered message: this pins the states it reports as final. No database access.
 */
final class FinalizedPaymentRequestKernelTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    public function testOnlyTheHandledStatesAreFinal(): void
    {
        self::bootKernel();
        $checker = self::getContainer()->get('sylius.checker.finalized_payment_request');
        self::assertInstanceOf(FinalizedPaymentRequestCheckerInterface::class, $checker);

        $final = [];
        foreach (['NEW', 'PROCESSING', 'COMPLETED', 'FAILED', 'CANCELLED'] as $name) {
            $paymentRequest = new PaymentRequest(new Payment(), new PaymentMethod());
            $paymentRequest->setState((string) \constant(PaymentRequestInterface::class . '::STATE_' . $name));
            $final[$name] = $checker->isFinal($paymentRequest);
        }

        self::assertSame(['NEW' => false, 'PROCESSING' => false, 'COMPLETED' => true, 'FAILED' => true, 'CANCELLED' => true], $final);
    }
}
