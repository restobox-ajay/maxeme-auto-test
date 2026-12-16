<?php

declare(strict_types=1);

namespace App\Maxeme\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use App\Entity\AdminUser;
use App\Maxeme\Accounting\LineTax;
use App\Maxeme\Enum\WorkStatus;
use Doctrine\ORM\Mapping as ORM;

/**
 * One service on a repair order (the mockup's "job"): usually picked from the service catalogue,
 * which fills its name, price and lines; all three can then be changed. Its price is typed or
 * loaded from the service's default price, never calculated from the lines: the lines are advice
 * only, except charge-through ones, which add to the total. There is no quantity at this level.
 */
#[ORM\Entity]
#[ORM\Table(name: 'maxeme_repair_order_job')]
class RepairOrderJob
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: RepairOrder::class, inversedBy: 'jobs')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private RepairOrder $repairOrder;

    /** The catalogue service it came from, if any. */
    #[ORM\ManyToOne(targetEntity: ServiceItem::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ServiceItem $service = null;

    #[ORM\Column(length: 255)]
    private string $name = '';

    /** In dollars (CDN). */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $price = '0.00';

    /** QA #16: how many of the service (tires x4, coils x6); the price above is per unit. */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '1.00'])]
    private string $quantity = '1.00';

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    /** Who works on this service (mockup 169b599): a staff user with the Technician role, or none. */
    #[ORM\ManyToOne(targetEntity: AdminUser::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AdminUser $technician = null;

    #[ORM\Column(length: 20, enumType: WorkStatus::class, options: ['default' => 'not_started'])]
    private WorkStatus $workStatus = WorkStatus::NotStarted;

    /**
     * QA #25: when and how the customer approved this service. A service added after the quote was
     * approved has none until the added work is approved, so the quote tells approved from added.
     */
    #[ORM\Column(name: 'approved_at', nullable: true)]
    private ?\DateTimeImmutable $approvedAt = null;

    #[ORM\Column(name: 'approved_via', length: 20, nullable: true, enumType: \App\Maxeme\Enum\QuoteApproval::class)]
    private ?\App\Maxeme\Enum\QuoteApproval $approvedVia = null;

    /** The taxes it carries, frozen when it was added (its Tax Class then; LineTax), so a later change to the catalogue never re-taxes an issued repair order. */
    #[ORM\Column(name: 'charges_gst', options: ['default' => true])]
    private bool $chargesGst = true;

    #[ORM\Column(name: 'charges_pst', options: ['default' => true])]
    private bool $chargesPst = true;

    /** @var Collection<int, RepairOrderJobLine> */
    #[ORM\OneToMany(targetEntity: RepairOrderJobLine::class, mappedBy: 'job', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $lines;

    public function __construct(RepairOrder $repairOrder)
    {
        $this->repairOrder = $repairOrder;
        $this->lines = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function chargesGst(): bool { return $this->chargesGst; }
    public function chargesPst(): bool { return $this->chargesPst; }
    public function getTax(): LineTax { return new LineTax($this->chargesGst, $this->chargesPst); }

    public function setTax(LineTax $tax): self
    {
        $this->chargesGst = $tax->gst;
        $this->chargesPst = $tax->pst;

        return $this;
    }
    public function getRepairOrder(): RepairOrder { return $this->repairOrder; }

    /**
     * An empty service row: no name, no catalogue service, no lines and no price. The legacy import
     * left one on 700+ repair orders; it is not shown, printed or counted (RepairOrder::getJobs()),
     * and the next save of its repair order drops it.
     */
    public function isBlank(): bool
    {
        return trim($this->name) === '' && $this->service === null && $this->lines->isEmpty() && (float) $this->price === 0.0;
    }

    public function getService(): ?ServiceItem { return $this->service; }
    public function setService(?ServiceItem $service): self { $this->service = $service; return $this; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): self { $this->name = $name; return $this; }

    public function getPrice(): string { return $this->price; }
    public function setPrice(string $price): self { $this->price = $price; return $this; }

    public function getQuantity(): string { return $this->quantity; }
    public function setQuantity(string $quantity): self { $this->quantity = $quantity; return $this; }

    /** QA #16: what the service itself costs, quantity × price per unit, in cents. */
    public function getAmountCents(): int { return \App\Maxeme\Accounting\Money::times($this->quantity, $this->price); }

    public function getTechnician(): ?AdminUser { return $this->technician; }
    public function setTechnician(?AdminUser $technician): self { $this->technician = $technician; return $this; }
    public function getApprovedAt(): ?\DateTimeImmutable { return $this->approvedAt; }
    public function getApprovedVia(): ?\App\Maxeme\Enum\QuoteApproval { return $this->approvedVia; }
    public function isApproved(): bool { return $this->approvedAt !== null; }

    /** QA #25: the customer approved it (once: a later approval of added work leaves it as it was). */
    public function approve(\App\Maxeme\Enum\QuoteApproval $via, \DateTimeImmutable $at): void
    {
        if ($this->approvedAt === null) {
            $this->approvedAt = $at;
            $this->approvedVia = $via;
        }
    }

    public function getWorkStatus(): WorkStatus { return $this->workStatus; }
    public function setWorkStatus(WorkStatus $workStatus): self { $this->workStatus = $workStatus; return $this; }

    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): self { $this->position = $position; return $this; }

    /** @return list<RepairOrderJobLine> in order */
    public function getLines(): array { return array_values($this->lines->toArray()); }

    /** @param list<RepairOrderJobLine> $lines this service's, in order; one left out is deleted */
    public function replaceLines(array $lines): void
    {
        OrderedCollection::replace($this->lines, $lines, fn (RepairOrderJobLine $line): bool => $line->getJob() === $this, 'A line of another service cannot be added.');
    }

    /** @return list<RepairOrderJobLine> the lines the customer pays for on top of the price */
    public function getChargeThroughLines(): array
    {
        return array_values(array_filter($this->getLines(), static fn (RepairOrderJobLine $line): bool => $line->isChargeThrough()));
    }
}
