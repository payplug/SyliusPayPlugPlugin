<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Console\Command;

use Doctrine\DBAL\Exception as DBALException;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceBackfiller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'payplug:payment-references:rebuild', description: 'Rebuild the PayPlug payment references from the payment details (safe to rerun)')]
final class RebuildPaymentReferencesCommand extends Command
{
    public function __construct(private PaymentReferenceBackfiller $backfiller)
    {
        parent::__construct();
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->backfiller->backfill();
        } catch (DBALException $exception) {
            $output->writeln(\sprintf('<error>Could not rebuild the PayPlug payment references: %s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('%d PayPlug payment references inserted.', $result->insertedReferences));
        $output->writeln(\sprintf('%d PayPlug payments skipped.', $result->skippedPayments));
        if ($result->skippedPayments > 0) {
            $output->writeln('<comment>The payplug log lists each skipped payment id and the reason.</comment>');
        }

        return Command::SUCCESS;
    }
}
