<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use ParagonIE\Halite\KeyFactory;
use Payplug\Resource\Payment as PayplugPayment;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientFactoryInterface;
use PayPlug\SyliusPayPlugPlugin\ApiClient\PayPlugApiClientInterface;
use PayPlug\SyliusPayPlugPlugin\Command\CaptureHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\StatusPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPaymentProcessorInterface;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\NullHostedFieldsPaymentProcessor;
use PayPlug\SyliusPayPlugPlugin\Upc\UnifiedApiPaymentCreator;
use PayPlug\SyliusPayPlugPlugin\Upc\UnifiedApiPaymentCreatorInterface;
use PayplugUnifiedCore\Contracts\PaymentRequestPayload;
use PayplugUnifiedCore\Dto\HostedFieldDto;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Output\PaymentOutput;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Bundle\PaymentBundle\Command\PaymentRequestHashAwareInterface;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProvider;
use Sylius\Bundle\PaymentBundle\Provider\PaymentRequestProviderInterface;
use Sylius\Component\Core\Model\AddressInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Currency\Model\CurrencyInterface;
use Sylius\Component\Locale\Model\LocaleInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface as BasePaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequest;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Drives the Shop API over HTTP, through the Sylius handlers, buses and transactions. Only the calls
 * to PayPlug are replaced.
 *
 * @group database
 */
final class ShopApiCardPaymentTest extends DatabaseTestCase
{
    private const TOKEN = 'hf_secret_123';

    private const CARD_PAYLOAD = ['hostedfields_token' => self::TOKEN, 'hostedfields_card_holder_name' => 'Jane Doe'];

    private const OTHER_CAPTURE = ['hosted_fields_created_at' => '2026-08-17T10:00:00+00:00', 'hosted_fields_payment_id' => 'pay_other'];

    private const HOSTED_FIELDS = [PayPlugGatewayFactory::HOSTED_FIELDS => true, PayPlugGatewayFactory::HF_IDENTIFIER => 'acct_1'];

    /** PostgreSQL SQLSTATE, then the MariaDB and MySQL error codes. */
    private const ROW_LOCKED_ERRORS = ['55P03', 1205, 3572];

    private const ENCRYPTION_KEY_VARIABLE = 'SYLIUS_PAYMENT_ENCRYPTION_KEY_PATH';

    private KernelBrowser $client;

    private string $encryptionKeyPath;

    private string $orderToken;

    private int $paymentId;

    protected function setUp(): void
    {
        $this->encryptionKeyPath = \sys_get_temp_dir() . '/payplug_test_key_' . \bin2hex(\random_bytes(4));
        KeyFactory::save(KeyFactory::generateEncryptionKey(), $this->encryptionKeyPath);
        $_SERVER[self::ENCRYPTION_KEY_VARIABLE] = $_ENV[self::ENCRYPTION_KEY_VARIABLE] = $this->encryptionKeyPath;

        parent::setUp();

        $client = self::getContainer()->get('test.client');
        self::assertInstanceOf(KernelBrowser::class, $client);
        $client->disableReboot();
        $this->client = $client;
    }

    protected function tearDown(): void
    {
        if (isset($this->paymentId)) {
            $this->connection->delete('sylius_payment_request', ['payment_id' => $this->paymentId]);
        }

        parent::tearDown();

        \unlink($this->encryptionKeyPath);
        unset($_SERVER[self::ENCRYPTION_KEY_VARIABLE], $_ENV[self::ENCRYPTION_KEY_VARIABLE]);
    }

