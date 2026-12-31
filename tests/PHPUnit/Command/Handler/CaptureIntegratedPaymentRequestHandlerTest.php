<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Payplug\Exception\BadRequestException;
use Payplug\Exception\ConnectionException;
use Payplug\Exception\ForbiddenException;
use Payplug\Exception\NotFoundException;
use Payplug\Exception\PayplugServerException;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureIntegratedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\CaptureIntegratedPaymentRequestHandler;
use PayPlug\SyliusPayPlugPlugin\Creator\PayPlugPaymentDataCreator;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\Resolver\LockedPaymentRequestResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\PaymentBundle\Checker\FinalizedPaymentRequestCheckerInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class CaptureIntegratedPaymentRequestHandlerTest extends TestCase
{
    private const CREATED_DETAILS = [
        'payment_id' => 'pay_1',
        'is_live' => false,
        'status' => 'created',
        'factory_name' => 'payplug',
        'integration' => 'INTEGRATED_PAYMENT',
    ];

    private const CREATED_RESOURCE = [
        'id' => 'pay_1',
        'is_live' => false,
        'is_paid' => false,
        'amount' => 1000,
        'currency' => 'EUR',
        'failure' => null,
        'authorization' => null,
    ];

    private StateMachineInterface&MockObject $stateMachine;

    private PayPlugApiClientInterface&MockObject $client;

    private EntityManagerInterface&MockObject $entityManager;

    private FinalizedPaymentRequestCheckerInterface&MockObject $finalizedChecker;

    private RecordingLogger $logger;

    private Payment $payment;

    private PaymentRequest $paymentRequest;

    private CaptureIntegratedPaymentRequestHandler $handler;

    protected function setUp(): void
    {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName(PayPlugGatewayFactory::FACTORY_NAME);
        $method = new PaymentMethod();
        $method->setGatewayConfig($gatewayConfig);
        $this->payment = new Payment();
        $this->payment->setOrder(new Order());
        $this->payment->setMethod($method);
        $this->payment->setState(PaymentInterface::STATE_NEW);
        $this->payment->setAmount(1000);
        $this->payment->setCurrencyCode('EUR');
        $this->paymentRequest = new PaymentRequest($this->payment, $method);

        $paymentRequestProvider = $this->createMock(PaymentRequestProviderInterface::class);
        $paymentRequestProvider->method('provide')->willReturn($this->paymentRequest);
        $this->stateMachine = $this->createMock(StateMachineInterface::class);
        $this->client = $this->createMock(PayPlugApiClientInterface::class);
        $clientFactory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $clientFactory->method('createForPaymentMethod')->with($method)->willReturn($this->client);
        $dataCreator = $this->createMock(PayPlugPaymentDataCreator::class);
        $dataCreator->method('create')->with($this->payment)->willReturnCallback(static fn (PaymentInterface $payment): \ArrayObject => new \ArrayObject([
            'amount' => $payment->getAmount(),
            'currency' => $payment->getCurrencyCode(),
            'billing' => ['email' => 'jane@example.com'],
        ]));
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->logger = new RecordingLogger();

        $this->finalizedChecker = $this->createMock(FinalizedPaymentRequestCheckerInterface::class);

        $this->handler = new CaptureIntegratedPaymentRequestHandler(
            new LockedPaymentRequestResolver($paymentRequestProvider, $this->finalizedChecker, new OrderPaymentLocker($this->entityManager)),
            $this->stateMachine,
            $clientFactory,
            $dataCreator,
            $this->logger,
        );
    }

    public function testCreatesTheIntegratedPaymentAndReturnsOnlyItsId(): void
    {
        $this->payment->setDetails(['kept' => 'value', 'failure' => ['code' => 'aborted'], 'redirect_url' => 'https://pay.test/old', 'payplug_response' => ['id' => 'pay_old']]);
        $this->client->expects(self::never())->method('retrieve');
        $this->expectCreationOf(['amount' => 1000, 'currency' => 'EUR', 'billing' => ['email' => 'jane@example.com'], 'integration' => 'INTEGRATED_PAYMENT'], 'pay_1');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['payment_id' => 'pay_1', 'is_live' => false], $this->paymentRequest->getResponseData());
        self::assertEquals(['kept' => 'value', ...self::CREATED_DETAILS], $this->payment->getDetails());
        self::assertSame([], $this->logger->records);
    }

    public function testIgnoresAnyPaymentIdOrAmountOfThePayload(): void
    {
        $this->paymentRequest->setPayload(['integrated_payment' => true, 'payment_id' => 'pay_other', 'amount' => 1, 'currency' => 'USD']);
        $this->expectCreationOf(['amount' => 1000, 'currency' => 'EUR', 'billing' => ['email' => 'jane@example.com'], 'integration' => 'INTEGRATED_PAYMENT'], 'pay_1');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame('pay_1', $this->payment->getDetails()['payment_id']);
    }

    public function testLocksThePaymentBeforeReadingIt(): void
    {
        $this->entityManager->expects(self::once())->method('refresh')->with($this->payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(function (): void {
                $this->payment->setDetails(self::CREATED_DETAILS);
            });
        $this->client->expects(self::once())->method('retrieve')->with('pay_1')->willReturn(PayplugPayment::fromAttributes(self::CREATED_RESOURCE));
        $this->client->expects(self::never())->method('createPayment');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    /**
     * @dataProvider providePayablePayments
     *
     * @param array<string, mixed> $attributes
     */
    public function testOnReplay_returnsTheSamePaymentWhileItIsPayableForTheSameAmount(array $attributes): void
    {
        $this->payment->setDetails(self::CREATED_DETAILS);
        $this->givenTheStoredPaymentIs($attributes);
        $this->client->expects(self::never())->method('createPayment');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['payment_id' => 'pay_1', 'is_live' => false, 'retry' => true], $this->paymentRequest->getResponseData());
        self::assertSame(self::CREATED_DETAILS, $this->payment->getDetails());
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function providePayablePayments(): iterable
    {
        yield 'direct capture' => [[]];
        yield 'deferred capture' => [['amount' => 0, 'authorization' => ['authorized_amount' => 1000, 'authorized_at' => null, 'expires_at' => null]]];
    }

    /**
     * @dataProvider provideSupersededPayments
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $details
     */
    public function testOnReplay_createsANewPaymentWhenTheStoredOneCannotBePaidForThisAmount(
        array $attributes,
        array $details = [],
    ): void {
        $this->payment->setDetails([...self::CREATED_DETAILS, ...$details]);
        $this->givenTheStoredPaymentIs($attributes);
        $this->expectCreationOf(['amount' => 1000, 'currency' => 'EUR', 'billing' => ['email' => 'jane@example.com'], 'integration' => 'INTEGRATED_PAYMENT'], 'pay_2');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['payment_id' => 'pay_2', 'is_live' => false], $this->paymentRequest->getResponseData());
        self::assertEquals([...self::CREATED_DETAILS, 'payment_id' => 'pay_2'], $this->payment->getDetails());
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: array<string, mixed>}> */
    public static function provideSupersededPayments(): iterable
    {
        yield 'lower amount' => [['amount' => 999]];
        yield 'higher amount' => [['amount' => 1001]];
        yield 'another currency' => [['currency' => 'USD']];
        yield 'no amount' => [['amount' => null]];
        yield 'another authorized amount' => [['amount' => 0, 'authorization' => ['authorized_amount' => 999, 'authorized_at' => null, 'expires_at' => null]]];
        yield 'failed at PayPlug' => [['failure' => ['code' => 'card_declined', 'message' => 'The card was declined.']]];
        yield 'failed in the shop' => [[], ['failure' => ['code' => 'card_declined', 'message' => 'The card was declined.']]];
        yield 'created for the redirected page' => [[], ['integration' => null]];
    }

    /**
     * @dataProvider providePaidPayments
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $details
     */
    public function testOnReplay_neitherReturnsNorReplacesAPaymentAlreadyPaid(
        array $attributes,
        array $details = [],
    ): void
    {
        $this->payment->setDetails([...self::CREATED_DETAILS, ...$details]);
        $this->givenTheStoredPaymentIs($attributes);

        $this->assertNothingCreated('payment_already_paid', 'error');
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: array<string, mixed>}> */
    public static function providePaidPayments(): iterable
    {
        $authorized = ['authorized_amount' => 1000, 'authorized_at' => 1_790_000_000, 'expires_at' => 1_790_600_000];

        yield 'paid' => [['is_paid' => true]];
        yield 'paid for another amount' => [['is_paid' => true, 'amount' => 500]];
        yield 'paid in another currency' => [['is_paid' => true, 'currency' => 'USD']];
        yield 'authorized' => [['authorization' => $authorized]];
        yield 'paid on the redirected page' => [['is_paid' => true], ['integration' => null]];
        yield 'paid after a failed attempt' => [['is_paid' => true], ['failure' => ['code' => 'card_declined', 'message' => '']]];
    }

    /**
     * @dataProvider provideNotPayable
     *
     * @param array<string, mixed> $details
     */
    public function testAPaymentThatCannotBePaidAnymoreIsRefusedWithoutCallingPayplug(
        string $state,
        array $details,
    ): void
    {
        $this->payment->setState($state);
        $this->payment->setDetails($details);
        $this->client->expects(self::never())->method('retrieve');

        $this->assertNothingCreated('payment_not_payable', 'warning');
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function provideNotPayable(): iterable
    {
        yield 'completed' => [PaymentInterface::STATE_COMPLETED, self::CREATED_DETAILS];
        yield 'authorized' => [PaymentInterface::STATE_AUTHORIZED, self::CREATED_DETAILS];
        yield 'failed' => [PaymentInterface::STATE_FAILED, self::CREATED_DETAILS];
        yield 'cancelled' => [PaymentInterface::STATE_CANCELLED, []];
        yield 'captured, transition pending' => [PaymentInterface::STATE_NEW, ['status' => 'captured'] + self::CREATED_DETAILS];
        yield 'authorized, transition pending' => [PaymentInterface::STATE_NEW, ['status' => 'authorized'] + self::CREATED_DETAILS];
    }

    /** @dataProvider providePayplugFailures */
    public function testWhenTheCreationFails_answersAGenericErrorAndLogsNoCustomerData(\Exception $failure): void
    {
        $this->client->expects(self::once())->method('createPayment')->willThrowException($failure);

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_FAIL);

        $this->assertCreationFailedWithDetails([]);
    }

    /** @dataProvider provideReadFailures */
    public function testWhenTheStoredPaymentCannotBeRead_createsNoSecondPayment(\Exception $failure): void
    {
        $this->payment->setDetails(self::CREATED_DETAILS);
        $this->client->method('retrieve')->willThrowException($failure);
        $this->client->expects(self::never())->method('createPayment');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_FAIL);

        $this->assertCreationFailedWithDetails(self::CREATED_DETAILS);
    }

    /** @return iterable<string, array{0: \Exception}> */
    public static function provideReadFailures(): iterable
    {
        yield 'refusal' => [new BadRequestException('Bad request.', '{}', 400)];
        yield 'access denied' => [new ForbiddenException('Forbidden.', '{}', 403)];
        yield 'server error' => [new PayplugServerException('Server error.', '{}', 500)];
        yield 'timeout' => [new ConnectionException('Connection timed out.', 28)];
    }

    /** PayPlug does not know the stored payment, for example after the account or its mode changed. */
    public function testWhenTheStoredPaymentIsUnknownToPayplug_createsANewOneAndLogsIt(): void
    {
        $this->payment->setDetails([...self::CREATED_DETAILS, 'redirect_url' => 'https://pay.test/old']);
        $this->client->expects(self::once())->method('retrieve')->with('pay_1')
            ->willThrowException(new NotFoundException('The resource you requested could not be found.', '{}', 404));
        $this->client->expects(self::never())->method('abortPayment');
        $this->expectCreationOf(['amount' => 1000, 'currency' => 'EUR', 'billing' => ['email' => 'jane@example.com'], 'integration' => 'INTEGRATED_PAYMENT'], 'pay_2');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['payment_id' => 'pay_2', 'is_live' => false], $this->paymentRequest->getResponseData());
        self::assertEquals([...self::CREATED_DETAILS, 'payment_id' => 'pay_2'], $this->payment->getDetails());
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0]['level']);
        self::assertSame('pay_1', $this->logger->records[0]['context']['payplug_payment_id']);
    }

    /** @return iterable<string, array{0: \Exception}> */
    public static function providePayplugFailures(): iterable
    {
        yield 'refusal' => [new BadRequestException('Bad request.', '{"details":{"billing":{"email":"jane@example.com is invalid"}}}', 400)];
        yield 'not found' => [new NotFoundException('The resource you requested could not be found.', '{}', 404)];
        yield 'timeout' => [new ConnectionException('Connection timed out.', 28)];
    }

    public function testARedeliveredRequestIsLeftUnchanged(): void
    {
        $this->finalizedChecker->method('isFinal')->with($this->paymentRequest)->willReturn(true);
        $this->paymentRequest->setResponseData(['payment_id' => 'pay_1', 'is_live' => false]);
        $this->client->expects(self::never())->method('createPayment');
        $this->stateMachine->expects(self::never())->method('apply');

        ($this->handler)(new CaptureIntegratedPaymentRequest('hash'));

        self::assertSame(['payment_id' => 'pay_1', 'is_live' => false], $this->paymentRequest->getResponseData());
    }

    public function testAReplacedPaymentIsAbortedBeforeTheNewOneIsCreated(): void
    {
        $this->payment->setDetails(self::CREATED_DETAILS);
        $this->givenTheStoredPaymentIs(['amount' => 999]);
        $calls = [];
        $this->client->expects(self::once())->method('abortPayment')->with('pay_1')->willReturnCallback(static function () use (&$calls): PayplugPayment {
            $calls[] = 'abort';

            return PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'failure' => ['code' => 'aborted', 'message' => '']]);
        });
        $this->client->expects(self::once())->method('createPayment')->willReturnCallback(static function () use (&$calls): PayplugPayment {
            $calls[] = 'create';

            return PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'id' => 'pay_2']);
        });

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame(['abort', 'create'], $calls);
        self::assertSame('pay_2', $this->payment->getDetails()['payment_id']);
        self::assertSame([], $this->logger->records);
    }

    public function testAnAbortedPaymentIsNotAbortedAgain(): void
    {
        $this->payment->setDetails(self::CREATED_DETAILS);
        $this->givenTheStoredPaymentIs(['failure' => ['code' => 'aborted', 'message' => '']]);
        $this->client->expects(self::never())->method('abortPayment');
        $this->client->expects(self::once())->method('createPayment')->willReturn(PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'id' => 'pay_2']));

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame('pay_2', $this->payment->getDetails()['payment_id']);
    }

    /** @dataProvider providePayplugFailures */
    public function testWhenTheAbortFailsAndThePaymentIsStillUnpaid_createsTheNewOneAndLogsIt(\Exception $failure): void
    {
        $this->givenTheAbortFails($failure, PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'amount' => 999]));
        $this->client->expects(self::once())->method('createPayment')->willReturn(PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'id' => 'pay_2']));

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_COMPLETE);

        self::assertSame('pay_2', $this->payment->getDetails()['payment_id']);
        $warnings = $this->logger->recordsWithLevel('warning');
        self::assertCount(1, $warnings);
        self::assertSame('pay_1', $warnings[0]['context']['payplug_payment_id']);
        self::assertStringNotContainsString('jane@example.com', \json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    /**
     * @dataProvider providePaymentsPaidMeanwhile
     *
     * @param array<string, mixed> $attributes
     */
    public function testWhenTheAbortFailsBecauseThePaymentWasPaid_createsNothing(array $attributes): void
    {
        $this->givenTheAbortFails(
            new BadRequestException('Bad request.', '{}', 400),
            PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'amount' => 999, ...$attributes]),
        );
        $this->client->expects(self::never())->method('createPayment');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_FAIL);

        self::assertSame(['error' => 'payment_already_paid'], $this->paymentRequest->getResponseData());
        self::assertSame(self::CREATED_DETAILS, $this->payment->getDetails());
        self::assertCount(1, $this->logger->recordsWithLevel('warning'));
        $errors = $this->logger->recordsWithLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('payment_already_paid', $errors[0]['context']['reason']);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function providePaymentsPaidMeanwhile(): iterable
    {
        yield 'paid' => [['is_paid' => true]];
        yield 'authorized' => [['authorization' => ['authorized_amount' => 999, 'authorized_at' => 1_790_000_000, 'expires_at' => 1_790_600_000]]];
    }

    public function testWhenTheStateOfTheReplacedPaymentIsUnknown_createsNothing(): void
    {
        $this->givenTheAbortFails(new ConnectionException('Connection timed out.', 28), new ConnectionException('Connection timed out.', 28));
        $this->client->expects(self::never())->method('createPayment');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_FAIL);

        $this->assertCreationFailedWithDetails(self::CREATED_DETAILS);
    }

    private function givenTheAbortFails(\Exception $failure, PayplugPayment|\Exception $secondRead): void
    {
        $this->payment->setDetails(self::CREATED_DETAILS);
        $reads = [PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'amount' => 999]), $secondRead];
        $this->client->expects(self::exactly(2))->method('retrieve')->with('pay_1')->willReturnCallback(static function () use (&$reads): PayplugPayment {
            $read = \array_shift($reads);

            return $read instanceof PayplugPayment ? $read : throw $read;
        });
        $this->client->expects(self::once())->method('abortPayment')->with('pay_1')->willThrowException($failure);
    }

    private function assertNothingCreated(string $error, string $logLevel): void
    {
        $details = $this->payment->getDetails();
        $this->client->expects(self::never())->method('createPayment');

        $this->handleAndExpect(PaymentRequestTransitions::TRANSITION_FAIL);

        self::assertSame(['error' => $error], $this->paymentRequest->getResponseData());
        self::assertSame($details, $this->payment->getDetails());
        self::assertCount(1, $this->logger->records);
        self::assertSame($logLevel, $this->logger->records[0]['level']);
        self::assertSame(['sylius_payment_id' => null, 'reason' => $error], $this->logger->records[0]['context']);
    }

    /** @param array<string, mixed> $details */
    private function assertCreationFailedWithDetails(array $details): void
    {
        self::assertSame(['error' => 'payment_creation_failed'], $this->paymentRequest->getResponseData());
        self::assertSame($details, $this->payment->getDetails());
        self::assertCount(1, $this->logger->recordsWithLevel('error'));
        self::assertStringNotContainsString('jane@example.com', \json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $attributes */
    private function givenTheStoredPaymentIs(array $attributes): void
    {
        $this->client->expects(self::once())->method('retrieve')->with('pay_1')
            ->willReturn(PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, ...$attributes]));
    }

    /** @param array<string, mixed> $data */
    private function expectCreationOf(array $data, string $id): void
    {
        $this->client->expects(self::once())->method('createPayment')->with($data)
            ->willReturn(PayplugPayment::fromAttributes([...self::CREATED_RESOURCE, 'id' => $id]));
    }

    private function handleAndExpect(string $transition): void
    {
        $this->stateMachine->expects(self::once())->method('apply')->with($this->paymentRequest, PaymentRequestTransitions::GRAPH, $transition);

        ($this->handler)(new CaptureIntegratedPaymentRequest('hash'));
    }
}
