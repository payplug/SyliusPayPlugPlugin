<?php

declare(strict_types=1);

namespace PayPlug\SyliusPayPlugPlugin\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Sylius\Component\Core\Model\PaymentInterface;

/**
 * A PayPlug id (payment, operation, refund, capture or cancellation id) recorded in a payment's
 * details, indexed so a notification carrying it resolves its payment by equality.
 *
 * @ORM\Entity()
 *
 * @ORM\Table(
 *     name="payplug_payment_reference",
 *     uniqueConstraints={@ORM\UniqueConstraint(name="UNIQ_payplug_payment_reference_reference", columns={"reference"})},
 *     indexes={@ORM\Index(name="idx_payplug_payment_reference_payment_id", columns={"payment_id"})}
 * )
 */
#[ORM\Entity]
#[ORM\Table(name: 'payplug_payment_reference')]
#[ORM\UniqueConstraint(name: 'UNIQ_payplug_payment_reference_reference', columns: ['reference'])]
#[ORM\Index(columns: ['payment_id'], name: 'idx_payplug_payment_reference_payment_id')]
class PayPlugPaymentReference
{
    /**
     * IDENTITY, not AUTO: PaymentReferenceSynchronizer inserts rows with raw SQL and no id, so the
     * column must carry its own default on every platform and DBAL version.
     *
     * @var int|null
     *
     * @ORM\Id()
     *
     * @ORM\GeneratedValue(strategy="IDENTITY")
     *
     * @ORM\Column(type="integer")
     */
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private $id;

    /**
     * @var PaymentInterface
     *
     * @ORM\ManyToOne(targetEntity="\Sylius\Component\Core\Model\PaymentInterface")
     *
     * @ORM\JoinColumn(name="payment_id", referencedColumnName="id", nullable=false, onDelete="CASCADE")
     */
    #[ORM\ManyToOne(targetEntity: PaymentInterface::class)]
    #[ORM\JoinColumn(name: 'payment_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private $payment;

    /**
     * @var string
     *
     * @ORM\Column(name="reference", type="string", length=255)
     */
    #[ORM\Column(name: 'reference', type: Types::STRING, length: 255)]
    private $reference;

    public function __construct(PaymentInterface $payment, string $reference)
    {
        $this->payment = $payment;
        $this->reference = $reference;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPayment(): PaymentInterface
    {
        return $this->payment;
    }

    public function getReference(): string
    {
        return $this->reference;
    }
}