    /**
     * @dataProvider provideRefusedRequests
     *
     * @param array<string, mixed> $gatewayConfig
     * @param array<string, mixed> $body
     */
    public function testARefusedCardTokenWritesNothing(array $gatewayConfig, array $body, string $propertyPath): void
    {
        $this->createOrder($gatewayConfig);
        $this->replacePaymentCreator(static fn () => self::fail('PayPlug must not be called.'));
        $before = $this->storedRows();

        $response = $this->post($body);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
        $violations = $this->decode($response)['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertSame([$propertyPath], \array_column($violations, 'propertyPath'));
        self::assertStringNotContainsString('card_submission', (string) $response->getContent());
        self::assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
        self::assertSame($before, $this->storedRows());
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}> */
    public static function provideRefusedRequests(): iterable
    {
        yield 'empty token' => [self::HOSTED_FIELDS, ['payload' => ['hostedfields_token' => '']], 'payload.hostedfields_token'];
        yield 'token of a wrong type' => [self::HOSTED_FIELDS, ['payload' => ['hostedfields_token' => [self::TOKEN]]], 'payload.hostedfields_token'];
        yield 'short name' => [self::HOSTED_FIELDS, ['payload' => ['hostedfields_card_holder_name' => 'Jo'] + self::CARD_PAYLOAD], 'payload.hostedfields_card_holder_name'];
        yield 'status action' => [self::HOSTED_FIELDS, ['action' => 'status'], 'action'];
        yield 'method without Hosted Fields' => [[], [], 'payload'];
        yield 'with a card choice' => [self::HOSTED_FIELDS, ['payload' => ['payplug_card_choice' => 'other'] + self::CARD_PAYLOAD], 'payload.payplug_card_choice'];
        yield 'with the integrated payment marker' => [self::HOSTED_FIELDS, ['payload' => ['integrated_payment' => true] + self::CARD_PAYLOAD], 'payload.integrated_payment'];
        yield 'with an unknown key' => [self::HOSTED_FIELDS, ['payload' => ['foo' => 'bar'] + self::CARD_PAYLOAD], 'payload.foo'];
        yield 'integrated payment marker other than true' => [[PayPlugGatewayFactory::INTEGRATED_PAYMENT => true], ['payload' => ['integrated_payment' => 'true']], 'payload.integrated_payment'];
        yield 'integrated payment marker on a redirected method' => [[], ['payload' => ['integrated_payment' => true]], 'payload.integrated_payment'];
        yield 'integrated payment with an amount' => [[PayPlugGatewayFactory::INTEGRATED_PAYMENT => true], ['payload' => ['integrated_payment' => true, 'amount' => 1]], 'payload.amount'];
    }

    /** The card fields are only read when the payment request is created. */
    public function testCardFieldsAreRefusedInTheUpdateOfAPaymentRequest(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $payment = $this->entityManager->find(PaymentInterface::class, $this->paymentId);
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $method = $payment->getMethod();
        self::assertNotNull($method);
        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setAction(PaymentRequestInterface::ACTION_CAPTURE);
        $this->entityManager->persist($paymentRequest);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->replacePaymentCreator(static fn () => self::fail('PayPlug must not be called.'));
        $before = $this->storedRows();

        $this->client->request(
            'PUT',
            '/api/v2/shop/payment-requests/' . $paymentRequest->getId(),
            server: ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json', 'HTTP_HOST' => $this->suffix . '.test'],
            content: \json_encode(['payload' => self::CARD_PAYLOAD], \JSON_THROW_ON_ERROR),
        );
        $response = $this->client->getResponse();

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
        $violations = $this->decode($response)['violations'] ?? null;
        self::assertIsArray($violations);
        self::assertEqualsCanonicalizing(['payload.hostedfields_token', 'payload.hostedfields_card_holder_name'], \array_column($violations, 'propertyPath'));
        self::assertStringNotContainsString(self::TOKEN, (string) $response->getContent());
        self::assertSame($before, $this->storedRows());
    }

    public function testAnOrderOfAnotherCustomerAnswersTheSameWhateverTheCardFields(): void
    {
        $this->createOrder(self::HOSTED_FIELDS, ofARegisteredCustomer: true);
        $before = $this->storedRows();

        $answers = [];
        foreach ([null, self::CARD_PAYLOAD, ['hostedfields_token' => '']] as $payload) {
            $response = $this->post(['payload' => $payload]);
            $answers[] = [$response->getStatusCode(), $this->decode($response)['detail'] ?? null];
        }

        self::assertSame(\array_fill(0, 3, [Response::HTTP_NOT_FOUND, 'Payment not found.']), $answers);
        self::assertSame($before, $this->storedRows());
    }

    public function testACardTokenIsCapturedAndKeptNowhere(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $sentTokens = [];
        $this->replacePaymentCreator(static function (HostedFieldDto $dto) use (&$sentTokens): PaymentOutput {
            $sentTokens[] = $dto->hfToken;

            return new PaymentOutput(201, '{"id":"pay_1","execCode":"0001","operationIds":["op_1"]}', null, '<form>3ds</form>', null);
        });

        $response = $this->post();

        self::assertSame(Response::HTTP_CREATED, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([self::TOKEN], $sentTokens);
        $created = $this->decode($response);
        self::assertSame('completed', $created['state']);
        self::assertSame(['redirect_html' => '<form>3ds</form>'], $created['responseData']);

        $this->client->request('GET', '/api/v2/shop/payment-requests/' . $created['hash'], server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        foreach ([$response, $this->client->getResponse()] as $answer) {
            self::assertStringNotContainsString('hostedfields_', (string) $answer->getContent());
            self::assertStringNotContainsString(self::TOKEN, (string) $answer->getContent());
        }
        $details = $this->storedDetails();
        self::assertArrayNotHasKey('hosted_fields_token', $details);
        self::assertSame('pay_1', $details['hosted_fields_payment_id']);
        self::assertStringNotContainsString(self::TOKEN, \json_encode($this->storedPayloads(), \JSON_THROW_ON_ERROR));

        $replay = $this->post(['payload' => ['hostedfields_token' => 'hf_other'] + self::CARD_PAYLOAD]);

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $replay->getStatusCode());
        self::assertSame([self::TOKEN], $sentTokens);
    }

    public function testATokenPayplugRefusesIsDroppedAndAnotherOneCanBeSent(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $this->replacePaymentCreator(static fn (HostedFieldDto $dto): PaymentOutput => self::TOKEN === $dto->hfToken
            ? throw new ApiException('Unified API payment creation request failed with HTTP status 400.', 400)
            : new PaymentOutput(201, '{"id":"pay_2","execCode":"0001"}', null, '<form>3ds</form>', null));

        $refused = $this->decode($this->post());

        self::assertSame('failed', $refused['state']);
        self::assertSame('new', $this->storedPaymentState());
        self::assertArrayNotHasKey('hosted_fields_token', $this->storedDetails());

        $accepted = $this->decode($this->post(['payload' => ['hostedfields_token' => 'hf_other'] + self::CARD_PAYLOAD]));

        self::assertSame('completed', $accepted['state']);
        self::assertSame('pay_2', $this->storedDetails()['hosted_fields_payment_id']);
    }

    public function testWhenStoringTheCardFieldsFails_thePaymentRequestIsRolledBack(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        self::getContainer()->set(NullHostedFieldsPaymentProcessor::class, new class() implements HostedFieldsPaymentProcessorInterface {
            public function process(PaymentInterface $payment, HostedFieldsCaptureData $captureData): void
            {
                $payment->setDetails(['hosted_fields_token' => $captureData->hfToken]);

                throw new \RuntimeException('The card fields cannot be stored.');
            }
        });
        $this->replacePaymentCreator(static fn () => self::fail('PayPlug must not be called.'));
        $before = $this->storedRows();

        $response = $this->post();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame($before, $this->storedRows());
    }

    /**
     * The capture runs in a second transaction: what the first one stored survives its rollback, and
     * the payment can still be paid with another token.
     */
    public function testWhenTheCaptureCrashes_theOrderStaysPayable(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $this->replacePaymentCreator(static fn () => throw new \RuntimeException('Unexpected failure.'));

        $response = $this->post();

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame([['state' => 'new']], $this->connection->fetchAllAssociative('SELECT state FROM sylius_payment_request WHERE payment_id = ?', [$this->paymentId]));
        self::assertSame('new', $this->storedPaymentState());
        self::assertStringNotContainsString(self::TOKEN, \json_encode($this->storedPayloads(), \JSON_THROW_ON_ERROR));
        self::assertSame(self::TOKEN, $this->storedDetails()['hosted_fields_token']);
        self::assertArrayNotHasKey('hosted_fields_created_at', $this->storedDetails());
    }

    /**
     * The other capture commits after this request has read the payment, and before it checks that no
     * attempt is in progress.
     */
    public function testACardTokenNeverOverwritesACaptureThatEndsMeanwhile(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $this->replacePaymentCreator(static fn () => self::fail('PayPlug must not be called.'));
        $otherConnection = $this->otherConnection();
        $userContext = $this->createMock(UserContextInterface::class);
        $userContext->expects(self::once())->method('getUser')->willReturnCallback(function () use ($otherConnection): ?UserInterface {
            $this->endAnotherCapture($otherConnection);

            return null;
        });
        self::getContainer()->set('sylius_api.context.user.token_based', $userContext);

        $response = $this->post();
        $otherConnection->close();

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string) $response->getContent());
        $this->assertOnlyTheOtherCaptureIsStored();
        self::assertSame(0, $this->fetchInt('SELECT COUNT(*) FROM sylius_payment_request WHERE payment_id = ?', [$this->paymentId]));
    }

