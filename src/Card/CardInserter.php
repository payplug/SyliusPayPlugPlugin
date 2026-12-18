<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Card;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;

/**
 * Inserts through the DBAL connection of the entity manager owning Card, outside the unit of work:
 * the card is not managed afterwards and nothing else is flushed.
 */
final class CardInserter implements CardInserterInterface
{
    public function __construct(private ManagerRegistry $managerRegistry)
    {
    }

    public function insertIfAbsent(Card $card): bool
    {
        $entityManager = $this->managerRegistry->getManagerForClass(Card::class);
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \LogicException(sprintf('%s is not managed by a Doctrine ORM entity manager.', Card::class));
        }

        $connection = $entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $metadata = $entityManager->getClassMetadata(Card::class);
        $quoteStrategy = $entityManager->getConfiguration()->getQuoteStrategy();
        $column = static fn (string $field): string => $quoteStrategy->getColumnName($field, $metadata, $platform);
        $joinColumn = static function (string $field) use ($quoteStrategy, $metadata, $platform): string {
            $association = $metadata->getAssociationMapping($field);
            \assert($association->isToOneOwningSide());

            return $quoteStrategy->getJoinColumnName($association->joinColumns[0], $metadata, $platform);
        };
        $idColumn = $column($metadata->getSingleIdentifierFieldName());

        if ($platform instanceof PostgreSQLPlatform || $platform instanceof SqlitePlatform) {
            $onDuplicate = sprintf('ON CONFLICT (%s, %s) DO NOTHING', $column('externalId'), $column('isLive'));
        } elseif ($platform instanceof AbstractMySQLPlatform) {
            $onDuplicate = sprintf('ON DUPLICATE KEY UPDATE %s = %s', $idColumn, $idColumn);
        } else {
            throw new \LogicException(sprintf('Saving a card is not supported on %s.', $platform::class));
        }

        /** @var array<string, array{mixed, string}> $values column => [value, DBAL type] */
        $values = [];
        if (!$metadata->idGenerator->isPostInsertGenerator()) {
            $values[$idColumn] = [$metadata->idGenerator->generateId($entityManager, $card), Types::INTEGER];
        }
        $values += [
            $column('externalId') => [$card->getExternalId(), Types::STRING],
            $column('last4') => [$card->getLast4(), Types::STRING],
            $column('countryCode') => [$card->getCountryCode(), Types::STRING],
            $column('expirationMonth') => [$card->getExpirationMonth(), Types::INTEGER],
            $column('expirationYear') => [$card->getExpirationYear(), Types::INTEGER],
            $column('brand') => [$card->getBrand(), Types::STRING],
            $column('isLive') => [$card->isLive(), Types::BOOLEAN],
            $joinColumn('customer') => [$card->getCustomer()->getId(), Types::INTEGER],
            $joinColumn('paymentMethod') => [$card->getPaymentMethod()->getId(), Types::INTEGER],
        ];

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s) %s',
            $quoteStrategy->getTableName($metadata, $platform),
            implode(', ', array_keys($values)),
            implode(', ', array_fill(0, \count($values), '?')),
            $onDuplicate,
        );

        return 1 === $connection->executeStatement(
            $sql,
            array_column($values, 0),
            array_column($values, 1),
        );
    }
}
