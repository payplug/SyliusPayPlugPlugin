<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Action\Admin\Auth;

use Doctrine\ORM\EntityManagerInterface;
use Payplug\Core\HttpClient;
use PayPlug\SyliusPayPlugPlugin\Action\Admin\Auth\UnifiedAuthenticationController;
use PayPlug\SyliusPayPlugPlugin\Auth\IdTokenEmailExtractor;
use PayPlug\SyliusPayPlugPlugin\EventListener\PostSavePaymentMethodEventListener;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Gateway\WeroGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfigurationRefresherInterface;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproRefreshResult;
use PayPlug\SyliusPayPlugPlugin\Validator\PaymentMethodValidator;
use PayplugUnifiedCore\Contracts\IOAuthHttpClient;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\GatewayConfigInterface;
use Sylius\Resource\Doctrine\Persistence\RepositoryInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support\FakePayplugHttpRequest;

/**
 * PaymentMethodValidator is `final`, and the happy path beyond the token exchange runs through the
 * legacy Authentication::createClientIdAndSecret() static calls, which PHPUnit cannot intercept.
 * The payplug-php SDK does expose one seam for exactly this — the public static
 * HttpClient::$REQUEST_HANDLER, an IHttpRequest the SDK uses in place of cURL when set — so the
 * happy path is reached here by installing a FakePayplugHttpRequest rather than by refactoring
 * those static calls. tearDown() clears the handler again: it is process-global state, and leaving
 * it installed would silently reroute any other test that touches the SDK.
 */
final class UnifiedAuthenticationControllerTest extends TestCase
{
    private RouterInterface&MockObject $router;

    private RepositoryInterface&MockObject $paymentMethodRepository;

    private EntityManagerInterface&MockObject $entityManager;

    private PaymentMethodValidator $paymentMethodValidator;

    private RequestStack $requestStack;

    private LoggerInterface&MockObject $logger;

    private IOAuthHttpClient&MockObject $oauthHttpClient;

    private ValidatorInterface&MockObject $validator;

    private PproConfigurationRefresherInterface&MockObject $pproConfigurationRefresher;

    private UnifiedAuthenticationController $controller;

    /** @var list<string> */
    private array $calls = [];

    private PproRefreshResult $refreshResult;

    private ?Request $callbackRequest = null;

