<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Controller;

use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnStatus;
use PayPlug\SyliusPayPlugPlugin\Url\FrontReturnUrls;
use PayPlug\SyliusPayPlugPlugin\Url\FrontUrlResolver;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProvider;
use PayPlug\SyliusPayPlugPlugin\Url\ReturnUrlProviderInterface;
use Psr\Log\LoggerInterface;
use Sylius\Bundle\PaymentBundle\Announcer\PaymentRequestAnnouncerInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Factory\PaymentRequestFactoryInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\Repository\PaymentRequestRepositoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Where PayPlug sends the shopper's browser back when the payment request carried a front URL:
 * the payment status is finalised here, like on the Shop after-pay page, then the shopper is
 * redirected to the front. A browser navigation target for PayPlug, so it answers with a redirect
 * rather than the JSON of the front-called endpoints.
 */
#[AsController]
final class PaymentRequestReturnController
{
    /**
     * @param PaymentRequestRepositoryInterface<PaymentRequestInterface> $paymentRequestRepository
     * @param PaymentRequestFactoryInterface<PaymentRequestInterface> $paymentRequestFactory
     */
    public function __construct(
        private PaymentRequestRepositoryInterface $paymentRequestRepository,
        private PaymentRequestFactoryInterface $paymentRequestFactory,
        private PaymentRequestAnnouncerInterface $paymentRequestAnnouncer,
        private FrontUrlResolver $frontUrlResolver,
        private ReturnUrlProviderInterface $returnUrlProvider,
        private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/payplug/payment-requests/{hash}/return',
        name: ReturnUrlProvider::RETURN_ROUTE,
        requirements: ['hash' => Requirement::UUID],
        methods: ['GET'],
    )]
    public function __invoke(string $hash): RedirectResponse
    {
        /** @var PaymentRequestInterface|null $capturePaymentRequest */
        $capturePaymentRequest = $this->paymentRequestRepository->find($hash);
        if (null === $capturePaymentRequest || !$this->isPayplugCapture($capturePaymentRequest)) {
            throw new NotFoundHttpException(\sprintf('The payment request "%s" does not exist.', $hash));
        }

        $statusPaymentRequest = $this->paymentRequestFactory->createFromPaymentRequest($capturePaymentRequest);
        $statusPaymentRequest->setAction(PaymentRequestInterface::ACTION_STATUS);
        $this->paymentRequestRepository->add($statusPaymentRequest);
        $this->paymentRequestAnnouncer->dispatchPaymentRequestCommand($statusPaymentRequest);

        $payment = $statusPaymentRequest->getPayment();
        $target = $this->resolveFrontUrls($capturePaymentRequest)->targetFor(FrontReturnStatus::fromPaymentState($payment->getState()));
        if (null === $target && $payment instanceof PaymentInterface) {
            $target = $this->returnUrlProvider->getFinalUrl($payment);
        }

        if (null === $target) {
            throw new BadRequestHttpException('No return URL for this payment request.');
        }

        return new RedirectResponse($target);
    }

    private function isPayplugCapture(PaymentRequestInterface $paymentRequest): bool
    {
        return PaymentRequestInterface::ACTION_CAPTURE === $paymentRequest->getAction() &&
            \str_contains($paymentRequest->getMethod()->getGatewayConfig()?->getFactoryName() ?? '', 'payplug');
    }

    /**
     * Checked again here: the allowlist may have changed since the payment request was created.
     */
    private function resolveFrontUrls(PaymentRequestInterface $capturePaymentRequest): FrontReturnUrls
    {
        try {
            return $this->frontUrlResolver->resolve($capturePaymentRequest);
        } catch (InvalidFrontUrlException $exception) {
            $this->logger->warning('[PayPlug] Front return URL rejected on return from PayPlug.', [
                'field' => $exception->getField(),
                'reason' => $exception->getReason(),
            ]);

            return new FrontReturnUrls();
        }
    }
}
