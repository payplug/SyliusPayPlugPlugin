<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\PaymentReference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Webmozart\Assert\Assert;

/**
 * Makes the payplug_payment_reference rows of payments mirror the PayPlug ids of their details.
 *
 * Plain SELECT, DELETE and multi-row INSERT statements only, so the same code runs on MySQL, MariaDB
 * and PostgreSQL. Reference ownership is compared case-insensitively because a case-insensitive MySQL
 * collation treats ids differing only by case as the same unique key.
 */
final class PaymentReferenceSynchronizer
{
    public const TABLE = 'payplug_payment_reference';

    /** Rows per INSERT statement, 2 parameters each: well below the placeholder limits of every platform. */
    private const INSERT_CHUNK_SIZE = 500;

    public function __construct(
        private Connection $connection,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $references
     */
    public function sync(int $paymentId, array $references): PaymentReferenceSyncResult
    {
        return $this->syncMany([$paymentId => $references])[$paymentId];
    }

    /**
     * Syncs several payments with one SELECT, at most one DELETE and one INSERT per 500 new rows,
     * whatever their number. Payments are handled in the given order: when two of them hold the same
     * id, the first one gets it, as if each had been synced on its own.
     *
     * @param array<int, list<string>> $referencesByPaymentId
     *
     * @return array<int, PaymentReferenceSyncResult> keyed by payment id
     */
    public function syncMany(array $referencesByPaymentId): array
    {
        if ([] === $referencesByPaymentId) {
            return [];
        }

        [$owners, $ownedRows] = $this->fetchExistingRows($referencesByPaymentId);

        $staleRowIds = [];
        $newRows = [];
        $results = [];
        foreach ($referencesByPaymentId as $paymentId => $references) {
            $ownedReferences = $ownedRows[$paymentId] ?? [];
            \array_push($staleRowIds, ...$this->releaseStaleRows($paymentId, $ownedReferences, $references, $owners));
            $results[$paymentId] = $this->claimNewReferences($paymentId, \array_diff($references, $ownedReferences), $owners, $newRows);
        }

        $this->deleteRows($staleRowIds);
        $this->insertRows($newRows);

        return $results;
    }

    /**
     * Returns the ids of the payment's rows whose reference left its details, and frees those
     * references for the payments synced after it.
     *
     * @param array<int, string> $ownedReferences the payment's stored references, keyed by row id
     * @param list<string> $references
     * @param array<string, int> $owners the owner of each reference, lowercased
     *
     * @return list<int>
     */
    private function releaseStaleRows(int $paymentId, array $ownedReferences, array $references, array &$owners): array
    {
        $staleRowIds = [];
        foreach ($ownedReferences as $rowId => $ownedReference) {
            if (\in_array($ownedReference, $references, true)) {
                continue;
            }

            $staleRowIds[] = $rowId;
            if (($owners[\mb_strtolower($ownedReference)] ?? null) === $paymentId) {
                unset($owners[\mb_strtolower($ownedReference)]);
            }
        }

        return $staleRowIds;
    }

    /**
     * Queues the references no other payment holds for insertion, and skips the others.
     *
     * @param array<string> $missingReferences
     * @param array<string, int> $owners the owner of each reference, lowercased
     * @param list<array{string, int}> $newRows
     */
    private function claimNewReferences(
        int $paymentId,
        array $missingReferences,
        array &$owners,
        array &$newRows,
    ): PaymentReferenceSyncResult {
        $inserted = 0;
        $skipped = 0;
        foreach ($missingReferences as $reference) {
            $ownerId = $owners[\mb_strtolower($reference)] ?? null;
            if ($paymentId === $ownerId) {
                // a case variant of an id this payment already holds: the unique index may refuse it
                continue;
            }

            if (null !== $ownerId) {
                $this->logger->warning('[PayPlug] PayPlug reference already recorded for another payment, not reassigned.', [
                    'reference' => $reference,
                    'payment_id' => $paymentId,
                    'owner_payment_id' => $ownerId,
                ]);
                ++$skipped;

                continue;
            }

            $newRows[] = [$reference, $paymentId];
            $owners[\mb_strtolower($reference)] = $paymentId;
            ++$inserted;
        }

        return new PaymentReferenceSyncResult($inserted, $skipped);
    }

    /**
     * @param array<int, list<string>> $referencesByPaymentId
     *
     * @return array{array<string, int>, array<int, array<int, string>>} the owner of each stored
     *                                                                     reference, lowercased, and the
     *                                                                     rows of the synced payments,
     *                                                                     keyed by row id
     */
    private function fetchExistingRows(array $referencesByPaymentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, reference, payment_id FROM ' . self::TABLE . ' WHERE payment_id IN (?) OR reference IN (?)',
            [\array_keys($referencesByPaymentId), \array_values(\array_unique(\array_merge(...\array_values($referencesByPaymentId))))],
            [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
        );

        $owners = [];
        $ownedRows = [];
        foreach ($rows as $row) {
            $rowId = $row['id'];
            $reference = $row['reference'];
            $ownerId = $row['payment_id'];
            Assert::numeric($rowId);
            Assert::string($reference);
            Assert::numeric($ownerId);
            $ownerId = (int) $ownerId;

            $owners[\mb_strtolower($reference)] = $ownerId;
            if (\array_key_exists($ownerId, $referencesByPaymentId)) {
                $ownedRows[$ownerId][(int) $rowId] = $reference;
            }
        }

        return [$owners, $ownedRows];
    }

    /**
     * @param list<int> $rowIds
     */
    private function deleteRows(array $rowIds): void
    {
        if ([] === $rowIds) {
            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM ' . self::TABLE . ' WHERE id IN (?)',
            [$rowIds],
            [ArrayParameterType::INTEGER],
        );
    }

    /**
     * @param list<array{string, int}> $rows reference and payment id
     */
    private function insertRows(array $rows): void
    {
        foreach (\array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
            $params = [];
            $types = [];
            foreach ($chunk as [$reference, $paymentId]) {
                \array_push($params, $reference, $paymentId);
                \array_push($types, ParameterType::STRING, ParameterType::INTEGER);
            }

            $this->connection->executeStatement(
                'INSERT INTO ' . self::TABLE . ' (reference, payment_id) VALUES ' . \implode(', ', \array_fill(0, \count($chunk), '(?, ?)')),
                $params,
                $types,
            );
        }
    }
}
