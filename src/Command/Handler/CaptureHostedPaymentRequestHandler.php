<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Command\Handler;

use PayPlug\SyliusPayPlugPlugin\Command\CaptureHostedPaymentRequest;
use PayPlug\SyliusPayPlugPlugin\Command\PaymentCaptureFlow;
use PayPlug\SyliusPayPlugPlugin\Exception\InvalidFrontUrlException;
use PayPlug\SyliusPayPlugPlugin\PaymentProcessing\HostedFieldsCaptureData;
use PayPlug\SyliusPayPlugPlugin\Resolver\LockedPaymentRequestResolver;
use PayPlug\SyliusPayPlugPlugin\Upc\AuthorizationDetails;
use PayPlug\SyliusPayPlugPlugin\Upc\CardDataFromPaymentMethodExtractor;
use PayPlug\SyliusPayPlugPlugin\Upc\OperationStatusFetcherInterface;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentCaptureContextBuilder;
use PayPlug\SyliusPayPlugPlugin\Upc\PaymentCaptureOutcomeApplier;
use PayPlug\SyliusPayPlugPlugin\Upc\PayplugCardPersister;
use PayPlug\SyliusPayPlugPlugin\Upc\UnifiedApiPaymentCreatorInterface;
use PayplugUnifiedCore\Dto\HostedFieldDto;
use PayplugUnifiedCore\Exceptions\ApiException;
use PayplugUnifiedCore\Exceptions\InvalidHostedFieldException;
use Psr\Log\LoggerInterface;
use Sylius\Abstraction\StateMachine\StateMachineInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Payment\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Model\PaymentRequestInterface;
use Sylius\Component\Payment\PaymentRequestTransitions;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final class CaptureHostedPaymentRequestHandler
{
    public function __construct(
        private LockedPaymentRequestResolver $paymentRequestResolver,
        private StateMachineInterface $stateMachine,
        private UnifiedApiPaymentCreatorInterface $unifiedApiPaymentCreator,
        private OperationStatusFetcherInterface $operationStatusFetcher,
        private PaymentCaptureContextBuilder $contextBuilder,
        private PaymentCaptureOutcomeApplier $outcomeApplier,
        private PayplugCardPersister $cardPersister,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(CaptureHostedPaymentRequest $captureHostedPaymentRequest): void
    {
        $paymentRequest = $this->paymentRequestResolver->resolve($captureHostedPaymentRequest);
        if (null === $paymentRequest) {
            return;
        }

        // The token is dropped once the capture ran, and a payment is charged only once: a message
        // handled after another one created the payment has nothing left to capture.
        if (\is_string($paymentRequest->getPayment()->getDetails()['hosted_fields_created_at'] ?? null)) {
            $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);

            return;
        }

        $this->capture($paymentRequest);
    }

    private function capture(PaymentRequestInterface $paymentRequest): void
    {
        /** @var PaymentInterface $payment */
        $payment = $paymentRequest->getPayment();
        $details = $payment->getDetails();
        $detailsWithoutToken = \array_diff_key($details, ['hosted_fields_token' => true]);

        try {
            $method = $this->contextBuilder->resolvePaymentMethod($payment);
            $hfToken = $this->resolveHostedFieldsToken($details);
            $amountAndCurrency = $this->contextBuilder->resolveAmountAndCurrency($payment);
            $accountId = $this->contextBuilder->resolveGatewayCredentials($method);

            $dto = $this->buildHostedFieldDto(
                $paymentRequest,
                $payment,
                $details,
                $hfToken,
                $amountAndCurrency,
                $accountId,
            );

            $output = $this->unifiedApiPaymentCreator->createPayment($dto, $method);
        } catch (InvalidFrontUrlException $e) {
            $payment->setDetails($detailsWithoutToken);
            $this->outcomeApplier->rejectFrontUrl($paymentRequest, $e, PaymentCaptureFlow::Hosted);

            return;
        } catch (ApiException | InvalidHostedFieldException | \LogicException $e) {
            $payment->setDetails($detailsWithoutToken);
            $this->outcomeApplier->failPaymentRequest($paymentRequest, $payment, $e, PaymentCaptureFlow::Hosted);

            return;
        }

        $hostedFieldsIds = $this->contextBuilder->resolveHostedFieldsIds($output->body);
        $createdDetails = [
            ...$detailsWithoutToken,
            'hosted_fields_created_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            ...$hostedFieldsIds,
        ];
        // Before applyOutcome() below, which reads this back to apply "authorize" rather than
        // "complete" for an authorization-only payment.
        $payment->setDetails($dto->common->capture ? $createdDetails : AuthorizationDetails::open($createdDetails, $output, $amountAndCurrency[0]));
        $this->outcomeApplier->warnWhenPaymentIdMissing($payment, PaymentCaptureFlow::Hosted, $hostedFieldsIds);

        $this->outcomeApplier->applyOutcome($paymentRequest, $payment, $output);

        $saveCard = true === ($details['hosted_fields_save_card'] ?? false);
        if ($saveCard && null !== $output->aliasId) {
            $unifiedApiOperationId = $hostedFieldsIds['hosted_fields_operation_id'] ?? null;
            $fetchedCardData = null !== $unifiedApiOperationId ? $this->fetchCardDataFromUnifiedApi($unifiedApiOperationId, $method) : [];
            $this->cardPersister->persist($output->aliasId, $payment, $method, $details, $fetchedCardData);
        }

        $this->stateMachine->apply($paymentRequest, PaymentRequestTransitions::GRAPH, PaymentRequestTransitions::TRANSITION_COMPLETE);
    }

    /** @param mixed[] $details */
    private function resolveHostedFieldsToken(array $details): string
    {
        $hfToken = $details['hosted_fields_token'] ?? null;
        if (!\is_string($hfToken) || '' === $hfToken) {
            throw new \LogicException('No hosted fields token found on the payment.');
        }

        return $hfToken;
    }

    /**
     * Any other value is refused by PayPlug with a 400, while a payment without a brand is accepted.
     *
     * @param mixed[] $details
     */
    private function resolveSelectedBrand(array $details): ?string
    {
        $brand = $details['hosted_fields_selected_brand'] ?? null;
        $brand = \is_string($brand) ? \strtoupper(\trim($brand)) : '';

        return \in_array($brand, HostedFieldsCaptureData::ALLOWED_BRANDS, true) ? $brand : null;
    }

    /**
     * @param mixed[] $details
     * @param array{0: int, 1: string} $amountAndCurrency
     */
    private function buildHostedFieldDto(
        PaymentRequestInterface $paymentRequest,
        PaymentInterface $payment,
        array $details,
        #[\SensitiveParameter]
        string $hfToken,
        array $amountAndCurrency,
        string $accountId,
    ): HostedFieldDto {
        [$amount, $currencyCode] = $amountAndCurrency;

        $order = $payment->getOrder();

        $common = $this->contextBuilder->buildCommonFields($accountId, $amount, $currencyCode, $paymentRequest, $order);

        $selectedBrand = $this->resolveSelectedBrand($details);
        $cardHolderName = $details['hosted_fields_card_holder_name'] ?? null;
        $fullName = \is_string($cardHolderName) && '' !== $cardHolderName
            ? $cardHolderName
            : $this->contextBuilder->resolveFullNameForCardDetails($order);
        $hasFullName = null !== $fullName;

        $saveCard = true === ($details['hosted_fields_save_card'] ?? false);
        $recurringMode = $saveCard ? 'ONE_CLICK' : null;

        $cardDetails = [];
        if ($hasFullName) {
            $cardDetails['fullName'] = $fullName;
        }
        if (null !== $selectedBrand) {
            $cardDetails['selectedBrand'] = $selectedBrand;
        }

        // saveFutureUsage is only requested alongside a fullName: the Unified API rejects an
        // alias-creation request (paymentMethod.saveFutureUsage: true) missing
        // paymentMethod.details.fullName, so requesting it without one would fail the entire
        // payment rather than just skip saving the card.
        /** @var array{details?: array{fullName?: string, selectedBrand?: string}, saveFutureUsage?: bool}|null $paymentMethodDetails */
        $paymentMethodDetails = match (true) {
            [] !== $cardDetails && $saveCard && $hasFullName => ['details' => $cardDetails, 'saveFutureUsage' => true],
            [] !== $cardDetails => ['details' => $cardDetails],
            default => null,
        };

        // Named arguments here (rather than positional) because HostedFieldDto's real
        // constructor interposes $recurringMode between $hfToken and $browser/$customer —
        // positional args would silently misalign.
        return new HostedFieldDto(
            $common,
            $hfToken,
            recurringMode: $recurringMode,
            browser: $this->contextBuilder->buildBrowserDto(),
            customer: $this->contextBuilder->buildCustomerDto($order),
            paymentMethod: $paymentMethodDetails,
        );
    }

    /**
     * The Unified API's alias-creation response carries only the alias id, no card metadata — the
     * card's real brand/last4/expiration only show up on the operation resource, fetched here via
     * the existing OperationStatusFetcherInterface (already used by StatusHostedPaymentRequestHandler
     * for its 3DS polling fallback) rather than a second, duplicate client. Best-effort: any
     * failure (API error, unexpected shape) is logged and swallowed rather than propagated, since
     * this only enriches the card being persisted — PayplugCardPersister::persist()'s own
     * $details-based fallback values already cover the case where this fetch fails or a field
     * turns out to be absent.
     *
     * @return array{aliasId?: string, brand?: string, last4?: string, expirationMonth?: int, expirationYear?: int}
     */
    private function fetchCardDataFromUnifiedApi(string $operationId, PaymentMethodInterface $method): array
    {
        try {
            $response = $this->operationStatusFetcher->getOperation($operationId, $method);
        } catch (ApiException $e) {
            $this->logger->error('[PayPlug][UPC] Failed to fetch operation for card metadata.', [
                'unified_api_operation_id' => $operationId,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        return CardDataFromPaymentMethodExtractor::extract($response['body']);
    }
}
