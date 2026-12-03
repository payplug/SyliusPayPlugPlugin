<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Database;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;
use Sylius\Component\Resource\Repository\RepositoryInterface;

/**
 * Pins how `payplug_cards.external_id` compares case on each engine, through the same
 * repository call and unique index `PaymentNotificationHandler` relies on to save a card once.
 *
 * MySQL/MariaDB: the table is `utf8_unicode_ci`, so lookups and the unique index ignore case.
 * PostgreSQL: the column uses the deterministic default collation, so both are case-sensitive and
 * two aliases differing only by case are two cards. PayPlug sends an alias in a single case, so
 * this only matters for ids altered outside PayPlug.
 *
 * @group database
 */
final class CardExternalIdCaseSensitivityTest extends DatabaseTestCase
{
    private RepositoryInterface $cardRepository;

    private int $customerId;

    private int $paymentMethodId;

    protected function setUp(): void
    {
        parent::setUp();

        $cardRepository = self::getContainer()->get('payplug.repository.payplug_card');
        self::assertInstanceOf(RepositoryInterface::class, $cardRepository);
        $this->cardRepository = $cardRepository;
        $this->customerId = $this->createCustomer();
        $this->paymentMethodId = $this->createPaymentMethod();
    }

    public function testFindOneBy_withTheStoredCase_findsTheCard(): void
    {
        $externalId = 'card_AbC1_' . $this->suffix;
        $this->insertCard($externalId, true);

        $card = $this->cardRepository->findOneBy(['externalId' => $externalId, 'isLive' => true]);

        self::assertInstanceOf(Card::class, $card);
        self::assertSame($externalId, $card->getExternalId());
    }

    public function testFindOneBy_withAnotherCase_findsTheCardOnMySqlOnly(): void
    {
        $this->insertCard('card_AbC1_' . $this->suffix, true);

        $card = $this->cardRepository->findOneBy(['externalId' => 'card_abc1_' . $this->suffix, 'isLive' => true]);

        if ($this->isPostgreSql()) {
            self::assertNull($card);

            return;
        }
        self::assertInstanceOf(Card::class, $card);
    }

    public function testInsert_withTheSameExternalIdAndIsLive_isRejected(): void
    {
        $this->insertCard('card_Dup_' . $this->suffix, true);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->insertCard('card_Dup_' . $this->suffix, true);
    }

    public function testInsert_withTheSameExternalIdInAnotherCase_isRejectedOnMySqlOnly(): void
    {
        $this->insertCard('card_Dup_' . $this->suffix, true);

        if ($this->isPostgreSql()) {
            $this->insertCard('card_dup_' . $this->suffix, true);
            self::assertSame(2, $this->countCards('card_dup_' . $this->suffix));

            return;
        }
        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertCard('card_dup_' . $this->suffix, true);
    }

    public function testInsert_withTheSameExternalIdAndAnotherIsLive_isAccepted(): void
    {
        $this->insertCard('card_Dup_' . $this->suffix, true);
        $this->insertCard('card_Dup_' . $this->suffix, false);

        self::assertSame(2, $this->countCards('card_Dup_' . $this->suffix));
    }

    public function testExternalIdColumn_isCaseInsensitiveOnMySqlAndCaseSensitiveOnPostgreSql(): void
    {
        if ($this->isPostgreSql()) {
            $isDeterministic = $this->connection->fetchOne(
                "SELECT c.collisdeterministic FROM pg_attribute a JOIN pg_collation c ON c.oid = a.attcollation
                WHERE a.attrelid = 'payplug_cards'::regclass AND a.attname = 'external_id'",
            );
            self::assertTrue($isDeterministic);

            return;
        }
        $collation = $this->connection->fetchOne(
            "SELECT COLLATION_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payplug_cards' AND COLUMN_NAME = 'external_id'",
        );
        self::assertIsString($collation);
        self::assertStringEndsWith('_ci', $collation);
    }

    private function countCards(string $externalIdInAnyCase): int
    {
        return $this->fetchInt(
            'SELECT COUNT(*) FROM payplug_cards WHERE LOWER(external_id) = LOWER(?)',
            [$externalIdInAnyCase],
        );
    }

    private function insertCard(string $externalId, bool $isLive): void
    {
        $this->insertRow('payplug_cards', [
            'external_id' => $externalId,
            'last4' => '0001',
            'country' => 'FR',
            'exp_month' => 12,
            'exp_year' => 2030,
            'brand' => 'Visa',
            'is_live' => $isLive,
            'customer_id' => $this->customerId,
            'paymentMethod_id' => $this->paymentMethodId,
        ], ['is_live' => Types::BOOLEAN]);
    }
}
