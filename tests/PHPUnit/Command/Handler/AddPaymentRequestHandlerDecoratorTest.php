<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Command\Handler;

use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Command\Handler\AddPaymentRequestHandlerDecorator;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureDataFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPayloadReader;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPaymentProcessorInterface;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\OrderPaymentLocker;
use PayPlug\SyliusPayPlugPlugin\Validator\CardSubmissionRefusalFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\ApiBundle\Command\Payment\AddPaymentRequest;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Bundle\ApiBundle\Exception\PaymentNotFoundException;
use Sylius\Bundle\PayumBundle\Model\GatewayConfig;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\Payment;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethod;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\Repository\PaymentRepositoryInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Translation\IdentityTranslator;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\RecordingLogger;

final class AddPaymentRequestHandlerDecoratorTest extends TestCase
{
    private const TOKEN = 'hf_secret_123';

    private const CARD_PAYLOAD = [
        'hostedfields_token' => self::TOKEN,
        'hostedfields_selected_brand' => 'VISA',
        'hostedfields_card_holder_name' => 'John Doe',
    ];

    private PaymentRepositoryInterface&MockObject $paymentRepository;

    private EntityManagerInterface&MockObject $entityManager;

    private HostedFieldsPaymentProcessorInterface&MockObject $processor;

    private RecordingLogger $logger;

    private ?UserInterface $user = null;

    private Payment $payment;

    /** @var list<AddPaymentRequest> */
    private array $handledCommands = [];

    private ?\Throwable $innerFailure = null;

