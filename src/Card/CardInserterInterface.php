<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Card;

use PayPlug\SyliusPayPlugPlugin\Entity\Card;

interface CardInserterInterface
{
    /**
     * Stores the card unless a card with the same external id and live mode is already stored.
     * A duplicate raises no database error, so a surrounding transaction stays usable.
     *
     * The card must be new and not managed by the ORM: a managed card would be inserted again by
     * the next flush and raise the unique constraint violation. Its customer and payment method
     * must already have a database id. The generated id is not set on the card, whose getId()
     * then throws a TypeError.
     *
     * @return bool true when the card was inserted, false when its alias was already stored
     */
    public function insertIfAbsent(Card $card): bool;
}
