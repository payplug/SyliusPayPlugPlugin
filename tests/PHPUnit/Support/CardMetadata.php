<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Support;

use Doctrine\ORM\Id\IdentityGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PayPlug\SyliusPayPlugPlugin\Entity\Card;

/**
 * The Card mapping read from its attributes, with the reflection the metadata factory would
 * initialise first, and an identity generator.
 */
final class CardMetadata
{
    /**
     * @return ClassMetadata<Card>
     */
    public static function load(): ClassMetadata
    {
        $metadata = new ClassMetadata(Card::class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        (new AttributeDriver([\dirname(__DIR__, 3) . '/src/Entity']))->loadMetadataForClass(Card::class, $metadata);
        $metadata->idGenerator = new IdentityGenerator();

        return $metadata;
    }
}
