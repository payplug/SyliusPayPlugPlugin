<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Validator;

use ApiPlatform\Validator\Exception\ValidationException;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Logs the refusal of the card fields of a Shop API payment request, and builds the validation error
 * the API answers with. Neither carries a submitted value.
 */
final class CardSubmissionRefusalFactory
{
    private const MESSAGE_PREFIX = 'payplug_sylius_payplug_plugin.card_submission.';

    public function __construct(
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    public function create(PaymentInterface $payment, string $reason, string $propertyPath): ValidationException
    {
        $this->logger->warning('[PayPlug] Card fields of a Shop API payment request refused.', [
            'sylius_payment_id' => $payment->getId(),
            'reason' => $reason,
        ]);
        $template = self::MESSAGE_PREFIX . $reason;

        return new ValidationException(new ConstraintViolationList([
            new ConstraintViolation($this->translator->trans($template, [], 'validators'), $template, [], null, $propertyPath, null),
        ]));
    }
}
