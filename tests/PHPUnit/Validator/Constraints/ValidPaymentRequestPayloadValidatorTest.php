<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Validator\Constraints;

use PayPlug\SyliusPayPlugPlugin\Checker\PayplugFeatureChecker;
use PayPlug\SyliusPayPlugPlugin\Checker\SavedCardAccessChecker;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureDataFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPayloadReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\CheckoutSessionReader;
use PayPlug\SyliusPayPlugPlugin\PaymentRequest\PaymentRequestPayloadReader;
use PayPlug\SyliusPayPlugPlugin\Validator\Constraints\ValidPaymentRequestPayload;
use PayPlug\SyliusPayPlugPlugin\Validator\Constraints\ValidPaymentRequestPayloadValidator;
use PHPUnit\Framework\MockObject\MockObject;
use Sylius\Bundle\ApiBundle\Command\Payment\AddPaymentRequest;
use Sylius\Bundle\ApiBundle\Command\Payment\UpdatePaymentRequest;
use Sylius\Bundle\ApiBundle\Context\UserContextInterface;
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\Repository\PaymentMethodRepositoryInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Component\Payment\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

final class ValidPaymentRequestPayloadValidatorTest extends ConstraintValidatorTestCase
{
    private PaymentMethodRepositoryInterface&MockObject $paymentMethodRepository;

    private PaymentRequestRepositoryInterface&MockObject $paymentRequestRepository;

    private RepositoryInterface&MockObject $payplugCardRepository;

    private PayplugFeatureChecker&MockObject $featureChecker;

    private UserContextInterface&MockObject $userContext;

    private RequestStack $requestStack;

    private CustomerInterface $customer;

    /** @var array<string, PaymentMethodInterface> */
    private array $methods = [];

    protected function createValidator(): ValidPaymentRequestPayloadValidator
    {
        $this->paymentMethodRepository = $this->createMock(PaymentMethodRepositoryInterface::class);
        $this->paymentMethodRepository->method('findOneBy')->willReturnCallback(
            fn (array $criteria): ?PaymentMethodInterface => $this->methods[$criteria['code']] ?? null,
        );
        $this->paymentRequestRepository = $this->createMock(PaymentRequestRepositoryInterface::class);
        $this->payplugCardRepository = $this->createMock(RepositoryInterface::class);
        $this->featureChecker = $this->createMock(PayplugFeatureChecker::class);
        $this->featureChecker->method('isOneClickEnabled')->willReturn(true);
        $this->userContext = $this->createMock(UserContextInterface::class);
        $this->customer = $this->createMock(CustomerInterface::class);
        $this->requestStack = new RequestStack();

        return new ValidPaymentRequestPayloadValidator(
            $this->paymentMethodRepository,
            $this->paymentRequestRepository,
            new PaymentRequestPayloadReader(),
            new SavedCardAccessChecker($this->payplugCardRepository, $this->featureChecker),
            new CheckoutSessionReader($this->requestStack),
            new HostedFieldsPayloadReader(new HostedFieldsCaptureDataFactory()),
            $this->userContext,
        );
    }

    public function testAnEmptyPayloadIsValid(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', null), new ValidPaymentRequestPayload());
        $this->validator->validate($this->addPaymentRequest('payplug', []), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testAnUnknownKeyIsAViolationOnItsPath(): void
    {
        $this->method('payplug_bancontact');

        $this->validator->validate($this->addPaymentRequest('payplug_bancontact', ['foo' => 'bar']), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.unknown_key')
            ->atPath('property.path.payload.foo')
            ->setCode('payload.unknown_key')
            ->assertRaised();
    }

    public function testEveryViolationIsReported(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => 1, 'oney_payment_choice' => 'oney_x4_with_fees']), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.invalid_value')
            ->atPath('property.path.payload.payplug_card_choice')
            ->setCode('payload.invalid_value')
            ->buildNextViolation('payplug_sylius_payplug_plugin.payload.unknown_key')
            ->atPath('property.path.payload.oney_payment_choice')
            ->setCode('payload.unknown_key')
            ->assertRaised();
    }

    public function testAPayloadThatIsNotAnObjectIsAViolationOnThePayload(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', 'payplug_card_choice=1'), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.invalid_type')
            ->atPath('property.path.payload')
            ->setCode('payload.invalid_type')
            ->assertRaised();
    }