    protected function setUp(): void
    {
        $this->paymentRepository = $this->createMock(PaymentRepositoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->processor = $this->createMock(HostedFieldsPaymentProcessorInterface::class);
        $this->logger = new RecordingLogger();
        $this->payment = $this->payment();
    }

    /** @dataProvider providePayloadsWithoutCardFields */
    public function testWithoutCardFields_handsTheSameCommandOver(mixed $payload): void
    {
        $this->paymentRepository->expects(self::never())->method('findOneByOrderToken');
        $this->processor->expects(self::never())->method('process');
        $command = $this->command($payload);

        $this->handle($command);

        self::assertSame([$command], $this->handledCommands);
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function providePayloadsWithoutCardFields(): iterable
    {
        yield 'no payload' => [null];
        yield 'empty payload' => [[]];
        yield 'front URLs' => [['return_url' => 'https://front.test/r']];
        yield 'integrated payment' => [['integrated_payment' => true]];
        yield 'string' => ['hostedfields_token'];
    }

    public function testWithAValidToken_removesTheCardFieldsBeforeTheRequestIsCreatedThenStoresThem(): void
    {
        $this->givenThePaymentIsFound();
        $this->processor->expects(self::once())->method('process')->willReturnCallback(
            function (PaymentInterface $payment, HostedFieldsCaptureData $data): void {
                self::assertCount(1, $this->handledCommands);
                self::assertSame($this->payment, $payment);
                self::assertSame(self::TOKEN, $data->hfToken);
                self::assertSame('VISA', $data->selectedBrand);
            },
        );

        $paymentRequest = $this->handle($this->command([...self::CARD_PAYLOAD, 'return_url' => 'https://front.test/r']));

        self::assertEquals(
            [new AddPaymentRequest('order_token', 42, 'payplug', 'capture', ['return_url' => 'https://front.test/r'])],
            $this->handledCommands,
        );
        self::assertSame(['return_url' => 'https://front.test/r'], $paymentRequest->getPayload());
        self::assertSame([], $this->logger->records);
    }

    public function testWithNothingButCardFields_createsTheRequestWithoutPayload(): void
    {
        $this->givenThePaymentIsFound();

        $this->handle($this->command(self::CARD_PAYLOAD));

        self::assertNull($this->handledCommands[0]->payload);
    }

    public function testWithTheUnknownBrandOfTheSdk_storesNoBrand(): void
    {
        $this->givenThePaymentIsFound();
        $this->processor->expects(self::once())->method('process')
            ->with(self::anything(), self::callback(static fn (HostedFieldsCaptureData $data): bool => '' === $data->selectedBrand));

        $this->handle($this->command([...self::CARD_PAYLOAD, 'hostedfields_selected_brand' => 'unknown']));
    }

    /**
     * @dataProvider provideInvalidCardFields
     *
     * @param array<string, mixed> $cardFields
     */
    public function testWithAnInvalidCardField_refusesItBeforeAnythingIsWritten(
        array $cardFields,
        string $path,
        string $reason,
    ): void {
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command([...self::CARD_PAYLOAD, ...$cardFields]), $path, $reason);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}> */
    public static function provideInvalidCardFields(): iterable
    {
        yield 'empty token' => [['hostedfields_token' => ''], 'payload.hostedfields_token', 'invalid_token'];
        yield 'token of a wrong type' => [['hostedfields_token' => [self::TOKEN]], 'payload.hostedfields_token', 'invalid_token'];
        yield 'invalid brand' => [['hostedfields_selected_brand' => 'AMEX'], 'payload.hostedfields_selected_brand', 'invalid_brand'];
        yield 'short name' => [['hostedfields_card_holder_name' => 'abcd'], 'payload.hostedfields_card_holder_name', 'invalid_card_holder_name'];
        yield 'save card of a wrong type' => [['hostedfields_save_card' => 'yes'], 'payload.hostedfields_save_card', 'invalid_field'];
        yield 'unknown card field' => [['hostedfields_foo' => 'bar'], 'payload.hostedfields_foo', 'invalid_field'];
    }

    /** @dataProvider provideActionsOtherThanCapture */
    public function testWithAnActionOtherThanCapture_refusesTheCardFields(?string $action): void
    {
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command(self::CARD_PAYLOAD, action: $action), 'action', 'action_not_capture');
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideActionsOtherThanCapture(): iterable
    {
        yield 'status' => ['status'];
        yield 'authorize' => ['authorize'];
        yield 'notify' => ['notify'];
    }

    /**
     * @dataProvider provideOtherPaymentChoices
     *
     * @param array<string, mixed> $choice
     */
    public function testWithAnotherPaymentChoice_refusesTheCardFields(array $choice, string $path): void
    {
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command([...self::CARD_PAYLOAD, ...$choice]), $path, 'payment_choice_conflict');
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function provideOtherPaymentChoices(): iterable
    {
        yield 'saved card' => [['payplug_card_choice' => '12'], 'payload.payplug_card_choice'];
        yield 'new card on the PayPlug page' => [['payplug_card_choice' => 'other'], 'payload.payplug_card_choice'];
        yield 'integrated payment' => [['integrated_payment' => true], 'payload.integrated_payment'];
    }

    public function testWithoutAnAction_createsACaptureRequest(): void
    {
        $this->givenThePaymentIsFound();
        $this->processor->expects(self::once())->method('process');

        $this->handle($this->command(self::CARD_PAYLOAD, action: null));

        self::assertEquals([new AddPaymentRequest('order_token', 42, 'payplug', PaymentRequestInterface::ACTION_CAPTURE, null)], $this->handledCommands);
    }

    /**
     * @dataProvider provideMethodsWithoutHostedFields
     *
     * @param array<string, mixed> $config
     */
    public function testWithAMethodThatIsNotHostedFields_refusesTheCardFields(string $factoryName, array $config): void
    {
        $this->payment = $this->payment($factoryName, $config);
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command(self::CARD_PAYLOAD), 'payload', 'hosted_fields_not_enabled');
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function provideMethodsWithoutHostedFields(): iterable
    {
        yield 'redirected' => [PayPlugGatewayFactory::FACTORY_NAME, []];
        yield 'integrated payment' => [PayPlugGatewayFactory::FACTORY_NAME, [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]];
        yield 'another PayPlug method' => ['payplug_oney', [PayPlugGatewayFactory::HOSTED_FIELDS => true]];
        yield 'offline' => ['offline', []];
    }

    public function testWithAnotherMethodThanThePaymentOne_refusesTheCardFields(): void
    {
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command(self::CARD_PAYLOAD, methodCode: 'other'), 'paymentMethodCode', 'payment_method_mismatch');
    }

    /** @dataProvider provideStatesNotPayable */
    public function testWithAPaymentThatIsNotNew_refusesTheCardFields(string $state): void
    {
        $this->payment->setState($state);
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command(self::CARD_PAYLOAD), 'payload', 'payment_not_payable');
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideStatesNotPayable(): iterable
    {
        yield 'completed' => [PaymentInterface::STATE_COMPLETED];
        yield 'authorized' => [PaymentInterface::STATE_AUTHORIZED];
        yield 'failed' => [PaymentInterface::STATE_FAILED];
        yield 'processing' => [PaymentInterface::STATE_PROCESSING];
    }