    /** The other capture commits after the token of this request is stored, and before its capture. */
    public function testACaptureNeverChargesAPaymentAnotherCaptureCreatedMeanwhile(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $this->replacePaymentCreator(static fn () => self::fail('PayPlug must not be called.'));
        $payment = $this->entityManager->find(PaymentInterface::class, $this->paymentId);
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $payment->setDetails(['hosted_fields_token' => self::TOKEN]);
        $method = $payment->getMethod();
        self::assertNotNull($method);
        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setAction(PaymentRequestInterface::ACTION_CAPTURE);
        $this->entityManager->persist($paymentRequest);
        $this->entityManager->flush();
        $otherConnection = $this->otherConnection();
        $this->endAnotherCapture($otherConnection);
        $otherConnection->close();

        $bus = self::getContainer()->get('sylius.payment_request.command_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new CaptureHostedPaymentRequest($paymentRequest->getId()));

        self::assertSame(PaymentRequestInterface::STATE_COMPLETED, $paymentRequest->getState());
        $this->assertOnlyTheOtherCaptureIsStored();
    }

    public function testThePaymentStaysLockedWhileItsCardTokenIsStoredThenCaptured(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $otherConnection = $this->otherConnection();
        $locked = [];
        $recordLock = function (string $step) use (&$locked, $otherConnection): void {
            $locked[$step] = $this->cannotLockThePayment($otherConnection);
        };
        self::getContainer()->set(NullHostedFieldsPaymentProcessor::class, new class($recordLock) implements HostedFieldsPaymentProcessorInterface {
            public function __construct(private \Closure $recordLock)
            {
            }

            public function process(PaymentInterface $payment, HostedFieldsCaptureData $captureData): void
            {
                ($this->recordLock)('stored');
                $payment->setDetails(['hosted_fields_token' => $captureData->hfToken]);
            }
        });
        $this->replacePaymentCreator(static function () use ($recordLock): PaymentOutput {
            $recordLock('captured');

            return new PaymentOutput(201, '{"id":"pay_1","execCode":"0001"}', null, '<form>3ds</form>', null);
        });

        self::assertSame(Response::HTTP_CREATED, $this->post()->getStatusCode());

        self::assertSame(['stored' => true, 'captured' => true], $locked);
        self::assertFalse($this->cannotLockThePayment($otherConnection));
        $otherConnection->close();
    }

    /** A notification locks the order and the payment: a capture locks both rows too. */
    public function testTheOrderAndThePaymentStayLockedWhileACardTokenIsStoredThenCaptured(): void
    {
        $this->createOrder(self::HOSTED_FIELDS);
        $otherConnection = $this->otherConnection();
        $locked = [];
        $recordLocks = function (string $step) use (&$locked, $otherConnection): void {
            $locked[$step] = ['order' => $this->cannotLockTheOrder($otherConnection), 'payment' => $this->cannotLockThePayment($otherConnection)];
        };
        self::getContainer()->set(NullHostedFieldsPaymentProcessor::class, new class($recordLocks) implements HostedFieldsPaymentProcessorInterface {
            public function __construct(private \Closure $recordLocks)
            {
            }

            public function process(PaymentInterface $payment, HostedFieldsCaptureData $captureData): void
            {
                ($this->recordLocks)('stored');
                $payment->setDetails(['hosted_fields_token' => $captureData->hfToken]);
            }
        });
        $this->replacePaymentCreator(static function () use ($recordLocks): PaymentOutput {
            $recordLocks('captured');

            return new PaymentOutput(201, '{"id":"pay_1","execCode":"0001"}', null, '<form>3ds</form>', null);
        });

        self::assertSame(Response::HTTP_CREATED, $this->post()->getStatusCode());

        $bothLocked = ['order' => true, 'payment' => true];
        self::assertSame(['stored' => $bothLocked, 'captured' => $bothLocked], $locked);
        self::assertFalse($this->cannotLockTheOrder($otherConnection));
        $otherConnection->close();
    }

    public function testAnIntegratedPaymentIsCreatedOnceUnderALockOnThePayment(): void
    {
        $this->createOrder([PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]);
        $otherConnection = $this->otherConnection();
        $created = [];
        $lockedOut = null;
        $payplugPayment = PayplugPayment::fromAttributes(['id' => 'pay_' . $this->suffix, 'is_live' => false, 'is_paid' => false, 'amount' => 1000, 'currency' => 'EUR', 'failure' => null]);
        $payplugClient = $this->createMock(PayPlugApiClientInterface::class);
        $payplugClient->method('getAccount')->willReturn(['configuration' => ['min_amounts' => ['EUR' => 100], 'max_amounts' => ['EUR' => 100_000]]]);
        $payplugClient->method('retrieve')->with('pay_' . $this->suffix)->willReturn($payplugPayment);
        $payplugClient->method('createPayment')->willReturnCallback(
            function (array $data) use (&$created, &$lockedOut, $otherConnection, $payplugPayment): PayplugPayment {
                $created[] = $data;
                $lockedOut = $this->cannotLockThePayment($otherConnection);

                return $payplugPayment;
            },
        );
        $this->replaceApiClient($payplugClient);
        $body = ['payload' => ['integrated_payment' => true]];

        $first = $this->decode($this->post($body));
        $second = $this->decode($this->post($body));
        $otherConnection->close();

        self::assertSame('completed', $first['state'], \json_encode($first, \JSON_THROW_ON_ERROR));
        self::assertSame(['payment_id' => 'pay_' . $this->suffix, 'is_live' => false], $first['responseData']);
        self::assertSame(['payment_id' => 'pay_' . $this->suffix, 'is_live' => false, 'retry' => true], $second['responseData']);
        self::assertCount(1, $created);
        self::assertSame(1000, $created[0]['amount']);
        self::assertSame('EUR', $created[0]['currency']);
        self::assertSame('INTEGRATED_PAYMENT', $created[0]['integration']);
        self::assertTrue($lockedOut);
        self::assertSame('pay_' . $this->suffix, $this->storedDetails()['payment_id']);
    }

    /** The capture that replaces the PayPlug payment commits while this notification is being read. */
    public function testTheNotificationOfAReplacedPaymentNeverOverwritesTheNewOne(): void
    {
        $this->createOrder([PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]);
        $replaced = 'pay_old_' . $this->suffix;
        $current = ['payment_id' => 'pay_new_' . $this->suffix, 'status' => 'created', 'integration' => 'INTEGRATED_PAYMENT'];
        $this->connection->update('sylius_payment', ['details' => \json_encode(['payment_id' => $replaced, 'status' => 'created'], \JSON_THROW_ON_ERROR)], ['id' => $this->paymentId]);
        $otherConnection = $this->otherConnection();
        $payplugClient = $this->createMock(PayPlugApiClientInterface::class);
        $payplugClient->method('treat')->willReturnCallback(function () use ($otherConnection, $current, $replaced): PayplugPayment {
            $otherConnection->update('sylius_payment', ['details' => \json_encode($current, \JSON_THROW_ON_ERROR)], ['id' => $this->paymentId]);

            return PayplugPayment::fromAttributes(['id' => $replaced, 'is_paid' => false, 'failure' => ['code' => 'aborted', 'message' => '']]);
        });
        $this->replaceApiClient($payplugClient);

        $this->client->request(
            'POST',
            '/payment-methods/case_' . $this->suffix,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_HOST' => $this->suffix . '.test'],
            content: \json_encode(['id' => $replaced, 'object' => 'payment', 'metadata' => ['order_number' => 'N' . $this->suffix]], \JSON_THROW_ON_ERROR),
        );
        $otherConnection->close();

        self::assertTrue($this->client->getResponse()->isSuccessful());
        self::assertEquals($current, $this->storedDetails());
        self::assertSame('new', $this->storedPaymentState());
        self::assertSame('completed', $this->connection->fetchOne('SELECT state FROM sylius_payment_request WHERE payment_id = ?', [$this->paymentId]));
    }

    /**
     * Another request completes the payment after this one has read it, and before it gets the lock. On
     * MySQL and MariaDB, a plain read keeps showing the payment as it was before, until this transaction
     * ends.
     */
    public function testAStatusRequestThatWaitedForAnotherWriterAppliesNothingAgain(): void
    {
        $this->createOrder([PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]);
        $payplugId = 'pay_' . $this->suffix;
        $this->connection->update('sylius_payment', ['details' => \json_encode(['payment_id' => $payplugId, 'status' => 'created'], \JSON_THROW_ON_ERROR)], ['id' => $this->paymentId]);
        $hash = $this->createStatusPaymentRequest();

        $otherConnection = $this->otherConnection();
        $paymentRequests = self::getContainer()->get('sylius.repository.payment_request');
        self::assertInstanceOf(PaymentRequestRepositoryInterface::class, $paymentRequests);
        $provider = $this->createMock(PaymentRequestProviderInterface::class);
        $provider->method('provide')->willReturnCallback(function (PaymentRequestHashAwareInterface $command) use ($paymentRequests, $otherConnection, $payplugId): PaymentRequestInterface {
            $paymentRequest = (new PaymentRequestProvider($paymentRequests))->provide($command);
            $payment = $paymentRequest->getPayment();
            self::assertInstanceOf(PaymentInterface::class, $payment);
            self::assertSame(['new', 'awaiting_payment'], [$payment->getState(), $payment->getOrder()?->getPaymentState()]);
            $this->completeThePayment($otherConnection, $payplugId);

            return $paymentRequest;
        });
        self::getContainer()->set('sylius.provider.payment_request', $provider);
        $payplugClient = $this->createMock(PayPlugApiClientInterface::class);
        $payplugClient->method('retrieve')->with($payplugId)
            ->willReturn(PayplugPayment::fromAttributes(['id' => $payplugId, 'is_live' => false, 'is_paid' => true, 'created_at' => 1_790_000_000, 'failure' => null]));
        $this->replaceApiClient($payplugClient);
        $completions = 0;
        $eventDispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);
        $eventDispatcher->addListener('workflow.sylius_payment.completed.complete', static function () use (&$completions): void {
            ++$completions;
        });

        $bus = self::getContainer()->get('sylius.payment_request.command_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $bus->dispatch(new StatusPaymentRequest($hash));
        $otherConnection->close();

        self::assertSame('completed', $this->storedPaymentState());
        self::assertSame(0, $completions, 'The payment was completed a second time.');
        $details = $this->storedDetails();
        self::assertSame('captured', $details['status']);
        self::assertSame($payplugId, $details['payment_id']);
        self::assertTrue($details['written_by_the_other_request']);
        self::assertEquals(
            ['payment_state' => 'paid', 'updated_at' => '2026-01-01 00:00:00'],
            $this->connection->fetchAssociative('SELECT payment_state, updated_at FROM sylius_order WHERE token_value = ?', [$this->orderToken]),
        );
        self::assertSame(
            ['completed'],
            $this->connection->fetchFirstColumn('SELECT state FROM sylius_payment_request WHERE payment_id = ?', [$this->paymentId]),
        );
    }

    private function createStatusPaymentRequest(): ?string
    {
        $payment = $this->entityManager->find(PaymentInterface::class, $this->paymentId);
        self::assertInstanceOf(PaymentInterface::class, $payment);
        $method = $payment->getMethod();
        self::assertNotNull($method);
        $paymentRequest = new PaymentRequest($payment, $method);
        $paymentRequest->setAction(PaymentRequestInterface::ACTION_STATUS);
        $this->entityManager->persist($paymentRequest);
        $this->entityManager->flush();
        // A worker, or a new HTTP request, starts with nothing loaded.
        $this->entityManager->clear();

        return $paymentRequest->getId();
    }

    private function completeThePayment(Connection $connection, string $payplugId): void
    {
        $connection->transactional(function (Connection $connection) use ($payplugId): void {
            $connection->update('sylius_order', ['payment_state' => 'paid', 'updated_at' => '2026-01-01 00:00:00'], ['token_value' => $this->orderToken]);
            $connection->update('sylius_payment', [
                'state' => 'completed',
                'details' => \json_encode(['payment_id' => $payplugId, 'status' => 'captured', 'written_by_the_other_request' => true], \JSON_THROW_ON_ERROR),
            ], ['id' => $this->paymentId]);
        });
    }

    private function otherConnection(): Connection
    {
        return DriverManager::getConnection($this->connection->getParams());
    }

    private function endAnotherCapture(Connection $connection): void
    {
        $connection->update('sylius_payment', ['details' => \json_encode(self::OTHER_CAPTURE, \JSON_THROW_ON_ERROR)], ['id' => $this->paymentId]);
    }

    private function assertOnlyTheOtherCaptureIsStored(): void
    {
        self::assertEquals(self::OTHER_CAPTURE, $this->storedDetails());
    }

    private function cannotLockThePayment(Connection $connection): bool
    {
        return $this->cannotLock($connection, 'SELECT id FROM sylius_payment WHERE id = ? FOR UPDATE NOWAIT', $this->paymentId);
    }

    private function cannotLockTheOrder(Connection $connection): bool
    {
        return $this->cannotLock($connection, 'SELECT id FROM sylius_order WHERE token_value = ? FOR UPDATE NOWAIT', $this->orderToken);
    }

    private function cannotLock(Connection $connection, string $lockQuery, int|string $id): bool
    {
        try {
            $connection->fetchAllAssociative($lockQuery, [$id]);
        } catch (DriverException $e) {
            self::assertContains($this->isPostgreSql() ? $e->getSQLState() : $e->getCode(), self::ROW_LOCKED_ERRORS, $e->getMessage());

            return true;
        }

        return false;
    }

    /** @param \Closure(HostedFieldDto): PaymentOutput $create */
    private function replacePaymentCreator(\Closure $create): void
    {
        self::getContainer()->set(UnifiedApiPaymentCreator::class, new class($create) implements UnifiedApiPaymentCreatorInterface {
            public function __construct(private \Closure $create)
            {
            }

            public function createPayment(PaymentRequestPayload $dto, BasePaymentMethodInterface $method): PaymentOutput
            {
                return ($this->create)($dto);
            }
        });
    }

    private function replaceApiClient(PayPlugApiClientInterface $client): void
    {
        $factory = $this->createMock(PayPlugApiClientFactoryInterface::class);
        $factory->method('createForPaymentMethod')->willReturn($client);
        self::getContainer()->set(PayPlugApiClientFactoryInterface::class, $factory);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body = []): Response
    {
        $this->client->request(
            'POST',
            \sprintf('/api/v2/shop/orders/%s/payment-requests', $this->orderToken),
            server: ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json', 'HTTP_HOST' => $this->suffix . '.test'],
            content: \json_encode($body + [
                'paymentId' => $this->paymentId,
                'paymentMethodCode' => 'case_' . $this->suffix,
                'action' => 'capture',
                'payload' => self::CARD_PAYLOAD,
            ], \JSON_THROW_ON_ERROR),
        );

        return $this->client->getResponse();
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = \json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /** @return array<string, mixed> */
    private function storedRows(): array
    {
        return [
            'order' => $this->connection->fetchAssociative('SELECT * FROM sylius_order WHERE token_value = ?', [$this->orderToken]),
            'payment' => $this->connection->fetchAssociative('SELECT * FROM sylius_payment WHERE id = ?', [$this->paymentId]),
            'requests' => $this->connection->fetchAllAssociative('SELECT * FROM sylius_payment_request WHERE payment_id = ?', [$this->paymentId]),
        ];
    }

    private function storedPaymentState(): string
    {
        return (string) $this->connection->fetchOne('SELECT state FROM sylius_payment WHERE id = ?', [$this->paymentId]);
    }

    /** @return array<string, mixed> */
    private function storedDetails(): array
    {
        $details = $this->connection->fetchOne('SELECT details FROM sylius_payment WHERE id = ?', [$this->paymentId]);
        self::assertIsString($details);
        /** @var array<string, mixed> $decoded */
        $decoded = \json_decode($details, true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /** @return list<mixed> */
    private function storedPayloads(): array
    {
        $doctrine = self::getContainer()->get('doctrine');
        \assert($doctrine instanceof \Doctrine\Persistence\ManagerRegistry);
        $entityManager = $doctrine->resetManager();
        $requests = $entityManager->getRepository(PaymentRequestInterface::class)->findBy(['payment' => $this->paymentId]);
        self::assertNotSame([], $requests);

        return \array_map(static fn (PaymentRequestInterface $request): mixed => $request->getPayload(), $requests);
    }

    /** @param array<string, mixed> $gatewayConfig */
    private function createOrder(array $gatewayConfig, bool $ofARegisteredCustomer = false): void
    {
        $channel = $this->createChannel();
        $paymentMethod = $this->createPayplugPaymentMethod($gatewayConfig, $channel);
        $this->createCustomer();
        $customer = $this->entityManager->getRepository(CustomerInterface::class)->findOneBy(['email' => \sprintf('case-%s@example.com', $this->suffix)]);
        self::assertInstanceOf(CustomerInterface::class, $customer);
        if ($ofARegisteredCustomer) {
            $this->createShopUser($customer);
        }

        $this->orderToken = 'token_' . $this->suffix;
        /** @var OrderInterface $order */
        $order = $this->factory('sylius.factory.order')->createNew();
        $order->setTokenValue($this->orderToken);
        $order->setNumber('N' . $this->suffix);
        $order->setChannel($channel);
        $order->setCurrencyCode('EUR');
        $order->setLocaleCode('fr_FR');
        $ofARegisteredCustomer ? $order->setCustomerWithAuthorization($customer) : $order->setCustomer($customer);
        $order->setBillingAddress($this->createAddress());
        $order->setShippingAddress($this->createAddress());
        $order->setCheckoutState('completed');
        $order->setPaymentState('awaiting_payment');
        $order->setState('new');
        $this->persist($order, 'sylius_order');

        /** @var PaymentInterface $payment */
        $payment = $this->factory('sylius.factory.payment')->createNew();
        $payment->setState(PaymentInterface::STATE_NEW);
        $payment->setCurrencyCode('EUR');
        $payment->setAmount(1000);
        $payment->setMethod($paymentMethod);
        $order->addPayment($payment);
        $this->paymentId = $this->persist($payment, 'sylius_payment');
        $this->entityManager->clear();
    }

    private function createChannel(): ChannelInterface
    {
        $currency = $this->entityManager->getRepository(CurrencyInterface::class)->findOneBy(['code' => 'EUR']);
        if (null === $currency) {
            /** @var CurrencyInterface $currency */
            $currency = $this->factory('sylius.factory.currency')->createNew();
            $currency->setCode('EUR');
            $this->persist($currency, 'sylius_currency');
        }
        $locale = $this->entityManager->getRepository(LocaleInterface::class)->findOneBy(['code' => 'fr_FR']);
        if (null === $locale) {
            /** @var LocaleInterface $locale */
            $locale = $this->factory('sylius.factory.locale')->createNew();
            $locale->setCode('fr_FR');
            $this->persist($locale, 'sylius_locale');
        }

        /** @var ChannelInterface $channel */
        $channel = $this->factory('sylius.factory.channel')->createNew();
        $channel->setCode('CH_' . $this->suffix);
        $channel->setName('Channel');
        $channel->setHostname($this->suffix . '.test');
        $channel->setEnabled(true);
        $channel->setTaxCalculationStrategy('order_items_based');
        $channel->setBaseCurrency($currency);
        $channel->setDefaultLocale($locale);
        $channel->addCurrency($currency);
        $channel->addLocale($locale);
        $this->persist($channel, 'sylius_channel');

        return $channel;
    }

    /** @param array<string, mixed> $config */
    private function createPayplugPaymentMethod(array $config, ChannelInterface $channel): PaymentMethodInterface
    {
        /** @var GatewayConfigInterface $gatewayConfig */
        $gatewayConfig = $this->factory('sylius.factory.gateway_config')->createNew();
        $gatewayConfig->setFactoryName(PayPlugGatewayFactory::FACTORY_NAME);
        $gatewayConfig->setGatewayName('case_' . $this->suffix);
        $gatewayConfig->setConfig($config);
        $this->persist($gatewayConfig, 'sylius_gateway_config');

        /** @var PaymentMethodInterface $paymentMethod */
        $paymentMethod = $this->factory('sylius.factory.payment_method')->createNew();
        $paymentMethod->setCode('case_' . $this->suffix);
        $paymentMethod->setGatewayConfig($gatewayConfig);
        $paymentMethod->setEnabled(true);
        $paymentMethod->addChannel($channel);
        $this->persist($paymentMethod, 'sylius_payment_method');

        return $paymentMethod;
    }

    private function createShopUser(CustomerInterface $customer): void
    {
        /** @var ShopUserInterface $user */
        $user = $this->factory('sylius.factory.shop_user')->createNew();
        $user->setCustomer($customer);
        $user->setUsername($customer->getEmail());
        $user->setPassword('unused');
        $this->persist($user, 'sylius_shop_user');
    }

    private function createAddress(): AddressInterface
    {
        /** @var AddressInterface $address */
        $address = $this->factory('sylius.factory.address')->createNew();
        $address->setFirstName('Jane');
        $address->setLastName('Doe');
        $address->setStreet('1 rue de la Paix');
        $address->setPostcode('75002');
        $address->setCity('Paris');
        $address->setCountryCode('FR');
        $this->persist($address, 'sylius_address');

        return $address;
    }
}
