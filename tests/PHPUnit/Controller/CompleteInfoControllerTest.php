<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Controller;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Checker\OneyCompleteInfoOwnershipChecker;
use PayPlug\SyliusPayPlugPlugin\Controller\CompleteInfoController;
use PayPlug\SyliusPayPlugPlugin\Handler\OneyCompleteInfoEmailHandler;
use PayPlug\SyliusPayPlugPlugin\Validator\OneyInvalidDataRetriever;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Address;
use Sylius\Component\Core\Model\Customer;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\Order;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\ShopUser;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Component\Core\Repository\CustomerRepositoryInterface;
use Sylius\Component\Order\Context\CartContextInterface;
use Sylius\Component\Order\Context\CartNotFoundException;
use Sylius\Component\Resource\Repository\RepositoryInterface;
use Sylius\Component\User\Canonicalizer\Canonicalizer;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class CompleteInfoControllerTest extends TestCase
{
    private const EMAIL_UNAVAILABLE = 'payplug_sylius_payplug_plugin.form.complete_info.email_unavailable';

    /** @var list<CustomerInterface> */
    private array $customers = [];

    private RepositoryInterface&MockObject $orderRepository;

    private CartContextInterface&MockObject $cartContext;

    private EntityManagerInterface&MockObject $entityManager;

    private Environment&MockObject $twig;

    private TokenStorage $tokenStorage;

    private ?FormView $renderedForm = null;

    private CompleteInfoController $controller;

    protected function setUp(): void
    {
        $customerRepository = $this->createMock(CustomerRepositoryInterface::class);
        $customerRepository->method('findOneBy')->willReturnCallback(fn (array $criteria): ?CustomerInterface => $this->findCustomer($criteria));
        $this->orderRepository = $this->createMock(RepositoryInterface::class);
        $this->cartContext = $this->createMock(CartContextInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->tokenStorage = new TokenStorage();
        $this->twig = $this->createMock(Environment::class);
        $this->twig->method('render')->willReturnCallback(function (string $view, array $parameters): string {
            $this->renderedForm = $parameters['form'];

            return '<form name="form"></form>';
        });
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $this->controller = new CompleteInfoController(
            new OneyInvalidDataRetriever(),
            $this->orderRepository,
            new OneyCompleteInfoOwnershipChecker(),
            new OneyCompleteInfoEmailHandler($customerRepository, new Canonicalizer()),
            $translator,
        );
        $this->controller->setContainer($this->container());
    }

    public function testGuestOwnerUpdatesEmailAndPhone(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->order($orderCustomer, phone: null);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->invoke($this->post(['email' => 'me@mail.com', 'phone' => '0612345678']));

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame('[]', $response->getContent());
        self::assertSame($orderCustomer, $order->getCustomer());
        self::assertSame('me@mail.com', $orderCustomer->getEmail());
        self::assertSame('0612345678', $order->getShippingAddress()?->getPhoneNumber());
        self::assertSame('0612345678', $order->getBillingAddress()?->getPhoneNumber());
    }

    public function testGuestOwnerUsesTheSessionCartWithoutTokenValue(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->order($orderCustomer);
        $this->givenSessionCart($order);
        $this->orderRepository->expects(self::never())->method('findOneBy');
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->invoke($this->post(['email' => 'me@mail.com'], tokenValue: null));

        self::assertSame('[]', $response->getContent());
        self::assertSame('me@mail.com', $orderCustomer->getEmail());
    }

    public function testLoggedInOwnerUpdatesEmail(): void
    {
        $user = $this->loggedInAs('me+1@mail.com');
        $order = $this->order($user->getCustomer());
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->invoke($this->post(['email' => 'me@mail.com']));

        self::assertSame('[]', $response->getContent());
        self::assertSame($user->getCustomer(), $order->getCustomer());
        self::assertSame('me@mail.com', $user->getCustomer()?->getEmail());
    }

    public function testOwnEmailResubmittedIsAccepted(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->order($orderCustomer);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->invoke($this->post(['email' => 'me+1@mail.com']));

        self::assertSame('[]', $response->getContent());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    public function testReturningGuestEmailMovesTheGuestOrderToThatGuestCustomer(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $returningGuest = $this->customer('me@mail.com');
        $order = $this->order($orderCustomer);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->invoke($this->post(['email' => 'me@mail.com']));

        self::assertSame('[]', $response->getContent());
        self::assertSame($returningGuest, $order->getCustomer());
    }

    public function testOwnerGetsThePopin(): void
    {
        $order = $this->order($this->customer('me+1@mail.com'));
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);

        $response = $this->invoke(Request::create('/fr/payplug/oney_complete_info?tokenValue=order_token_1'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNotNull($this->renderedForm);
        self::assertArrayHasKey('email', $this->renderedForm->children);
    }

    public function testEmailOfACustomerWithAccountIsRefusedAndTheOrderKeepsItsCustomer(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $this->customer('other@mail.com', withAccount: true);
        $order = $this->order($orderCustomer);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        $response = $this->invoke($this->post(['email' => 'other@mail.com']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame([self::EMAIL_UNAVAILABLE], $this->renderedEmailErrors());
        self::assertSame($orderCustomer, $order->getCustomer());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    public function testEmailDifferingOnlyByCaseIsRefused(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $this->customer('other@mail.com', withAccount: true);
        $order = $this->order($orderCustomer);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        $response = $this->invoke($this->post(['email' => 'Other@mail.com']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame($orderCustomer, $order->getCustomer());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    public function testLoggedInOwnerIsRefusedTheEmailOfAnotherCustomer(): void
    {
        $user = $this->loggedInAs('me+1@mail.com');
        $this->customer('other@mail.com');
        $order = $this->order($user->getCustomer());
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        $response = $this->invoke($this->post(['email' => 'other@mail.com']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame([self::EMAIL_UNAVAILABLE], $this->renderedEmailErrors());
        self::assertSame($user->getCustomer(), $order->getCustomer());
        self::assertSame('me+1@mail.com', $user->getCustomer()?->getEmail());
    }

    public function testRefusedEmailLeavesThePhoneNumbersOfTheSameSubmissionUnwritten(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $this->customer('other@mail.com', withAccount: true);
        $order = $this->order($orderCustomer, phone: null);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        $response = $this->invoke($this->post(['email' => 'other@mail.com', 'phone' => '0612345678']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertNull($order->getShippingAddress()?->getPhoneNumber());
        self::assertNull($order->getBillingAddress()?->getPhoneNumber());
    }

    public function testMalformedEmailIsRefusedWithoutWriting(): void
    {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->order($orderCustomer);
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        $response = $this->invoke($this->post(['email' => 'not-an-email']));

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode());
        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    public function testGuestOrderOfAnotherSessionIsDenied(): void
    {
        $orderCustomer = $this->customer('owner+1@mail.com');
        $order = $this->order($orderCustomer, 'order_token_owner');
        $this->givenSessionCart($this->order($this->customer('visitor@mail.com'), 'order_token_visitor'));
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');
        $this->twig->expects(self::never())->method('render');

        try {
            $this->invoke($this->post(['email' => 'new@mail.com'], 'order_token_owner'));
            self::fail('Expected an AccessDeniedException.');
        } catch (AccessDeniedException) {
        }

        self::assertSame('owner+1@mail.com', $orderCustomer->getEmail());
    }

    public function testGuestOrderOfAnotherSessionIsDeniedOnGet(): void
    {
        $order = $this->order($this->customer('owner+1@mail.com'), 'order_token_owner');
        $this->givenSessionCart($this->order($this->customer('visitor@mail.com'), 'order_token_visitor'));
        $this->givenOrderForToken($order);
        $this->twig->expects(self::never())->method('render');

        $this->expectException(AccessDeniedException::class);

        $this->invoke(Request::create('/fr/payplug/oney_complete_info?tokenValue=order_token_owner'));
    }

    public function testOrderOfACustomerWithAccountIsDeniedToAnotherSession(): void
    {
        $orderCustomer = $this->customer('owner+1@mail.com', withAccount: true);
        $order = $this->order($orderCustomer, 'order_token_owner');
        $this->givenSessionCart($this->order($this->customer('visitor@mail.com'), 'order_token_visitor'));
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        try {
            $this->invoke($this->post(['email' => 'new@mail.com'], 'order_token_owner'));
            self::fail('Expected an AccessDeniedException.');
        } catch (AccessDeniedException) {
        }

        self::assertSame('owner+1@mail.com', $orderCustomer->getEmail());
    }

    public function testOrderOfACustomerWithAccountIsDeniedToAnotherLoggedInCustomer(): void
    {
        $this->loggedInAs('visitor@mail.com');
        $orderCustomer = $this->customer('owner+1@mail.com', withAccount: true);
        $order = $this->order($orderCustomer, 'order_token_owner');
        $this->givenSessionCart($order);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');

        try {
            $this->invoke($this->post(['email' => 'new@mail.com'], 'order_token_owner'));
            self::fail('Expected an AccessDeniedException.');
        } catch (AccessDeniedException) {
        }

        self::assertSame('owner+1@mail.com', $orderCustomer->getEmail());
    }

    public function testOrderOfAnotherVisitorIsDeniedWhenNoCartIsFound(): void
    {
        $orderCustomer = $this->customer('owner+1@mail.com');
        $order = $this->order($orderCustomer, 'order_token_owner');
        $this->givenNoSessionCart();
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');
        $this->twig->expects(self::never())->method('render');

        try {
            $this->invoke($this->post(['email' => 'new@mail.com'], 'order_token_owner'));
            self::fail('Expected an AccessDeniedException.');
        } catch (AccessDeniedException) {
        }

        self::assertSame('owner+1@mail.com', $orderCustomer->getEmail());
    }

    public function testLoggedInOwnerGetsThePopinWhenNoCartIsFound(): void
    {
        $user = $this->loggedInAs('me+1@mail.com');
        $order = $this->order($user->getCustomer());
        $this->givenNoSessionCart();
        $this->givenOrderForToken($order);

        $response = $this->invoke(Request::create('/fr/payplug/oney_complete_info?tokenValue=order_token_1'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertNotNull($this->renderedForm);
        self::assertArrayHasKey('email', $this->renderedForm->children);
    }

    public function testRequestWithoutTokenValueIsDeniedWhenNoCartIsFound(): void
    {
        $this->givenNoSessionCart();
        $this->orderRepository->expects(self::never())->method('findOneBy');
        $this->entityManager->expects(self::never())->method('flush');
        $this->twig->expects(self::never())->method('render');

        $this->expectException(AccessDeniedException::class);

        $this->invoke($this->post(['email' => 'new@mail.com'], tokenValue: null));
    }

    /**
     * @dataProvider placedGuestOrdersOutsideTheSessionCart
     */
    public function testPlacedGuestOrderOutsideTheSessionCartIsDenied(
        string $paymentState,
        bool $withAnotherSessionCart,
    ): void {
        $orderCustomer = $this->customer('me+1@mail.com');
        $order = $this->placedOrder($orderCustomer, $paymentState);
        $this->givenSessionCartOfAReturningGuest($withAnotherSessionCart);
        $this->givenOrderForToken($order);
        $this->entityManager->expects(self::never())->method('flush');
        $this->twig->expects(self::never())->method('render');

        try {
            $this->invoke($this->post(['email' => 'new@mail.com'], 'order_token_placed'));
            self::fail('Expected an AccessDeniedException.');
        } catch (AccessDeniedException) {
        }

        self::assertSame('me+1@mail.com', $orderCustomer->getEmail());
    }

    /**
     * @dataProvider placedGuestOrdersOutsideTheSessionCart
     */
    public function testPlacedGuestOrderOutsideTheSessionCartIsDeniedOnGet(
        string $paymentState,
        bool $withAnotherSessionCart,
    ): void {
        $order = $this->placedOrder($this->customer('me+1@mail.com'), $paymentState);
        $this->givenSessionCartOfAReturningGuest($withAnotherSessionCart);
        $this->givenOrderForToken($order);
        $this->twig->expects(self::never())->method('render');

        $this->expectException(AccessDeniedException::class);

        $this->invoke(Request::create('/fr/payplug/oney_complete_info?tokenValue=order_token_placed'));
    }

    public static function placedGuestOrdersOutsideTheSessionCart(): iterable
    {
        yield 'awaiting payment, another cart in session' => [OrderPaymentStates::STATE_AWAITING_PAYMENT, true];
        yield 'awaiting payment, no cart in session' => [OrderPaymentStates::STATE_AWAITING_PAYMENT, false];
        yield 'paid, another cart in session' => [OrderPaymentStates::STATE_PAID, true];
    }

    public function testNonStringTokenValueIsABadRequest(): void
    {
        $this->givenSessionCart($this->order($this->customer('me+1@mail.com')));
        $this->orderRepository->expects(self::never())->method('findOneBy');
        $this->entityManager->expects(self::never())->method('flush');
        $this->twig->expects(self::never())->method('render');

        $this->expectException(BadRequestException::class);

        $this->invoke(Request::create('/fr/payplug/oney_complete_info?tokenValue[]=order_token_1'));
    }

    public function testTokenValueInTheRequestBodyIsIgnored(): void
    {
        $ownerCustomer = $this->customer('owner+1@mail.com');
        $this->order($ownerCustomer, 'order_token_owner');
        $visitorCustomer = $this->customer('visitor+1@mail.com');
        $this->givenSessionCart($this->order($visitorCustomer, 'order_token_visitor'));
        $this->orderRepository->expects(self::never())->method('findOneBy');
        $this->entityManager->expects(self::once())->method('flush');

        $response = $this->invoke(Request::create('/fr/payplug/oney_complete_info', 'POST', [
            'tokenValue' => 'order_token_owner',
            'form' => ['email' => 'visitor@mail.com', 'submit' => ''],
        ]));

        self::assertSame('[]', $response->getContent());
        self::assertSame('visitor@mail.com', $visitorCustomer->getEmail());
        self::assertSame('owner+1@mail.com', $ownerCustomer->getEmail());
    }

    private function invoke(Request $request): Response
    {
        return $this->controller->__invoke($request, $this->cartContext, $this->entityManager);
    }

    /** @return list<string> */
    private function renderedEmailErrors(): array
    {
        self::assertNotNull($this->renderedForm);
        $errors = [];
        foreach ($this->renderedForm->children['email']->vars['errors'] as $error) {
            $errors[] = $error->getMessage();
        }

        return $errors;
    }

    private function findCustomer(array $criteria): ?CustomerInterface
    {
        foreach ($this->customers as $customer) {
            if ($criteria === ['emailCanonical' => $customer->getEmailCanonical()]) {
                return $customer;
            }
        }

        return null;
    }

    private function customer(string $email, bool $withAccount = false): CustomerInterface
    {
        $customer = new Customer();
        $customer->setEmail($email);
        $customer->setEmailCanonical(\mb_strtolower($email));
        if ($withAccount) {
            $user = new ShopUser();
            $user->setUsername($email);
            $customer->setUser($user);
        }
        $this->customers[] = $customer;

        return $customer;
    }

    private function loggedInAs(string $email): ShopUserInterface
    {
        $user = $this->customer($email, withAccount: true)->getUser();
        self::assertInstanceOf(ShopUserInterface::class, $user);
        $this->tokenStorage->setToken(new UsernamePasswordToken($user, 'shop', $user->getRoles()));

        return $user;
    }

    private function order(
        ?CustomerInterface $customer,
        string $tokenValue = 'order_token_1',
        ?string $phone = '0612345678',
    ): OrderInterface
    {
        $order = new Order();
        $order->setCustomer($customer);
        $order->setTokenValue($tokenValue);
        foreach (['setShippingAddress', 'setBillingAddress'] as $setter) {
            $address = new Address();
            $address->setCountryCode('FR');
            $address->setPhoneNumber($phone);
            $order->{$setter}($address);
        }

        return $order;
    }

    private function placedOrder(CustomerInterface $customer, string $paymentState): OrderInterface
    {
        $order = $this->order($customer, 'order_token_placed');
        $order->setState(OrderInterface::STATE_NEW);
        $order->setPaymentState($paymentState);

        return $order;
    }

    private function givenSessionCart(OrderInterface $order): void
    {
        $this->cartContext->method('getCart')->willReturn($order);
    }

    private function givenSessionCartOfAReturningGuest(bool $withAnotherSessionCart): void
    {
        if ($withAnotherSessionCart) {
            $this->givenSessionCart($this->order(new Customer(), 'order_token_new_cart'));

            return;
        }

        $this->givenNoSessionCart();
    }

    private function givenNoSessionCart(): void
    {
        $this->cartContext->method('getCart')->willThrowException(new CartNotFoundException());
    }

    private function givenOrderForToken(OrderInterface $order): void
    {
        $this->orderRepository->method('findOneBy')->willReturnCallback(
            static fn (array $criteria): ?OrderInterface => $criteria === ['tokenValue' => $order->getTokenValue()] ? $order : null,
        );
    }

    private function post(array $fields, ?string $tokenValue = 'order_token_1'): Request
    {
        $query = null === $tokenValue ? '' : '?tokenValue=' . $tokenValue;

        return Request::create('/fr/payplug/oney_complete_info' . $query, 'POST', ['form' => $fields + ['submit' => '']]);
    }

    private function container(): Container
    {
        $container = new Container();
        $container->set('form.factory', Forms::createFormFactoryBuilder()
            ->addExtension(new HttpFoundationExtension())
            ->addExtension(new ValidatorExtension(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(), false))
            ->getFormFactory());
        $container->set('twig', $this->twig);
        $container->set('security.token_storage', $this->tokenStorage);

        return $container;
    }
}
