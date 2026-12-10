<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Console;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PayPlug\SyliusPayPlugPlugin\Console\Command\RebuildPaymentReferencesCommand;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceBackfiller;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSynchronizer;
use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class RebuildPaymentReferencesCommandTest extends TestCase
{
    private Connection&MockObject $connection;

    private RebuildPaymentReferencesCommand $command;

    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $this->connection->method('transactional')->willReturnCallback(static fn (\Closure $func): mixed => $func());

        $this->command = new RebuildPaymentReferencesCommand(new PaymentReferenceBackfiller(
            $this->connection,
            new PaymentReferencesResolver(),
            new PaymentReferenceSynchronizer($this->connection, new NullLogger()),
            new NullLogger(),
        ));
        $this->tester = new CommandTester($this->command);
    }

    public function testIsNamedPayplugPaymentReferencesRebuild(): void
    {
        self::assertSame('payplug:payment-references:rebuild', $this->command->getName());
    }

    public function testRebuildsTheReferencesAndReportsHowManyWereInserted(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => \str_contains($sql, 'FROM sylius_payment p')
                ? [['id' => 1, 'details' => '{"payment_id":"pay_1","hosted_fields_operation_id":"op_1"}']]
                : [],
        );
        $this->connection->expects(self::once())->method('executeStatement')
            ->with('INSERT INTO payplug_payment_reference (reference, payment_id) VALUES (?, ?), (?, ?)', ['pay_1', 1, 'op_1', 1])
            ->willReturn(2);

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        self::assertStringContainsString('2 PayPlug payment references inserted.', $this->tester->getDisplay());
        self::assertStringContainsString('0 PayPlug payments skipped.', $this->tester->getDisplay());
        self::assertStringNotContainsString('payplug log', $this->tester->getDisplay());
    }

    public function testReportsThePaymentsSkippedAndWhereToFindThem(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => \str_contains($sql, 'FROM sylius_payment p')
                ? [['id' => 1, 'details' => '{oops'], ['id' => 2, 'details' => '{"payment_id":"pay_2"}']]
                : [['id' => 5, 'reference' => 'pay_2', 'payment_id' => 9]],
        );
        $this->connection->expects(self::never())->method('executeStatement');

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        self::assertStringContainsString('0 PayPlug payment references inserted.', $this->tester->getDisplay());
        self::assertStringContainsString('2 PayPlug payments skipped.', $this->tester->getDisplay());
        self::assertStringContainsString('payplug log', $this->tester->getDisplay());
    }

    public function testWhenEverythingIsAlreadyInSync_reportsZero(): void
    {
        $this->connection->method('fetchAllAssociative')->willReturn([]);
        $this->connection->expects(self::never())->method('executeStatement');

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));
        self::assertStringContainsString('0 PayPlug payment references inserted.', $this->tester->getDisplay());
    }

    public function testWhenTheDatabaseFails_reportsTheErrorAndExitsNonZero(): void
    {
        $this->connection->method('fetchAllAssociative')->willThrowException(
            new ConnectionException($this->createMock(DriverException::class), null),
        );

        self::assertSame(Command::FAILURE, $this->tester->execute([]));
        self::assertStringContainsString('Could not rebuild the PayPlug payment references', $this->tester->getDisplay());
    }
}
