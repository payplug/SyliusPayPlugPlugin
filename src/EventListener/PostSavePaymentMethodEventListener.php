<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Payplug\Authentication;
use PayPlug\SyliusPayPlugPlugin\Gateway\GatewayCredentials;
use PayPlug\SyliusPayPlugPlugin\Gateway\PproPaymentMethods;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfig;
use PayPlug\SyliusPayPlugPlugin\Ppro\PproConfigurationRefresherInterface;
use PayPlug\SyliusPayPlugPlugin\Validator\PaymentMethodValidator;
use Psr\Log\LoggerInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\RouterInterface;

#[AsEventListener(event: 'sylius.payment_method.post_create', method: 'onCreate')]
#[AsEventListener(event: 'sylius.payment_method.post_update', method: 'onUpdate')]
final class PostSavePaymentMethodEventListener
{
    public const SESSION_ENABLE_ON_SUCCESS = 'payplug_sylius_oauth_enable_on_success';

    public function __construct(
        private RequestStack $requestStack,
        private RouterInterface $router,
        private PaymentMethodValidator $paymentMethodValidator,
        private LoggerInterface $logger,
        private PproConfigurationRefresherInterface $pproConfigurationRefresher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function onCreate(ResourceControllerEvent $event): void
    {
        $paymentMethod = $event->getSubject();
        if (!$paymentMethod instanceof PaymentMethodInterface) {
            return;
        }

        if (false === $this->isPayplugPaymentMethod($paymentMethod)) {
            return;
        }

        $this->startOAuth($paymentMethod, $event);
    }

    public function onUpdate(ResourceControllerEvent $event): void
    {
        $paymentMethod = $event->getSubject();
        if (!$paymentMethod instanceof PaymentMethodInterface) {
            return;
        }

        if (false === $this->isPayplugPaymentMethod($paymentMethod)) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return;
        }

        $isRenewal = $request->request->all('sylius_admin_payment_method')['gatewayConfig']['config']['renew_oauth'] ?? false; // @phpstan-ignore-line
        $isRenewal = \filter_var($isRenewal, \FILTER_VALIDATE_BOOLEAN);
        if (true !== $isRenewal) {
            // No need to renew the oauth token, let's validate the payment method with already existing config
            $this->paymentMethodValidator->process($paymentMethod);
            $this->refreshPproLimitsOnEnvironmentChange($paymentMethod);

            return;
        }

        $this->startOAuth($paymentMethod, $event);
    }

    private function startOAuth(PaymentMethodInterface $paymentMethod, ResourceControllerEvent $event): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            // Should never happen
            return;
        }

        try {
            $request->getSession()->set('payplug_sylius_oauth_payment_method_id', $paymentMethod->getId());
            $this->holdUntilConnected($paymentMethod, $request->getSession());
            $setupRedirection = $this->router->generate('payplug_sylius_admin_auth_setup_redirection', referenceType: RouterInterface::ABSOLUTE_URL);
            $oauthCallback = $this->router->generate('payplug_sylius_admin_auth_oauth_callback', referenceType: RouterInterface::ABSOLUTE_URL);

            /**
             * @var string $payplugRedirectUrl
             *
             * @phpstan-ignore-next-line -- Error of return type in Payplug SDK
             */
            $payplugRedirectUrl = Authentication::getRegisterUrl($setupRedirection, $oauthCallback);
            $event->setResponse(new RedirectResponse($payplugRedirectUrl));
        } catch (\Throwable $e) {
            $this->logger->critical('Error while starting Payplug OAuth process', ['message' => $e->getMessage(), 'exception' => $e]);
            $session = $request->getSession();
            $session->getFlashBag()->add('error', 'payplug_sylius_payplug_plugin.admin.oauth_setup_error');
            self::abandonEnableOnSuccess($session);
        }
    }

    /**
     * Called when the OAuth flow fails: a method held disabled by holdUntilConnected() stays
     * disabled, and the merchant who asked for it enabled is told so.
     */
    public static function abandonEnableOnSuccess(SessionInterface $session): void
    {
        if (true === $session->get(self::SESSION_ENABLE_ON_SUCCESS) && $session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('payplug_error', 'payplug_sylius_payplug_plugin.admin.oauth_failed_method_disabled');
        }
        $session->remove(self::SESSION_ENABLE_ON_SUCCESS);
    }

    /**
     * A method without credentials for its active environment cannot take payments: it is saved
     * disabled, and the merchant's choice is applied by the OAuth callback once it succeeds.
     * A method that is already connected keeps its state, its credentials stay valid if the
     * renewal is not completed.
     */
    private function holdUntilConnected(PaymentMethodInterface $paymentMethod, SessionInterface $session): void
    {
        $session->remove(self::SESSION_ENABLE_ON_SUCCESS);
        if (GatewayCredentials::isConnected($paymentMethod->getGatewayConfig()?->getConfig() ?? [])) {
            return;
        }

        $requested = $paymentMethod->isEnabled();
        $paymentMethod->disable();
        $this->entityManager->flush();
        if ($requested) {
            $session->set(self::SESSION_ENABLE_ON_SUCCESS, true);
        }
    }

    /**
     * The stored PPRO limits belong to the environment (live or test) they were fetched in.
     */
    private function refreshPproLimitsOnEnvironmentChange(PaymentMethodInterface $paymentMethod): void
    {
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        if (!PproPaymentMethods::isPpro($gatewayConfig?->getFactoryName())) {
            return;
        }

        $config = $gatewayConfig?->getConfig() ?? [];
        $stored = PproConfig::fromArray($config[PproConfig::CONFIG_KEY] ?? null);

        if (null === $stored?->live || $stored->live === (true === ($config['live'] ?? false))) {
            return;
        }

        $this->pproConfigurationRefresher->refresh($paymentMethod);
    }

    /**
     * The stored PPRO limits belong to the environment (live or test) they were fetched in.
     */
    private function refreshPproLimitsOnEnvironmentChange(PaymentMethodInterface $paymentMethod): void
    {
        $gatewayConfig = $paymentMethod->getGatewayConfig();
        if (!PproPaymentMethods::isPpro($gatewayConfig?->getFactoryName())) {
            return;
        }

        $config = $gatewayConfig?->getConfig() ?? [];
        $stored = PproConfig::fromArray($config[PproConfig::CONFIG_KEY] ?? null);

        if (null === $stored?->live || $stored->live === (true === ($config['live'] ?? false))) {
            return;
        }

        $this->pproConfigurationRefresher->refresh($paymentMethod);
    }

    private function isPayplugPaymentMethod(PaymentMethodInterface $paymentMethod): bool
    {
        $gateway = $paymentMethod->getGatewayConfig();
        if (null === $gateway) {
            return false;
        }
        $factoryName = $gateway->getFactoryName();
        if (null === $factoryName) {
            return false;
        }

        return \str_contains($factoryName, 'payplug');
    }
}
