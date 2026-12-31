<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Entity;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PayPlug\SyliusPayPlugPlugin\Entity\PayPlugOperation;
use PHPUnit\Framework\TestCase;

final class EntityMappingTest extends TestCase
{
    public function testPayPlugOperation_namesItsOperationIdUniqueIndexLikeTheMigration(): void
    {
        $metadata = $this->metadata(PayPlugOperation::class);

        self::assertSame(
            ['UNIQ_payplug_upc_operation_operation_id' => ['columns' => ['operation_id']]],
            $metadata->table['uniqueConstraints'] ?? null,
        );
        self::assertNotTrue($metadata->getFieldMapping('operationId')->unique);
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function metadata(string $class): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        (new AttributeDriver([]))->loadMetadataForClass($class, $metadata);

        return $metadata;
    }
}
