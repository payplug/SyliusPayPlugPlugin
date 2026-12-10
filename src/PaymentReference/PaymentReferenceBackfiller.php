<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentReference;

use Doctrine\DBAL\Connection;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use Psr\Log\LoggerInterface;
use Webmozart\Assert\Assert;

/**
 * Rebuilds payplug_payment_reference from the details of every payment of a PayPlug gateway.
 *
 * Payments are read in id-keyed batches and their details JSON is decoded in PHP rather than with
 * database JSON functions, so the same code runs on MySQL, MariaDB and PostgreSQL. Each batch is
 * synced at once: one SELECT of its existing references, at most one DELETE and multi-row INSERTs,
 * so the cost grows with the number of batches, not of payments. Safe to rerun: a batch already in
 * sync costs two SELECTs and writes nothing.
 */
final class PaymentReferenceBackfiller
{
    public function __construct(
        private Connection $connection,
        private PaymentReferencesResolver $referencesResolver,
        private PaymentReferenceSynchronizer $synchronizer,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * $useTransactions wraps each batch in a transaction. The migration turns it off: on MySQL and
     * MariaDB the DDL of earlier migrations commits implicitly while DBAL still counts their
     * transactions as open, so a transaction opened here would become a savepoint in a transaction
     * that no longer exists. Without it each statement (a batch's DELETE, each of its INSERTs)
     * commits on its own, and a rerun completes whatever an interrupted backfill left.
     */
    public function backfill(int $batchSize = 500, bool $useTransactions = true): PaymentReferenceBackfillResult
    {
        $sql = $this->connection->getDatabasePlatform()->modifyLimitQuery(
            'SELECT p.id, p.details FROM sylius_payment p' .
            ' INNER JOIN sylius_payment_method m ON m.id = p.method_id' .
            ' INNER JOIN sylius_gateway_config g ON g.id = m.gateway_config_id' .
            ' WHERE g.factory_name LIKE ? AND p.id > ?' .
            ' ORDER BY p.id',
            $batchSize,
        );

        $inserted = 0;
        $skipped = 0;
        $lastPaymentId = 0;
        do {
            $rows = $this->connection->fetchAllAssociative($sql, [PayPlugGatewayFactory::FACTORY_NAME . '%', $lastPaymentId]);
            $batchResult = $useTransactions
                ? $this->connection->transactional(fn (): PaymentReferenceBackfillResult => $this->syncRows($rows))
                : $this->syncRows($rows);
            $inserted += $batchResult->insertedReferences;
            $skipped += $batchResult->skippedPayments;
            $lastRow = \end($rows);
            if (false !== $lastRow) {
                $lastPaymentId = self::paymentId($lastRow);
            }
        } while (\count($rows) === $batchSize);

        return new PaymentReferenceBackfillResult($inserted, $skipped);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function syncRows(array $rows): PaymentReferenceBackfillResult
    {
        $skipped = 0;
        $referencesByPaymentId = [];
        foreach ($rows as $row) {
            $paymentId = self::paymentId($row);
            if (null === $row['details']) {
                continue;
            }

            $details = $this->decodeDetails($paymentId, $row['details']);
            if (null === $details) {
                ++$skipped;

                continue;
            }

            $referencesByPaymentId[$paymentId] = $this->referencesResolver->fromDetails($details);
        }

        $inserted = 0;
        foreach ($this->synchronizer->syncMany($referencesByPaymentId) as $result) {
            $inserted += $result->inserted;
            if ($result->skipped > 0) {
                ++$skipped;
            }
        }

        return new PaymentReferenceBackfillResult($inserted, $skipped);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function paymentId(array $row): int
    {
        $paymentId = $row['id'];
        Assert::numeric($paymentId);

        return (int) $paymentId;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function decodeDetails(int $paymentId, mixed $rawDetails): ?array
    {
        $details = \is_string($rawDetails) ? \json_decode($rawDetails, true) : null;
        if (!\is_array($details)) {
            $this->logger->warning('[PayPlug] Payment details are not a JSON object, PayPlug references not rebuilt.', [
                'payment_id' => $paymentId,
            ]);

            return null;
        }

        return $details;
    }
}
