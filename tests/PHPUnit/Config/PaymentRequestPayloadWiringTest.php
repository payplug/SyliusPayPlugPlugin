<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Config;

use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Validator\Constraints\ValidPaymentRequestPayload;
use PayPlug\SyliusPayPlugPlugin\Validator\Constraints\ValidPaymentRequestPayloadValidator;
use Sylius\Bundle\ApiBundle\Command\Payment\AddPaymentRequest;
use Sylius\Bundle\ApiBundle\Command\Payment\UpdatePaymentRequest;
use Sylius\TestApplication\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Mapping\ClassMetadataInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Boots tests/TestApplication, without database access.
 */
final class PaymentRequestPayloadWiringTest extends KernelTestCase
{
    /**
     * @dataProvider shopApiCommands
     */
    public function testThePayloadConstraintRunsInTheGroupOfTheShopApiOperation(string $command): void
    {
        self::bootKernel();
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);

        $metadata = $validator->getMetadataFor($command);
        self::assertInstanceOf(ClassMetadataInterface::class, $metadata);

        $constraints = array_filter(
            $metadata->findConstraints('sylius'),
            static fn (object $constraint): bool => $constraint instanceof ValidPaymentRequestPayload,
        );
        self::assertCount(1, $constraints);
    }

    /**
     * @return iterable<string, array{0: class-string}>
     */
    public static function shopApiCommands(): iterable
    {
        yield 'POST /shop/orders/{token}/payment-requests' => [AddPaymentRequest::class];
        yield 'PUT /shop/payment-requests/{hash}' => [UpdatePaymentRequest::class];
    }

    public function testTheValidatorAndItsCollaboratorsAreWired(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertInstanceOf(ValidPaymentRequestPayloadValidator::class, $container->get(ValidPaymentRequestPayloadValidator::class));
        self::assertInstanceOf(PaymentRequestPayloadReader::class, $container->get(PaymentRequestPayloadReader::class));
        self::assertInstanceOf(SavedCardAccessChecker::class, $container->get(SavedCardAccessChecker::class));
        self::assertInstanceOf(CheckoutSessionReader::class, $container->get(CheckoutSessionReader::class));
    }

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }
}
