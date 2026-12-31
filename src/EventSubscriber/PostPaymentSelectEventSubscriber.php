<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidHostedFieldsSubmissionException;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureDataFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsFormFields;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsPaymentProcessorInterface;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Bundle\ResourceBundle\Event\ResourceControllerEvent;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\OrderCheckoutTransitions;
use Sylius\Component\Resource\Model\ResourceInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Webmozart\Assert\Assert;

final class PostPaymentSelectEventSubscriber implements EventSubscriberInterface
{
    private const CHECKOUT_ROUTE = 'sylius_shop_checkout_select_payment';

    private const TOKEN_FIELD = 'payplug_integrated_payment_token';

    private const INVALID_HOSTED_FIELDS_SUBMISSION_FLASH = 'payplug_sylius_payplug_plugin.error.hosted_fields_submission_invalid';

    public function __construct(
        private RequestStack $requestStack,
        private EntityManagerInterface $entityManager,
        private StateMachineInterface $stateMachine,
        private HostedFieldsPaymentProcessorInterface $hostedFieldsPaymentProcessor,
        private HostedFieldsCaptureDataFactory $captureDataFactory,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            RequestEvent::class => 'alterRequestConfigurationForInlineCardCapture',
            'sylius.order.post_payment' => 'handle',
            'sylius.order.post_update' => 'handle',
        ];
    }

    /**
     * Both inline card-capture modes force the checkout to TRANSITION_COMPLETE inside
     * `sylius.order.post_payment` (see handle()), so a `redirect` entry MUST be injected here:
     * Sylius's CheckoutRedirectListener listens to that same event and bails out only when
     * `_sylius['redirect']` is set. Without it, it would resolve a route for the `completed`
     * checkout state, which has no entry in `sylius_shop.checkout_resolver.route_map`
     * (RouteNotFoundException).
     *
     * Both Integrated Payment and Hosted Fields target `sylius_shop_order_pay` (Payum
     * capture/status for Integrated Payment; for Hosted Fields, the same `payplug`-tagged
     * Capture/Notify/StatusPaymentRequestCommandProvider trio delegates to their
     * Hosted-Fields-specific counterparts — see PayPlugGatewayFactory::isHostedFieldsConfig() —
     * so the payment is actually created/confirmed through UPC.
     */
    public function alterRequestConfigurationForInlineCardCapture(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (
            (!$this->hasToken($request) && !$this->hasHostedFieldsToken($request)) ||
            self::CHECKOUT_ROUTE !== $request->attributes->get('_route')
        ) {
            return;
        }
        if (!$request->attributes->has('_sylius')) {
            return;
        }

        $syliusRequestConfig = $request->attributes->get('_sylius');
        if (!\is_array($syliusRequestConfig)) {
            return;
        }

        $syliusRequestConfig['redirect'] = [
            'route' => 'sylius_shop_order_pay',
            'parameters' => ['tokenValue' => 'resource.tokenValue'],
        ];

        $request->attributes->set('_sylius', $syliusRequestConfig);
    }

    public function handle(ResourceControllerEvent $resourceControllerEvent): void
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof \Symfony\Component\HttpFoundation\Request) {
            return;
        }

        if (self::CHECKOUT_ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        /** @var \Sylius\Component\Core\Model\OrderInterface $order */
        $order = $resourceControllerEvent->getSubject();
        $lastPayment = $order->getLastPayment();
        if (null === $lastPayment) {
            return;
        }

        if ($this->hasHostedFieldsToken($request)) {
            $this->handleHostedFieldsToken($resourceControllerEvent, $request, $lastPayment);

            return;
        }

        if (!$this->hasToken($request)) {
            return;
        }
        $this->handleToken($resourceControllerEvent, $request, $lastPayment);
    }

    private function handleToken(
        ResourceControllerEvent $resourceControllerEvent,
        Request $request,
        PaymentInterface $lastPayment,
    ): void {
        $token = $this->getToken($request);

        $lastPayment->setDetails(\array_merge(
            $lastPayment->getDetails(),
            [
                'payment_id' => $token,
                'status' => PaymentInterface::STATE_PROCESSING,
            ],
        ));

        $resource = $resourceControllerEvent->getSubject();
        Assert::isInstanceOf($resource, ResourceInterface::class);

        $this->applyToComplete($lastPayment->getOrder() ?? throw new \LogicException('Order not found for payment'));
    }

    private function hasToken(Request $request): bool
    {
        if (!$request->request->has(self::TOKEN_FIELD)) {
            return false;
        }

        $token = $this->getToken($request);

        return '' !== $token;
    }

    private function getToken(Request $request): string
    {
        $token = $request->request->get(self::TOKEN_FIELD);
        Assert::string($token);

        return $token;
    }

    private function hasHostedFieldsToken(Request $request): bool
    {
        if (!$request->request->has(HostedFieldsFormFields::TOKEN)) {
            return false;
        }

        return '' !== $this->getRequestField($request, HostedFieldsFormFields::TOKEN);
    }

    private function handleHostedFieldsToken(
        ResourceControllerEvent $resourceControllerEvent,
        Request $request,
        PaymentInterface $lastPayment,
    ): void {
        // Guard against a crafted POST completing checkout through this path for a payment
        // method that does not actually have Hosted Fields enabled.
        if (!$this->isHostedFieldsEnabled($lastPayment)) {
            return;
        }

        $captureData = $this->buildHostedFieldsCaptureData($request);
        if (null === $captureData) {
            $this->refuseHostedFieldsSubmission($resourceControllerEvent, $request);

            return;
        }

        $this->hostedFieldsPaymentProcessor->process($lastPayment, $captureData);

        $this->applyToComplete($lastPayment->getOrder() ?? throw new \LogicException('Order not found for payment'));
    }

    /**
     * The checkout form validates the same rules before tokenizing, so only a crafted or replayed
     * POST, or a theme template without the cardholder name field, gets here with an invalid
     * submission: it is refused (null) before the Hosted Fields details are stored or the checkout
     * is completed. The payment method the shopper chose is already saved by then, which is
     * harmless: the order stays at the payment step.
     */
    private function buildHostedFieldsCaptureData(Request $request): ?HostedFieldsCaptureData
    {
        try {
            return $this->captureDataFactory->fromFields([
                HostedFieldsFormFields::TOKEN => $this->getRequestField($request, HostedFieldsFormFields::TOKEN),
                HostedFieldsFormFields::SELECTED_BRAND => $this->getRequestField($request, HostedFieldsFormFields::SELECTED_BRAND),
                HostedFieldsFormFields::SAVE_CARD => 'true' === $request->request->get(HostedFieldsFormFields::SAVE_CARD, 'false') ? 'true' : 'false',
                HostedFieldsFormFields::LAST4 => $this->getRequestField($request, HostedFieldsFormFields::LAST4),
                HostedFieldsFormFields::EXP_MONTH => $this->getRequestField($request, HostedFieldsFormFields::EXP_MONTH),
                HostedFieldsFormFields::EXP_YEAR => $this->getRequestField($request, HostedFieldsFormFields::EXP_YEAR),
                HostedFieldsFormFields::COUNTRY => $this->getRequestField($request, HostedFieldsFormFields::COUNTRY),
                HostedFieldsFormFields::CARD_HOLDER_NAME => $this->getRequestField($request, HostedFieldsFormFields::CARD_HOLDER_NAME),
            ]);
        } catch (InvalidHostedFieldsSubmissionException $e) {
            $this->logger->warning('[PayPlug] Hosted Fields submission rejected.', ['reason' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The order was only updated with the chosen payment method: the shopper lands back on the
     * payment step, with a message, instead of a bare error page, and can submit the form again.
     *
     * ResourceController::updateAction() answers a non-HTML request (headless front end) with its
     * REST view before it reads the event response, so such a client is told with a 400 instead.
     */
    private function refuseHostedFieldsSubmission(
        ResourceControllerEvent $resourceControllerEvent,
        Request $request,
    ): void {
        if ('html' !== $request->getRequestFormat()) {
            throw new BadRequestHttpException('Invalid Hosted Fields submission.');
        }

        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', self::INVALID_HOSTED_FIELDS_SUBMISSION_FLASH);
        }

        $resourceControllerEvent->setResponse(new RedirectResponse($request->getRequestUri()));
    }

    private function isHostedFieldsEnabled(PaymentInterface $payment): bool
    {
        return PayPlugGatewayFactory::isHostedFieldsConfig($payment->getMethod()?->getGatewayConfig());
    }

    private function getRequestField(Request $request, string $field): string
    {
        $value = $request->request->get($field, '');
        Assert::string($value);

        return $value;
    }

    private function applyToComplete(OrderInterface $order): void
    {
        if ($this->stateMachine->can($order, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_COMPLETE)) {
            $this->stateMachine->apply($order, OrderCheckoutTransitions::GRAPH, OrderCheckoutTransitions::TRANSITION_COMPLETE);
        }

        $this->entityManager->flush();
    }
}
