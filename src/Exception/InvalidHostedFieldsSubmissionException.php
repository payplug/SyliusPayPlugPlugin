<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Exception;

final class InvalidHostedFieldsSubmissionException extends \InvalidArgumentException
{
    public function __construct(
        string $message = '',
        public readonly ?string $field = null,
    ) {
        parent::__construct($message);
    }
}