    public function testOneyWithoutChoiceIsInvalidWithoutSession(): void
    {
        $this->method('payplug_oney');

        $this->validator->validate($this->addPaymentRequest('payplug_oney', null), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.oney_choice_required')
            ->atPath('property.path.payload.oney_payment_choice')
            ->setCode('payload.oney_choice_required')
            ->assertRaised();
    }

    public function testOneyWithoutChoiceIsLeftToTheSessionWhenOneIsAvailable(): void
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->requestStack->push($request);
        $this->method('payplug_oney');

        $this->validator->validate($this->addPaymentRequest('payplug_oney', null), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testAnOneyChoiceIsValid(): void
    {
        $this->method('payplug_oney');

        $this->validator->validate($this->addPaymentRequest('payplug_oney', ['oney_payment_choice' => 'oney_x4_with_fees']), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    /**
     * @dataProvider oneyChoicesOfferedByFeesFor
     */
    public function testAnOneyChoiceOfferedByTheMethodFeesForIsValid(string $feesFor, string $choice): void
    {
        $this->method('payplug_oney', ['fees_for' => $feesFor]);

        $this->validator->validate($this->addPaymentRequest('payplug_oney', ['oney_payment_choice' => $choice]), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function oneyChoicesOfferedByFeesFor(): iterable
    {
        yield 'fees for client' => ['client', 'oney_x3_with_fees'];
        yield 'fees for merchant' => ['merchant', 'oney_x3_without_fees'];
    }

    /**
     * @dataProvider oneyChoicesNotOfferedByFeesFor
     */
    public function testAnOneyChoiceNotOfferedByTheMethodFeesForIsAViolation(string $feesFor, string $choice): void
    {
        $this->method('payplug_oney', ['fees_for' => $feesFor]);

        $this->validator->validate($this->addPaymentRequest('payplug_oney', ['oney_payment_choice' => $choice]), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.invalid_value')
            ->atPath('property.path.payload.oney_payment_choice')
            ->setCode('payload.invalid_value')
            ->assertRaised();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function oneyChoicesNotOfferedByFeesFor(): iterable
    {
        yield 'without fees, fees for client' => ['client', 'oney_x3_without_fees'];
        yield 'with fees, fees for merchant' => ['merchant', 'oney_x4_with_fees'];
    }

    public function testACardChoiceWithoutAuthenticatedUserRequiresACustomer(): void
    {
        $this->method('payplug');
        $this->userContext->method('getUser')->willReturn(null);
        $this->payplugCardRepository->expects(self::never())->method('find');

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertCardViolation('payload.card_requires_customer');
    }

    public function testACardChoiceFromAnAdministratorRequiresACustomer(): void
    {
        $this->method('payplug');
        $this->userContext->method('getUser')->willReturn($this->createMock(AdminUserInterface::class));

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertCardViolation('payload.card_requires_customer');
    }

    public function testACardOfAnotherCustomerIsNotAvailable(): void
    {
        $method = $this->method('payplug');
        $this->authenticate();
        $card = (new Card())->setCustomer($this->createMock(CustomerInterface::class))->setPaymentMethod($method);
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertCardViolation('payload.card_not_available');
    }

    public function testACardOfAnotherMethodIsNotAvailable(): void
    {
        $this->method('payplug');
        $this->authenticate();
        $card = (new Card())->setCustomer($this->customer)->setPaymentMethod($this->createMock(PaymentMethodInterface::class));
        $this->payplugCardRepository->method('find')->with(5)->willReturn($card);

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertCardViolation('payload.card_not_available');
    }

    public function testAnUnknownCardIsNotAvailableWithTheSameCodeAsAForeignOne(): void
    {
        $this->method('payplug');
        $this->authenticate();
        $this->payplugCardRepository->method('find')->willReturn(null);

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertCardViolation('payload.card_not_available');
    }

    public function testACardIsNotAvailableWhenOneClickIsDisabledOnTheMethod(): void
    {
        $method = $this->method('payplug');
        $this->authenticate();
        $this->featureChecker = $this->createMock(PayplugFeatureChecker::class);
        $this->featureChecker->method('isOneClickEnabled')->willReturn(false);
        $this->validator = $this->createValidatorWithFeatureChecker($this->featureChecker);
        $this->validator->initialize($this->context);
        $this->payplugCardRepository->method('find')->willReturn((new Card())->setCustomer($this->customer)->setPaymentMethod($method));

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertCardViolation('payload.card_not_available');
    }

    public function testTheCustomersOwnCardIsValid(): void
    {
        $method = $this->method('payplug');
        $this->authenticate();
        $this->payplugCardRepository->method('find')->with(5)->willReturn((new Card())->setCustomer($this->customer)->setPaymentMethod($method));

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testANewCardChoiceNeedsNoCustomer(): void
    {
        $this->method('payplug');
        $this->userContext->method('getUser')->willReturn(null);

        $this->validator->validate($this->addPaymentRequest('payplug', ['payplug_card_choice' => 'other']), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testAnUpdateIsValidatedAgainstTheMethodOfTheExistingPaymentRequest(): void
    {
        $method = $this->method('payplug_wero');
        $payment = $this->createMock(PaymentInterface::class);
        $payment->method('getMethod')->willReturn($method);
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getMethod')->willReturn($method);
        $paymentRequest->method('getPayment')->willReturn($payment);
        $paymentRequest->method('getAction')->willReturn('capture');
        $this->paymentRequestRepository->method('find')->with('hash-1')->willReturn($paymentRequest);

        $this->validator->validate(new UpdatePaymentRequest('hash-1', ['payplug_card_choice' => '5']), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.unknown_key')
            ->atPath('property.path.payload.payplug_card_choice')
            ->setCode('payload.unknown_key')
            ->assertRaised();
    }

    public function testAnUnknownPaymentRequestHashIsLeftToSylius(): void
    {
        $this->paymentRequestRepository->method('find')->willReturn(null);

        $this->validator->validate(new UpdatePaymentRequest('hash-1', ['foo' => 'bar']), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testAnUnknownPaymentMethodCodeIsLeftToSylius(): void
    {
        $this->validator->validate($this->addPaymentRequest('unknown', ['foo' => 'bar']), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testAMethodOfAnotherGatewayIsNotValidatedByPayplug(): void
    {
        $this->method('offline');

        $this->validator->validate($this->addPaymentRequest('offline', ['foo' => 'bar']), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testAnActionThatDoesNotReadThePayloadIsNotValidated(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', ['foo' => 'bar'], 'status'), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testTheCaptureActionIsValidated(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', ['foo' => 'bar'], 'capture'), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.unknown_key')
            ->atPath('property.path.payload.foo')
            ->setCode('payload.unknown_key')
            ->assertRaised();
    }

    /**
     * The card fields of a new payment request are checked by the handler of the Shop API, once the
     * caller's access to the order is known.
     */
    public function testTheCardFieldsOfANewPaymentRequestAreLeftToItsHandler(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', [
            'hostedfields_token' => 'hf_1',
            'hostedfields_card_holder_name' => 'J',
            'hostedfields_foo' => ['bar'],
            'return_url' => 'https://front.example/return',
        ]), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    public function testTheOtherKeysOfACardFieldsPayloadAreStillValidated(): void
    {
        $this->method('payplug');

        $this->validator->validate($this->addPaymentRequest('payplug', ['hostedfields_token' => 'hf_1', 'foo' => 'bar']), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.unknown_key')
            ->atPath('property.path.payload.foo')
            ->setCode('payload.unknown_key')
            ->assertRaised();
    }

    public function testCardFieldsAreUnknownInTheUpdateOfAPaymentRequest(): void
    {
        $method = $this->method('payplug');
        $paymentRequest = $this->createMock(PaymentRequestInterface::class);
        $paymentRequest->method('getMethod')->willReturn($method);
        $paymentRequest->method('getAction')->willReturn('capture');
        $this->paymentRequestRepository->method('find')->with('hash-1')->willReturn($paymentRequest);

        $this->validator->validate(new UpdatePaymentRequest('hash-1', ['hostedfields_token' => 'hf_1']), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.unknown_key')
            ->atPath('property.path.payload.hostedfields_token')
            ->setCode('payload.unknown_key')
            ->assertRaised();
    }

    public function testTheIntegratedPaymentMarkerIsValidInTheIntegratedPaymentMode(): void
    {
        $this->method('payplug', [PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]);

        $this->validator->validate($this->addPaymentRequest('payplug', ['integrated_payment' => true]), new ValidPaymentRequestPayload());

        $this->assertNoViolation();
    }

    /**
     * @dataProvider provideModesWithoutIntegratedPayment
     *
     * @param array<string, mixed> $config
     */
    public function testTheIntegratedPaymentMarkerIsRefusedInAnotherMode(array $config): void
    {
        $this->method('payplug', $config);

        $this->validator->validate($this->addPaymentRequest('payplug', ['integrated_payment' => true]), new ValidPaymentRequestPayload());

        $this->buildViolation('payplug_sylius_payplug_plugin.payload.invalid_value')
            ->atPath('property.path.payload.integrated_payment')
            ->setCode('payload.invalid_value')
            ->assertRaised();
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function provideModesWithoutIntegratedPayment(): iterable
    {
        yield 'redirected' => [[]];
        yield 'Hosted Fields' => [[PayPlugGatewayFactory::HOSTED_FIELDS => true]];
        yield 'Hosted Fields chosen over Integrated Payment' => [[PayPlugGatewayFactory::HOSTED_FIELDS => true, PayPlugGatewayFactory::INTEGRATED_PAYMENT => true]];
    }

    private function createValidatorWithFeatureChecker(
        PayplugFeatureChecker $featureChecker,
    ): ValidPaymentRequestPayloadValidator {
        return new ValidPaymentRequestPayloadValidator(
            $this->paymentMethodRepository,
            $this->paymentRequestRepository,
            new PaymentRequestPayloadReader(),
            new SavedCardAccessChecker($this->payplugCardRepository, $featureChecker),
            new CheckoutSessionReader($this->requestStack),
            new HostedFieldsPayloadReader(new HostedFieldsCaptureDataFactory()),
            $this->userContext,
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function method(string $factoryName, array $config = []): PaymentMethodInterface
    {
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturn($config);
        $method = $this->createMock(PaymentMethodInterface::class);
        $method->method('getGatewayConfig')->willReturn($gatewayConfig);
        $this->methods[$factoryName] = $method;

        return $method;
    }

    private function authenticate(): void
    {
        $user = $this->createMock(ShopUserInterface::class);
        $user->method('getCustomer')->willReturn($this->customer);
        $this->userContext->method('getUser')->willReturn($user);
    }

    private function addPaymentRequest(string $methodCode, mixed $payload, ?string $action = null): AddPaymentRequest
    {
        return new AddPaymentRequest('order-token', 12, $methodCode, $action, $payload);
    }

    private function assertCardViolation(string $code): void
    {
        $this->buildViolation('payplug_sylius_payplug_plugin.' . $code)
            ->atPath('property.path.payload.payplug_card_choice')
            ->setCode($code)
            ->assertRaised();
    }
}
