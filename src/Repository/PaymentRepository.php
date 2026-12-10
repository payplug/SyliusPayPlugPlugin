<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Repository;

use PayPlug\SyliusPayPlugPlugin\Entity\PayPlugPaymentReference;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use Sylius\Bundle\CoreBundle\Doctrine\ORM\PaymentRepository as BasePaymentRepository;
use Sylius\Component\Core\Model\PaymentInterface;

final class PaymentRepository extends BasePaymentRepository implements PaymentRepositoryInterface
{
    public function findAllActiveByGatewayFactoryName(string $gatewayFactoryName): array
    {
        return $this->createQueryBuilder('o')
            ->innerJoin('o.method', 'method')
            ->innerJoin('method.gatewayConfig', 'gatewayConfig')
            ->where('gatewayConfig.factoryName = :gatewayFactoryName')
            ->andWhere('o.state = :stateNew OR o.state = :stateProcessing')
            ->setParameter('gatewayFactoryName', $gatewayFactoryName)
            ->setParameter('stateNew', PaymentInterface::STATE_NEW)
            ->setParameter('stateProcessing', PaymentInterface::STATE_PROCESSING)
            ->getQuery()
            ->getResult()
        ;
    }

    public function findOneByPayPlugPaymentId(string $payplugPaymentId): ?PaymentInterface
    {
        $reference = $this->getEntityManager()
            ->getRepository(PayPlugPaymentReference::class)
            ->findOneBy(['reference' => $payplugPaymentId])
        ;

        // PayPlug ids are case sensitive; MySQL's default collations match them case-insensitively.
        if (null === $reference || $reference->getReference() !== $payplugPaymentId) {
            return null;
        }

        return $reference->getPayment();
    }

    /**
     * @return array<PaymentInterface>
     */
    public function findAllAuthorizedOlderThanDays(int $days, ?string $gatewayFactoryName = null): array
    {
        if (null === $gatewayFactoryName) {
            // For now, only this gateway support authorized payments
            $gatewayFactoryName = PayPlugGatewayFactory::FACTORY_NAME;
        }

        $date = (new \DateTime())->modify(sprintf('-%d days', $days));

        return $this->createQueryBuilder('o')
            ->innerJoin('o.method', 'method')
            ->innerJoin('method.gatewayConfig', 'gatewayConfig')
            ->where('o.state = :state')
            ->andWhere('o.updatedAt < :date')
            ->andWhere('gatewayConfig.factoryName = :factoryName')
            ->setParameter('state', PaymentInterface::STATE_AUTHORIZED)
            ->setParameter('factoryName', $gatewayFactoryName)
            ->setParameter('date', $date)
            ->getQuery()
            ->getResult()
        ;
    }
}
