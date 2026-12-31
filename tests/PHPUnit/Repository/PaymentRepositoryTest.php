<?php

declare(strict_types=1);

namespace Tests\PayPlug\SyliusPayPlugPlugin\PHPUnit\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use PayPlug\SyliusPayPlugPlugin\Entity\PayPlugPaymentReference;
use PayPlug\SyliusPayPlugPlugin\Repository\PaymentRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sylius\Component\Core\Model\Payment;

final class PaymentRepositoryTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;

    /** @var EntityRepository<PayPlugPaymentReference>&MockObject */
    private EntityRepository&MockObject $referenceRepository;

    private PaymentRepository $repository;

    protected function setUp(): void
    {
        $this->referenceRepository = $this->createMock(EntityRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('getRepository')
            ->with(PayPlugPaymentReference::class)
            ->willReturn($this->referenceRepository);

        $this->repository = new PaymentRepository($this->entityManager, new ClassMetadata(Payment::class));
    }

    public function testFindOneByPayPlugPaymentId_returnsThePaymentOwningTheReference(): void
    {
        $payment = new Payment();
        $this->referenceRepository->expects(self::once())->method('findOneBy')
            ->with(['reference' => 'pay_1'])
            ->willReturn(new PayPlugPaymentReference($payment, 'pay_1'));

        self::assertSame($payment, $this->repository->findOneByPayPlugPaymentId('pay_1'));
    }

    public function testFindOneByPayPlugPaymentId_withAnUnknownId_returnsNull(): void
    {
        $this->referenceRepository->method('findOneBy')->willReturn(null);

        self::assertNull($this->repository->findOneByPayPlugPaymentId('pay_unknown'));
    }

    /**
     * PayPlug ids are case sensitive, while MySQL's default collations compare case-insensitively.
     */
    public function testFindOneByPayPlugPaymentId_whenTheStoredReferenceDiffersByCase_returnsNull(): void
    {
        $this->referenceRepository->method('findOneBy')
            ->willReturn(new PayPlugPaymentReference(new Payment(), 'pay_ABC'));

        self::assertNull($this->repository->findOneByPayPlugPaymentId('pay_abc'));
    }

    public function testFindOneByPayPlugPaymentId_neverScansThePaymentDetails(): void
    {
        $this->referenceRepository->method('findOneBy')->willReturn(null);

        $this->entityManager->expects(self::never())->method('createQueryBuilder');

        $this->repository->findOneByPayPlugPaymentId('%');
    }
}
