<?php

declare(strict_types=1);

namespace App\Maxeme\Entity;

use App\Entity\ProductCore;
use App\Maxeme\Accounting\LineTax;
use App\Maxeme\Accounting\Money;
use Doctrine\ORM\Mapping as ORM;

/**
 * A part on an invoice (legacy InvoiceHasParts): either billed on its own line, or used by one of
 * the invoice's services (`serviceLine`), in which case it has no sale price. The part is a product
 * of core's catalogue; lines from before that keep the legacy Maxeme part they were billed with
 * (`part`), and `app:maxeme:convert-parts` links them to the product it became.
 */
#[ORM\Entity]
#[ORM\Table(name: 'maxeme_invoice_part')]
class InvoicePartLine
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdOn;

    /** The legacy Maxeme part (before parts were products). Read only. */
    #[ORM\ManyToOne(targetEntity: Part::class)]
    private ?Part $part = null;

    /** The taxes a standalone part was billed with, frozen when it was added (#915); a service's parts are not billed. */
    #[ORM\Column(name: 'charges_gst', options: ['default' => true])]
    private bool $chargesGst = true;

    #[ORM\Column(name: 'charges_pst', options: ['default' => true])]
    private bool $chargesPst = true;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Invoice::class, inversedBy: 'partLines')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Invoice $invoice,
        #[ORM\Column(length: 255, nullable: true)]
        private ?string $name,
        /** Whole or fractional (1.5), like every other line's quantity. */
        #[ORM\Column(type: 'decimal', precision: 14, scale: 4, options: ['default' => 1])]
        private string $quantity = '1',
        /** The part's cost when it was added: the Summary Report's Material Cost. */
        #[ORM\Column(type: 'decimal', precision: 10, scale: 2, nullable: true)]
        private ?string $unitPrice = null,
        /** The price of one, as billed; none for a service's parts. */
        #[ORM\Column(type: 'decimal', precision: 10, scale: 2, nullable: true)]
        private ?string $salePrice = null,
        #[ORM\ManyToOne(targetEntity: ProductCore::class)]
        #[ORM\JoinColumn(onDelete: 'SET NULL')]
        private ?ProductCore $product = null,
        #[ORM\ManyToOne(targetEntity: InvoiceServiceLine::class, inversedBy: 'parts')]
        #[ORM\JoinColumn(onDelete: 'CASCADE')]
        private ?InvoiceServiceLine $serviceLine = null,
    ) {
        $this->createdOn = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getInvoice(): Invoice { return $this->invoice; }
    public function getName(): ?string { return $this->name; }
    public function getQuantity(): string { return $this->quantity; }
    public function getUnitPrice(): ?string { return $this->unitPrice; }
    public function getSalePrice(): ?string { return $this->salePrice; }
    public function getProduct(): ?ProductCore { return $this->product; }
    public function getPart(): ?Part { return $this->part; }
    public function getServiceLine(): ?InvoiceServiceLine { return $this->serviceLine; }

    public function getTax(): LineTax { return new LineTax($this->chargesGst, $this->chargesPst); }

    public function setTax(LineTax $tax): self
    {
        $this->chargesGst = $tax->gst;
        $this->chargesPst = $tax->pst;

        return $this;
    }

    /** Billed on its own line (not a service's material). */
    public function isStandalone(): bool
    {
        return $this->serviceLine === null;
    }

    /** Quantity × price, in cents (0 for a service's parts). */
    public function totalCents(): int
    {
        return $this->isStandalone() ? Money::times($this->quantity, $this->salePrice) : 0;
    }

    /** Quantity × cost, in cents. */
    public function costCents(): int
    {
        return Money::times($this->quantity, $this->unitPrice);
    }
}
