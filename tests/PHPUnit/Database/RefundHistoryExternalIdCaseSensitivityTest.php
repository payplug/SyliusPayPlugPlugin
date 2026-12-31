<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use PayPlug\SyliusPayPlugPlugin\Entity\RefundHistory;
use PayPlug\SyliusPayPlugPlugin\Repository\RefundHistoryRepositoryInterface;

/**
 * Pins how `payplug_refund_history.externalId` compares case on each engine, through the
 * repository call `RefundNotificationHandler` uses to recognise a refund it already recorded.
 *
 * MySQL/MariaDB (`utf8_unicode_ci`) finds the refund whatever the case. PostgreSQL compares
 * case-sensitively, so a refund id notified in another case would be recorded a second time;
 * PayPlug sends a refund id in a single case. The unquoted camelCase column is stored as
 * `externalid` on PostgreSQL and the ORM resolves it the same way.
 *
 * @group database
 */
final class RefundHistoryExternalIdCaseSensitivityTest extends DatabaseTestCase
{
    private RefundHistoryRepositoryInterface $refundHistoryRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $refundHistoryRepository = self::getContainer()->get('payplug.repository.payplug_refund_history');
        self::assertInstanceOf(RefundHistoryRepositoryInterface::class, $refundHistoryRepository);
        $this->refundHistoryRepository = $refundHistoryRepository;
    }

    public function testFindOneBy_withTheStoredCase_findsTheRefund(): void
    {
        $externalId = 're_AbC1_' . $this->suffix;
        $this->createRefundHistory($externalId);

        $refundHistory = $this->refundHistoryRepository->findOneBy(['externalId' => $externalId]);

        self::assertInstanceOf(RefundHistory::class, $refundHistory);
        self::assertSame($externalId, $refundHistory->getExternalId());
    }

    public function testFindOneBy_withAnotherCase_findsTheRefundOnMySql(): void
    {
        if ($this->isPostgreSql()) {
            self::markTestSkipped('MySQL/MariaDB only: PostgreSQL compares externalId case-sensitively.');
        }
        $this->createRefundHistory('re_AbC1_' . $this->suffix);

        $refundHistory = $this->refundHistoryRepository->findOneBy(['externalId' => 're_abc1_' . $this->suffix]);

        self::assertInstanceOf(RefundHistory::class, $refundHistory);
    }

    public function testFindOneBy_withAnotherCase_findsNothingOnPostgreSql(): void
    {
        if (!$this->isPostgreSql()) {
            self::markTestSkipped('PostgreSQL only: MySQL/MariaDB compare externalId case-insensitively.');
        }
        $this->createRefundHistory('re_AbC1_' . $this->suffix);

        $refundHistory = $this->refundHistoryRepository->findOneBy(['externalId' => 're_abc1_' . $this->suffix]);

        self::assertNull($refundHistory);
    }

    private function createRefundHistory(string $externalId): void
    {
        $refundHistory = new RefundHistory();
        $refundHistory->setExternalId($externalId);
        $refundHistory->setValue(100);
        $refundHistory->setProcessed(false);

        $this->persist($refundHistory, 'payplug_refund_history');
        $this->entityManager->clear();
    }
}
