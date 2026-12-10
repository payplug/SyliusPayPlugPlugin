<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use PayPlug\SyliusPayPlugPlugin\Gateway\PayPlugGatewayFactory;
use PayPlug\SyliusPayPlugPlugin\PaymentReference\PaymentReferenceSynchronizer;
use PayPlug\SyliusPayPlugPlugin\Resolver\PaymentReferencesResolver;
use Sylius\Component\Core\Model\PaymentInterface;

/**
 * Keeps payplug_payment_reference in sync with the details of every PayPlug payment written
 * through Doctrine. postPersist and postUpdate run inside the flush transaction, so the references
 * are committed, or rolled back, together with the details they come from.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
final class PaymentReferenceDoctrineListener
{
    public function __construct(
        private PaymentReferencesResolver $referencesResolver,
        private PaymentReferenceSynchronizer $synchronizer,
    ) {
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $this->syncPayment($args->getObject());
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof PaymentInterface) {
            return;
        }

        $changeSet = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);
        if (!\array_key_exists('details', $changeSet)) {
            return;
        }

        $this->syncPayment($entity);
    }

    private function syncPayment(object $entity): void
    {
        if (!$entity instanceof PaymentInterface) {
            return;
        }

        $paymentId = $entity->getId();
        $factoryName = $entity->getMethod()?->getGatewayConfig()?->getFactoryName() ?? '';
        if (!\is_int($paymentId) || !\str_starts_with($factoryName, PayPlugGatewayFactory::FACTORY_NAME)) {
            return;
        }

        $this->synchronizer->sync($paymentId, $this->referencesResolver->fromDetails($entity->getDetails()));
    }
}
