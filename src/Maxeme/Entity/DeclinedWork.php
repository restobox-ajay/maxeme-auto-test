<?php

declare(strict_types=1);

namespace App\Maxeme\Entity;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Accounting\Quantity;
use App\Maxeme\Dto\ServiceLineData;
use App\Maxeme\Repository\DeclinedWorkRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * QA #46: a service the customer said no to. The quote is accepted or declined as a whole (QA #48's
 * decision), so the writer takes the declined service off the repair order before the customer
 * approves; it is kept here, as it was (name, quantity, price per unit, its lines), instead of being
 * lost. Not charged. It can be added back to this repair order or to a later one for the same vehicle
 * (carriedTo), and open ones make the Declined Work follow-up list.
 */
#[ORM\Entity(repositoryClass: DeclinedWorkRepository::class)]
#[ORM\Table(name: 'maxeme_declined_work')]
#[ORM\Index(name: 'idx_maxeme_declined_work_declined_at', columns: ['declined_at'])]
class DeclinedWork
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Optimistic-lock version: bumped by every save, and by the claim of {@see \App\Maxeme\Concurrency\VersionGuard}.
     * A request carries the one it read; if the stored one moved on, the request is refused (#802).
     */
    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    /** The repair order it was declined on. */
    #[ORM\ManyToOne(targetEntity: RepairOrder::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private RepairOrder $repairOrder;

    /** The catalogue service it was, if any. */
    #[ORM\ManyToOne(targetEntity: ServiceItem::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ServiceItem $service = null;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $quantity;

    /** Per unit, in dollars (CDN). */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $price;

    /** What it would have cost before tax: quantity × price plus its charge-through lines. */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $amount;

    /**
     * Its lines as they were (ServiceLineData's fields), to put back when it is added again.
     *
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(name: 'line_items', type: 'json')]
    private array $lines = [];

    #[ORM\Column(name: 'declined_at')]
    private \DateTimeImmutable $declinedAt;

    /** Why, when the writer said (e.g. the whole quote was declined). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $reason = null;

    /** The repair order it was added back to, once it is. */
    #[ORM\ManyToOne(targetEntity: RepairOrder::class)]
    #[ORM\JoinColumn(name: 'carried_to_id', nullable: true, onDelete: 'SET NULL')]
    private ?RepairOrder $carriedTo = null;

    #[ORM\Column(name: 'carried_at', nullable: true)]
    private ?\DateTimeImmutable $carriedAt = null;

    private function __construct(RepairOrder $repairOrder, string $name)
    {
        $this->repairOrder = $repairOrder;
        $this->name = $name;
        $this->declinedAt = new \DateTimeImmutable();
    }

    /** A copy of $job (on $repairOrder) as it stands, for the declined list. */
    public static function ofJob(RepairOrderJob $job, RepairOrder $repairOrder, ?string $reason = null): self
    {
        $declined = new self($repairOrder, mb_substr(trim($job->getName()) !== '' ? $job->getName() : 'Service', 0, 255));
        $declined->service = $job->getService();
        $declined->quantity = Quantity::normalize($job->getQuantity());
        $declined->price = (string) Money::rounded($job->getPrice());
        $cents = $job->getAmountCents();
        foreach ($job->getChargeThroughLines() as $line) {
            $cents += $line->getExtendedCents();
        }
        $declined->amount = Money::fromCents($cents);
        $declined->lines = array_map(static function (RepairOrderJobLine $line): array {
            $data = ServiceLineData::fromEntity($line);

            return ['type' => $data->type, 'itemId' => $data->itemId, 'itemLabel' => $data->itemLabel, 'quantity' => $data->quantity, 'unitPrice' => $data->unitPrice, 'chargeThrough' => $data->chargeThrough];
        }, $job->getLines());
        $declined->reason = $reason !== null ? mb_substr($reason, 0, 255) : null;

        return $declined;
    }

    public function getId(): ?int { return $this->id; }
    public function getVersion(): int { return $this->version; }
    public function getRepairOrder(): RepairOrder { return $this->repairOrder; }
    public function getService(): ?ServiceItem { return $this->service; }
    public function getName(): string { return $this->name; }
    public function getQuantity(): string { return $this->quantity; }
    public function getPrice(): string { return $this->price; }
    public function getAmount(): string { return $this->amount; }
    public function getDeclinedAt(): \DateTimeImmutable { return $this->declinedAt; }
    public function getReason(): ?string { return $this->reason; }
    public function getCarriedTo(): ?RepairOrder { return $this->carriedTo; }
    public function getCarriedAt(): ?\DateTimeImmutable { return $this->carriedAt; }

    /** Still to do: not added back to a repair order. */
    public function isOpen(): bool { return $this->carriedTo === null; }

    /** @return list<ServiceLineData> its lines, as new ones */
    public function lineData(): array
    {
        return array_map(static function (array $row): ServiceLineData {
            $data = new ServiceLineData();
            $data->type = $row['type'] ?? null;
            $data->itemId = $row['itemId'] ?? null;
            $data->itemLabel = $row['itemLabel'] ?? null;
            $data->quantity = $row['quantity'] ?? null;
            $data->unitPrice = $row['unitPrice'] ?? null;
            $data->chargeThrough = (bool) ($row['chargeThrough'] ?? false);

            return $data;
        }, $this->lines);
    }

    public function carryTo(RepairOrder $repairOrder): void
    {
        if ($this->carriedTo !== null) {
            throw new \DomainException(sprintf('"%s" was already added back to a repair order.', $this->name));
        }
        $this->carriedTo = $repairOrder;
        $this->carriedAt = new \DateTimeImmutable();
    }
}