    protected function setUp(): void
    {
        $this->router = $this->createMock(RouterInterface::class);
        $this->paymentMethodRepository = $this->createMock(RepositoryInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->validator = $this->createMock(ValidatorInterface::class);
        $this->requestStack = new RequestStack();
        // final class — cannot be mocked by PHPUnit, so a real instance wired with mocked
        // collaborators is built instead. Most scenarios here stop before process() is reached;
        // the happy-path ones do reach it, hence the stubbed validator returning no violations.
        $this->paymentMethodValidator = new PaymentMethodValidator(
            $this->requestStack,
            $this->validator,
            $this->entityManager,
        );
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->oauthHttpClient = $this->createMock(IOAuthHttpClient::class);
        $this->pproConfigurationRefresher = $this->createMock(PproConfigurationRefresherInterface::class);
        $this->refreshResult = new PproRefreshResult(true);

        $this->controller = new UnifiedAuthenticationController(
            $this->router,
            $this->paymentMethodRepository,
            $this->entityManager,
            $this->paymentMethodValidator,
            $this->logger,
            $this->oauthHttpClient,
            new IdTokenEmailExtractor(),
            $this->pproConfigurationRefresher,
            'https://api-qa.payplug.com',
            'https://www.payplug.com',
        );

        $this->controller->setContainer(new ServiceLocator([
            'router' => fn () => $this->router,
        ]));
    }

    protected function tearDown(): void
    {
        HttpClient::$REQUEST_HANDLER = null;
    }

    private function buildRequest(array $query = []): Request
    {
        $request = new Request($query);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }

    /**
     * PHPUnit resolves multiple `method('generate')->with(...)` stubs by registration order, not
     * by which constraint actually matches a given call — a single callback branching on the
     * route name is the only way to give different routes different return values reliably.
     *
     * @param array<string, string> $routeUrls route name => URL to return
     * @param array<string> $throwForRoutes route names that should throw instead
     */
    private function stubRouterGenerate(array $routeUrls, array $throwForRoutes = []): void
    {
        $this->router->method('generate')->willReturnCallback(
            function (string $route) use ($routeUrls, $throwForRoutes): string {
                if (\in_array($route, $throwForRoutes, true)) {
                    throw new \RuntimeException('router exploded for route ' . $route);
                }

                return $routeUrls[$route] ?? '/admin/payment-methods';
            },
        );
    }

    // -------------------------------------------------------------------------
    // setupRedirection() — happy path
    // -------------------------------------------------------------------------

    public function testSetupRedirection_buildsAuthorizationUrlAndStoresPkceStateInSession(): void
    {
        $this->stubRouterGenerate(['payplug_sylius_admin_auth_oauth_callback' => 'https://shop.example.com/payplug/auth/oauth-callback']);

        $request = $this->buildRequest(['client_id' => 'client_abc', 'company_id' => 'company_xyz']);

        $response = $this->controller->setupRedirection($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertStringStartsWith('https://api-qa.payplug.com/oauth2/auth?', $response->getTargetUrl());
        self::assertStringContainsString('client_id=client_abc', $response->getTargetUrl());
        self::assertStringContainsString('audience=' . urlencode('https://www.payplug.com'), $response->getTargetUrl());

        $session = $request->getSession();
        self::assertSame('client_abc', $session->get('payplug_client_id'));
        self::assertSame('company_xyz', $session->get('payplug_company_id'));
        self::assertNotNull($session->get('payplug_oauth_state'));
        self::assertNotNull($session->get('payplug_oauth_code_verifier'));
    }

    // -------------------------------------------------------------------------
    // setupRedirection() — failure redirects to payment method index (no id in session yet)
    // -------------------------------------------------------------------------

    public function testSetupRedirection_onFailure_logsAndRedirectsToPaymentMethodIndex(): void
    {
        $this->stubRouterGenerate(
            ['sylius_admin_payment_method_index' => '/admin/payment-methods'],
            throwForRoutes: ['payplug_sylius_admin_auth_oauth_callback'],
        );

        $this->logger->expects(self::once())->method('critical')
            ->with('Error while perform Payplug OAuth Setup redirection', self::anything())
        ;

        $request = $this->buildRequest(['client_id' => 'client_abc']);

        $response = $this->controller->setupRedirection($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('payplug_sylius_payplug_plugin.admin.oauth_setup_error', $request->getSession()->getFlashBag()->peek('error')[0] ?? null);
    }

    public function testSetupRedirection_onFailure_withEnableStash_flashesTheDisabledMessage(): void
    {
        $this->stubRouterGenerate([], throwForRoutes: ['payplug_sylius_admin_auth_oauth_callback']);

        $request = $this->buildRequest(['client_id' => 'client_abc']);
        $request->getSession()->set(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS, true);

        $this->controller->setupRedirection($request);

        $session = $request->getSession();
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_setup_error'], $session->getFlashBag()->peek('error'));
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_failed_method_disabled'], $session->getFlashBag()->peek('payplug_error'));
        self::assertFalse($session->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — state mismatch is rejected before any token exchange
    // -------------------------------------------------------------------------

    public function testOauthCallback_withMismatchedState_rejectsBeforeExchangingToken(): void
    {
        $this->stubRouterGenerate([]);
        $this->oauthHttpClient->expects(self::never())->method('post');
        $this->pproConfigurationRefresher->expects(self::never())->method('refresh');
        $this->logger->expects(self::once())->method('critical')
            ->with('Error while perform Payplug OAuth callback', self::anything())
        ;

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'attacker-state']);
        $request->getSession()->set('payplug_oauth_state', 'real-state');

        $response = $this->controller->oauthCallback($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testOauthCallback_withNoStateInSession_rejectsBeforeExchangingToken(): void
    {
        $this->stubRouterGenerate([]);
        // Session never went through setupRedirection() (e.g. expired) — no expected state at all.
        $this->oauthHttpClient->expects(self::never())->method('post');

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'some-state']);

        $response = $this->controller->oauthCallback($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    public function testOauthCallback_withEmptyState_rejectsBeforeExchangingToken(): void
    {
        $this->stubRouterGenerate([]);
        $this->oauthHttpClient->expects(self::never())->method('post');

        $request = $this->buildRequest(['code' => 'auth_code']); // no "state" query param at all
        $request->getSession()->set('payplug_oauth_state', '');

        $response = $this->controller->oauthCallback($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — valid state, but no client id in session
    // -------------------------------------------------------------------------

    /**
     * A missing/non-string client_id (e.g. session expired, or setupRedirection() was never hit)
     * must be rejected before exchangeAuthorizationCode() is called, the same way a state mismatch
     * already is — otherwise it falls through to a TypeError, logged as a noisy "critical" for
     * what's really just an expired session.
     */
    public function testOauthCallback_withMissingClientId_rejectsBeforeExchangingToken(): void
    {
        $this->stubRouterGenerate([]);
        $this->oauthHttpClient->expects(self::never())->method('post');

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'matching-state']);
        $request->getSession()->set('payplug_oauth_state', 'matching-state');
        $request->getSession()->set('payplug_oauth_code_verifier', 'verifier_123');
        // Deliberately no 'payplug_client_id' set.

        $response = $this->controller->oauthCallback($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — valid state, but no code verifier in session
    // -------------------------------------------------------------------------

    /**
     * A missing/non-string code_verifier (e.g. session expired, or setupRedirection() was never
     * hit) must be rejected before exchangeAuthorizationCode() is called, the same way a state
     * mismatch already is — otherwise it falls through to a TypeError, logged as a noisy
     * "critical" for what's really just an expired session.
     */
    public function testOauthCallback_withMissingCodeVerifier_rejectsBeforeExchangingToken(): void
    {
        $this->stubRouterGenerate([]);
        $this->oauthHttpClient->expects(self::never())->method('post');

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'matching-state']);
        $request->getSession()->set('payplug_oauth_state', 'matching-state');
        // Deliberately no 'payplug_oauth_code_verifier' set.

        $response = $this->controller->oauthCallback($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — valid state, but no payment method id in session
    // -------------------------------------------------------------------------

    public function testOauthCallback_withValidStateButNoPaymentMethodIdInSession_stopsAfterTokenExchange(): void
    {
        $this->stubRouterGenerate(['payplug_sylius_admin_auth_oauth_callback' => 'https://shop.example.com/payplug/auth/oauth-callback']);

        $this->oauthHttpClient->expects(self::once())->method('post')->willReturn([
            'status' => 200,
            'body' => json_encode(['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer']),
        ]);

        // Never reached: the "no payment method id" guard throws first.
        $this->paymentMethodRepository->expects(self::never())->method('find');

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'matching-state']);
        $request->getSession()->set('payplug_client_id', 'client_abc');
        $request->getSession()->set('payplug_oauth_state', 'matching-state');
        $request->getSession()->set('payplug_oauth_code_verifier', 'verifier_123');
        // Deliberately no 'payplug_sylius_oauth_payment_method_id' set.

        $response = $this->controller->oauthCallback($request);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('payplug_sylius_payplug_plugin.admin.oauth_setup_error', $request->getSession()->getFlashBag()->peek('error')[0] ?? null);
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — authentication failure keeps the method disabled
    // -------------------------------------------------------------------------

    public function testOauthCallback_whenTokenExchangeFails_flashesTheDisabledMessageAndNeverEnables(): void
    {
        $request = $this->runFailingTokenExchange(enableOnSuccess: true);

        $session = $request->getSession();
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_setup_error'], $session->getFlashBag()->peek('error'));
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_failed_method_disabled'], $session->getFlashBag()->peek('payplug_error'));
        self::assertFalse($session->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOauthCallback_whenTokenExchangeFailsWithoutEnableStash_doesNotAddTheDisabledMessage(): void
    {
        $request = $this->runFailingTokenExchange(enableOnSuccess: false);

        $session = $request->getSession();
        self::assertSame(['payplug_sylius_payplug_plugin.admin.oauth_setup_error'], $session->getFlashBag()->peek('error'));
        self::assertSame([], $session->getFlashBag()->peek('payplug_error'));
    }

    private function runFailingTokenExchange(bool $enableOnSuccess): Request
    {
        $this->stubRouterGenerate(['payplug_sylius_admin_auth_oauth_callback' => 'https://shop.example.com/payplug/auth/oauth-callback']);
        $this->oauthHttpClient->expects(self::once())->method('post')->willReturn(['status' => 500, 'body' => '{}']);
        $this->paymentMethodRepository->expects(self::never())->method('find');
        $this->entityManager->expects(self::never())->method('flush');
        $this->logger->expects(self::once())->method('critical')
            ->with('Error while perform Payplug OAuth callback', self::anything())
        ;

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'matching-state']);
        $session = $request->getSession();
        $session->set('payplug_client_id', 'client_abc');
        $session->set('payplug_oauth_state', 'matching-state');
        $session->set('payplug_oauth_code_verifier', 'verifier_123');
        $session->set('payplug_sylius_oauth_payment_method_id', 1);
        if ($enableOnSuccess) {
            $session->set(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS, true);
        }

        $this->controller->oauthCallback($request);

        return $request;
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — the connected account's email (PRE-3631)
    // -------------------------------------------------------------------------

    /**
     * Builds a JWT-shaped id token carrying the given claims. The signature segment is a
     * placeholder — the controller reads the payload for display and never verifies it.
     *
     * @param array<string, mixed> $claims
     */
    private function idTokenWithClaims(array $claims): string
    {
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $encode('{"alg":"RS256"}') . '.' . $encode((string) json_encode($claims)) . '.c2ln';
    }

    /**
     * Drives oauthCallback() all the way through a successful login and returns the gateway config
     * as it stands afterwards. $tokenResponse is the identity provider's token-endpoint payload.
     *
     * @param array<string, mixed> $tokenResponse
     * @param array<array-key, mixed> $initialConfig gateway config as it stands before the login
     *
     * @return array<array-key, mixed>
     */
    private function runSuccessfulCallback(
        array $tokenResponse,
        array $initialConfig = [],
        string $factoryName = PayPlugGatewayFactory::FACTORY_NAME,
        bool $enableOnSuccess = false,
        ?ConstraintViolationList $violations = null,
    ): array {
        $this->stubRouterGenerate([
            'payplug_sylius_admin_auth_oauth_callback' => 'https://shop.example.com/payplug/auth/oauth-callback',
            'sylius_admin_payment_method_update' => '/admin/payment-methods/1/edit',
        ]);

        $this->oauthHttpClient->method('post')->willReturn([
            'status' => 200,
            'body' => json_encode($tokenResponse),
        ]);

        // Answers both createClientIdAndSecret() calls (test then live) without touching the network.
        HttpClient::$REQUEST_HANDLER = new FakePayplugHttpRequest([
            json_encode(['client_id' => 'generated_client', 'client_secret' => 'generated_secret']),
        ]);

        $storedConfig = $initialConfig;
        $gatewayConfig = $this->createMock(GatewayConfigInterface::class);
        $gatewayConfig->method('getFactoryName')->willReturn($factoryName);
        $gatewayConfig->method('getConfig')->willReturnCallback(static fn (): array => $storedConfig);
        $gatewayConfig->method('setConfig')->willReturnCallback(
            static function (array $config) use (&$storedConfig): void {
                $storedConfig = $config;
            },
        );

        $paymentMethod = $this->createMock(PaymentMethodInterface::class);
        $paymentMethod->method('getGatewayConfig')->willReturn($gatewayConfig);
        $paymentMethod->method('getName')->willReturn('Carte bancaire');
        $paymentMethod->method('getId')->willReturn(1);
        $paymentMethod->method('enable')->willReturnCallback(function (): void {
            $this->calls[] = 'enable';
        });
        $paymentMethod->method('disable')->willReturnCallback(function (): void {
            $this->calls[] = 'disable';
        });

        $this->paymentMethodRepository->method('find')->willReturn($paymentMethod);
        $this->entityManager->method('flush')->willReturnCallback(function (): void {
            $this->calls[] = 'flush';
        });
        $this->pproConfigurationRefresher->method('refresh')->willReturnCallback(
            function (PaymentMethodInterface $refreshed, bool $flush = true) use ($paymentMethod): PproRefreshResult {
                self::assertSame($paymentMethod, $refreshed);
                $this->calls[] = $flush ? 'refresh+flush' : 'refresh';

                return $this->refreshResult;
            },
        );
        $this->validator->method('validate')->willReturnCallback(function () use ($violations): ConstraintViolationList {
            $this->calls[] = 'validate';

            return $violations ?? new ConstraintViolationList();
        });

        $request = $this->buildRequest(['code' => 'auth_code', 'state' => 'matching-state']);
        $session = $request->getSession();
        $session->set('payplug_client_id', 'client_abc');
        $session->set('payplug_company_id', 'company_xyz');
        $session->set('payplug_oauth_state', 'matching-state');
        $session->set('payplug_oauth_code_verifier', 'verifier_123');
        $session->set('payplug_sylius_oauth_payment_method_id', 1);
        if ($enableOnSuccess) {
            $session->set(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS, true);
        }
        $this->requestStack->push($request);

        $this->logger->expects(self::never())->method('critical');

        $this->controller->oauthCallback($request);
        $this->callbackRequest = $request;

        return $storedConfig;
    }

    /**
     * The `/account` endpoint carries no email — the id_token from this exchange is the only place
     * the connected merchant's address appears, and it is gone once the callback returns, so it has
     * to be persisted here for the admin screen to have anything to show.
     */
    public function testOauthCallback_storesTheEmailFromTheIdTokenOnTheGatewayConfig(): void
    {
        $config = $this->runSuccessfulCallback([
            'access_token' => 'jwt',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'id_token' => $this->idTokenWithClaims(['email' => 'merchant@example.com']),
        ]);

        self::assertSame('merchant@example.com', $config['account_email'] ?? null);
    }

    /**
     * The credentials are what the login exists to produce; the email is a display nicety captured
     * alongside them. An identity provider that returns no id_token must therefore still yield a
     * fully configured gateway.
     */
    public function testOauthCallback_withoutAnIdToken_stillStoresTheClientCredentials(): void
    {
        $config = $this->runSuccessfulCallback([
            'access_token' => 'jwt',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
        ]);

        self::assertNull($config['account_email'] ?? null);
        self::assertSame('generated_client', $config['live_client']['client_id'] ?? null);
        self::assertSame('generated_client', $config['test_client']['client_id'] ?? null);
    }

    /**
     * Re-authenticating against a different PayPlug account must not leave the previous account's
     * address on screen — a stale email here would misreport which account takes the money.
     */
    public function testOauthCallback_overwritesAPreviouslyStoredEmail(): void
    {
        $config = $this->runSuccessfulCallback(
            [
                'access_token' => 'jwt',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
                'id_token' => $this->idTokenWithClaims(['email' => 'new-owner@example.com']),
            ],
            ['account_email' => 'previous-owner@example.com'],
        );

        self::assertSame('new-owner@example.com', $config['account_email'] ?? null);
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — PPRO limits captured right after the credentials
    // -------------------------------------------------------------------------

    public function testCallbackRefreshesPproConfigAfterCredentialsAreFlushed(): void
    {
        $this->runSuccessfulCallback(
            ['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer'],
            factoryName: WeroGatewayFactory::FACTORY_NAME,
        );

        // The refresher does not flush: PaymentMethodValidator::process() flushes right after it.
        self::assertSame(['flush', 'refresh', 'validate', 'flush'], $this->calls);
    }

    public function testCallbackStillSucceedsWhenRefreshReportsFailure(): void
    {
        $this->refreshResult = PproRefreshResult::notRefreshed();

        $config = $this->runSuccessfulCallback(
            ['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer'],
            factoryName: WeroGatewayFactory::FACTORY_NAME,
        );

        self::assertSame('generated_client', $config['live_client']['client_id'] ?? null);
        self::assertContains('refresh', $this->calls);
        self::assertContains('validate', $this->calls);
    }

    /**
     * Without fresh limits the method keeps the previous account's ones, or none: the merchant is
     * told, so the limits get refreshed from the payment method page.
     */
    public function testCallbackWarnsWhenThePproLimitsCouldNotBeRefreshed(): void
    {
        $this->refreshResult = PproRefreshResult::notRefreshed();

        $this->runSuccessfulCallback(
            ['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer'],
            factoryName: WeroGatewayFactory::FACTORY_NAME,
        );

        self::assertSame(
            ['payplug_sylius_payplug_plugin.ppro.refresh_failed'],
            $this->callbackRequest?->getSession()->getFlashBag()->peek('warning'),
        );
    }

    public function testCallbackDoesNotWarnForANonPproGateway(): void
    {
        $this->refreshResult = PproRefreshResult::notRefreshed();

        $this->runSuccessfulCallback(['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer']);

        self::assertSame([], $this->callbackRequest?->getSession()->getFlashBag()->peek('warning'));
    }

    public function testCallbackDoesNotWarnWhenThePproLimitsWereRefreshed(): void
    {
        $this->runSuccessfulCallback(
            ['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer'],
            factoryName: WeroGatewayFactory::FACTORY_NAME,
        );

        self::assertSame([], $this->callbackRequest?->getSession()->getFlashBag()->peek('warning'));
    }

    // -------------------------------------------------------------------------
    // oauthCallback() — the merchant's "enabled" choice is applied once authenticated
    // -------------------------------------------------------------------------

    public function testOauthCallback_withEnableStash_enablesTheMethodBeforeValidation(): void
    {
        $this->runSuccessfulCallback(
            ['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer'],
            enableOnSuccess: true,
        );

        self::assertSame(['flush', 'refresh', 'enable', 'validate', 'flush'], $this->calls);
        self::assertFalse($this->callbackRequest?->getSession()->has(PostSavePaymentMethodEventListener::SESSION_ENABLE_ON_SUCCESS));
    }

    public function testOauthCallback_withoutEnableStash_doesNotEnableTheMethod(): void
    {
        $this->runSuccessfulCallback(['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer']);

        self::assertNotContains('enable', $this->calls);
    }

    public function testOauthCallback_whenValidationFindsAViolation_disablesTheMethodAgain(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('payplug_sylius_payplug_plugin.form.account_not_valid_for_payment_method', null, [], null, '', null),
        ]);

        $this->runSuccessfulCallback(
            ['access_token' => 'jwt', 'expires_in' => 3600, 'token_type' => 'Bearer'],
            factoryName: WeroGatewayFactory::FACTORY_NAME,
            enableOnSuccess: true,
            violations: $violations,
        );

        self::assertSame(['flush', 'refresh', 'enable', 'validate', 'disable', 'flush'], $this->calls);
        self::assertSame(
            [
                'payplug_sylius_payplug_plugin.form.account_not_valid_for_payment_method',
                'payplug_sylius_payplug_plugin.admin.payment_method_disabled',
            ],
            $this->callbackRequest?->getSession()->getFlashBag()->peek('payplug_error'),
        );
    }
}
