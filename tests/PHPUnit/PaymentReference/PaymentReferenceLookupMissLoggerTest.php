<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\PaymentReference;

use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceLookupMissLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class PaymentReferenceLookupMissLoggerTest extends TestCase
{
    public function testLog_warnsWithTheRebuildHintAndTheId(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())->method('warning')
            ->with(self::stringContains('bin/console payplug:payment-references:rebuild'), ['payplug_id' => 'pay_1']);

        PaymentReferenceLookupMissLogger::log($logger, 'pay_1');
    }

    public function testLog_keepsAnIdOf64CharactersWhole(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $id = \str_repeat('a', 64);

        $logger->expects(self::once())->method('warning')->with(self::anything(), ['payplug_id' => $id]);

        PaymentReferenceLookupMissLogger::log($logger, $id);
    }

    public function testLog_truncatesALongerIdTo64CharactersWithoutSplittingAMultibyteCharacter(): void
    {
        $logger = $this->createMock(LoggerInterface::class);

        $logger->expects(self::once())->method('warning')->with(self::anything(), ['payplug_id' => \str_repeat('é', 64)]);

        PaymentReferenceLookupMissLogger::log($logger, \str_repeat('é', 10000));
    }
}