    /** @dataProvider provideAttemptsInProgress */
    public function testWithAnAttemptInProgress_refusesTheCardFields(string $key): void
    {
        $this->payment->setDetails([$key => '2026-08-17T10:00:00+00:00']);
        $this->givenThePaymentIsFound();

        $this->assertRefused($this->command(self::CARD_PAYLOAD), 'payload', 'payment_in_progress');
    }

    /** @return iterable<string, array{0: string}> */
    public static function provideAttemptsInProgress(): iterable
    {
        yield 'Hosted Fields' => ['hosted_fields_created_at'];
        yield 'saved card' => ['alias_payment_created_at'];
    }

    public function testTheOrderIsLockedBeforeThePayment(): void
    {
        $this->givenThePaymentIsFound();
        $calls = [];
        $this->entityManager->expects(self::once())->method('lock')->with($this->payment->getOrder(), LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'lock order';
            });
        $this->entityManager->expects(self::once())->method('refresh')->with($this->payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'refresh payment';
            });

        $this->handle($this->command(self::CARD_PAYLOAD));

        self::assertSame(['lock order', 'refresh payment'], $calls);
    }

    public function testWhenAnotherRequestCreatesThePaymentWhileThisOneWaits_refusesTheCardFields(): void
    {
        $this->givenThePaymentIsFound();
        $this->entityManager->expects(self::once())->method('refresh')->with($this->payment, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(function (): void {
                $this->payment->setDetails(['hosted_fields_created_at' => '2026-08-17T10:00:00+00:00', 'hosted_fields_payment_id' => 'pay_1']);
            });
        $this->processor->expects(self::never())->method('process');

        try {
            $this->handle($this->command(self::CARD_PAYLOAD));
            self::fail('The card fields must be refused.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('payment_in_progress', $e->getMessage());
        }

        self::assertSame([], $this->handledCommands);
        self::assertSame('pay_1', $this->payment->getDetails()['hosted_fields_payment_id']);
    }

    /**
     * @dataProvider provideCallersWithoutAccess
     *
     * @param array<string, mixed> $cardFields
     */
    public function testWithAnOrderTheCallerCannotAccess_answersNotFoundWhateverTheCardFields(
        bool $loggedIn,
        array $cardFields,
        string $state,
    ): void {
        $owner = new Customer();
        $owner->setUser(new ShopUser());
        $this->payment->getOrder()?->setCustomerWithAuthorization($owner);
        $this->payment->setState($state);
        $this->givenThePaymentIsFound();
        if ($loggedIn) {
            $otherUser = new ShopUser();
            $otherUser->setCustomer(new Customer());
            $this->user = $otherUser;
        }

        $this->assertNotFound($this->command([...self::CARD_PAYLOAD, ...$cardFields]));
    }

    /** @return iterable<string, array{0: bool, 1: array<string, mixed>, 2: string}> */
    public static function provideCallersWithoutAccess(): iterable
    {
        foreach (['anonymous' => false, 'another customer' => true] as $caller => $loggedIn) {
            yield $caller . ', valid token' => [$loggedIn, [], PaymentInterface::STATE_NEW];
            yield $caller . ', invalid token' => [$loggedIn, ['hostedfields_token' => ''], PaymentInterface::STATE_NEW];
            yield $caller . ', paid order' => [$loggedIn, [], PaymentInterface::STATE_COMPLETED];
        }
    }

    public function testWithAnUnknownPayment_answersNotFound(): void
    {
        $this->assertNotFound($this->command([...self::CARD_PAYLOAD, 'hostedfields_token' => '']));
    }

    public function testTheOwnerOfTheOrder_canSendAToken(): void
    {
        $owner = new ShopUser();
        $customer = new Customer();
        $owner->setCustomer($customer);
        $this->payment->getOrder()?->setCustomer($customer);
        $this->user = $owner;
        $this->givenThePaymentIsFound();
        $this->processor->expects(self::once())->method('process');

        $this->handle($this->command(self::CARD_PAYLOAD));
    }

    public function testWhenTheRequestCannotBeCreated_storesNoToken(): void
    {
        $this->givenThePaymentIsFound();
        $this->innerFailure = new \RuntimeException('Payment method not found.');
        $this->processor->expects(self::never())->method('process');

        $this->expectExceptionObject($this->innerFailure);

        $this->handle($this->command(self::CARD_PAYLOAD));
    }

    private function assertRefused(AddPaymentRequest $command, string $path, string $reason): void
    {
        $details = $this->payment->getDetails();
        $state = $this->payment->getState();
        $this->processor->expects(self::never())->method('process');

        try {
            $this->handle($command);
            self::fail('The card fields must be refused.');
        } catch (ValidationException $e) {
            self::assertCount(1, $e->getConstraintViolationList());
            $violation = $e->getConstraintViolationList()->get(0);
            self::assertSame($path, $violation->getPropertyPath());
            self::assertSame('payplug_sylius_payplug_plugin.card_submission.' . $reason, $violation->getMessage());
            self::assertNull($violation->getInvalidValue());
            self::assertNull($violation->getRoot());
            self::assertStringNotContainsString(self::TOKEN, (string) $e);
        }

        self::assertSame([], $this->handledCommands);
        self::assertSame($details, $this->payment->getDetails());
        self::assertSame($state, $this->payment->getState());
        self::assertCount(1, $this->logger->recordsWithLevel('warning'));
        self::assertStringNotContainsString(self::TOKEN, \json_encode($this->logger->records, \JSON_THROW_ON_ERROR));
    }

    private function assertNotFound(AddPaymentRequest $command): void
    {
        $this->processor->expects(self::never())->method('process');
        $this->entityManager->expects(self::never())->method('lock');
        $this->entityManager->expects(self::never())->method('refresh');

        try {
            $this->handle($command);
            self::fail('The payment must not be found.');
        } catch (PaymentNotFoundException $e) {
            self::assertSame((new PaymentNotFoundException())->getMessage(), $e->getMessage());
        }

        self::assertSame([], $this->handledCommands);
        self::assertSame([], $this->logger->records);
    }

    private function handle(AddPaymentRequest $command): PaymentRequestInterface
    {
        $userContext = $this->createMock(UserContextInterface::class);
        $userContext->method('getUser')->willReturnCallback(fn (): ?UserInterface => $this->user);
        $inner = function (AddPaymentRequest $command): PaymentRequestInterface {
            $this->handledCommands[] = $command;
            if (null !== $this->innerFailure) {
                throw $this->innerFailure;
            }
            $paymentRequest = new PaymentRequest($this->payment, new PaymentMethod());
            $paymentRequest->setPayload($command->payload);

            return $paymentRequest;
        };

        return (new AddPaymentRequestHandlerDecorator(
            $inner,
            $this->paymentRepository,
            $userContext,
            new OrderPaymentLocker($this->entityManager),
            new HostedFieldsPayloadReader(new HostedFieldsCaptureDataFactory()),
            $this->processor,
            new CardSubmissionRefusalFactory(new IdentityTranslator(), $this->logger),
        ))($command);
    }

    private function givenThePaymentIsFound(): void
    {
        $this->paymentRepository->method('findOneByOrderToken')->with(42, 'order_token')->willReturn($this->payment);
    }

    private function command(
        mixed $payload,
        ?string $action = 'capture',
        string $methodCode = 'payplug',
    ): AddPaymentRequest {
        return new AddPaymentRequest('order_token', 42, $methodCode, $action, $payload);
    }

    /** @param array<string, mixed> $config */
    private function payment(
        string $factoryName = PayPlugGatewayFactory::FACTORY_NAME,
        array $config = [PayPlugGatewayFactory::HOSTED_FIELDS => true],
    ): Payment {
        $gatewayConfig = new GatewayConfig();
        $gatewayConfig->setFactoryName($factoryName);
        $gatewayConfig->setConfig($config);
        $method = new PaymentMethod();
        $method->setCode('payplug');
        $method->setGatewayConfig($gatewayConfig);

        $payment = new Payment();
        $payment->setState(PaymentInterface::STATE_NEW);
        $payment->setMethod($method);
        $payment->setOrder(new Order());

        return $payment;
    }
}
