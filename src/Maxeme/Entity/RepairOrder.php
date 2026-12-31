<?php

declare(strict_types=1);

namespace App\Maxeme\Entity;

use App\Entity\AbstractPartyNote;
use App\Entity\AdminUser;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\MileageUnit;
use App\Maxeme\Enum\QuoteApproval;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\WorkStatus;
use App\Maxeme\Repository\RepairOrderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * A repair order: the shop's main record of one visit's work. Everything starts here; its
 * appointments schedule it, its services (with their lines) say what is done, custom fees and
 * discounts sit under the subtotal, and its quote, invoices and work order are printed from it.
 *
 * Every field is optional (a caller may only report a strange noise). The totals are stored,
 * recalculated by RepairOrderCalculator on every save; GST and PST rates are copied from
 * Settings › Tax Rates when it is created, so a later rate change does not alter it.
 */
#[ORM\Entity(repositoryClass: RepairOrderRepository::class)]
#[ORM\Table(name: 'maxeme_repair_order')]
#[ORM\Index(name: 'idx_maxeme_repair_order_status', columns: ['status'])]
#[ORM\UniqueConstraint(name: 'uniq_maxeme_repair_order_wo_number', fields: ['workOrderNumber'])]
class RepairOrder implements HasNotes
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

    #[ORM\Column(length: 24, enumType: RepairOrderStatus::class)]
    private RepairOrderStatus $status = RepairOrderStatus::EstimateBeingBuilt;

    #[ORM\ManyToOne(targetEntity: Client::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Client $client = null;

    #[ORM\ManyToOne(targetEntity: Vehicle::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Vehicle $vehicle = null;

    /** The odometer when the car came in, as typed. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $mileage = null;

    /** The odometer when the car left, as typed (QA #42); same unit as Odometer in. */
    #[ORM\Column(name: 'mileage_out', length: 20, nullable: true)]
    private ?string $mileageOut = null;

    /** KM or miles: what the odometer reading is in. */
    #[ORM\Column(length: 10, enumType: MileageUnit::class, options: ['default' => 'km'])]
    private MileageUnit $mileageUnit = MileageUnit::Km;

    /** The service advisor: any admin user (the one who started it, by default). */
    #[ORM\ManyToOne(targetEntity: AdminUser::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AdminUser $advisor = null;

    /** The key tag, free text. */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $tagKey = null;

    /**
     * The assigned technician (mockup 858860a): a staff user with the Technician role, printed at the top
     * of the work order; its appointments show the same one.
     */
    #[ORM\ManyToOne(targetEntity: AdminUser::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AdminUser $masterTechnician = null;

    /** The admin's short description: used internally, on the calendar and the repair order list. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $name = null;

    /** The staff-only Internal Comment (never printed). What the customer asked us to check is $customerConcern. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $concern = null;

    /** MA-036/038: "Concern", what the customer wants double checked. Printed on the work order; not on appointments. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $customerConcern = null;

    /** MA-037: checked in before the quote was approved, so the work started with the quote still open. */
    #[ORM\Column(options: ['default' => false])]
    private bool $startedUnapproved = false;

    #[ORM\Column(options: ['default' => 0])]
    private int $gstRate = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $pstRate = 0;

    /** Σ service prices + their charge-through lines. */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $subtotal = '0.00';

    /** Σ custom fees − Σ custom discounts. */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $chargeTotal = '0.00';

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $gst = '0.00';

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $pst = '0.00';

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $total = '0.00';

    /**
     * Whether its parts hold stock (RepairOrderStockSubscriber): on for every repair order made
     * here, off for those converted from legacy invoices, whose parts left the stock count long ago.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $holdsStock = true;

    /** The work order number typed in (Change Work Order #), shown and printed instead of "WO-000042"; null = the automatic one. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $workOrderNumber = null;

    /** When its work order was first printed or saved as a PDF ("First Printed On", mockup f556ee8); never changed after. */
    #[ORM\Column(name: 'wo_first_printed_at', nullable: true)]
    private ?\DateTimeImmutable $workOrderFirstPrintedAt = null;

    /** When and how the customer approved the quote (Approve on the quote, mockup aa322bb); null when not recorded. */
    #[ORM\Column(name: 'quote_approved_at', nullable: true)]
    private ?\DateTimeImmutable $quoteApprovedAt = null;

    #[ORM\Column(name: 'quote_approved_via', length: 20, nullable: true, enumType: QuoteApproval::class)]
    private ?QuoteApproval $quoteApprovedVia = null;

    /** For the customer (mockup 169b599): printed on the work order and copied onto the invoice when it is issued. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $recommendations = null;

    /** Where to pick the car up (mockup a38e7a2): one of the client's address book, or none (most visits). */
    #[ORM\ManyToOne(targetEntity: ClientAddress::class)]
    #[ORM\JoinColumn(name: 'pickup_address_id', nullable: true, onDelete: 'SET NULL')]
    private ?ClientAddress $pickupAddress = null;

    /** The status it had when it became Invoiced (Completed or Completed, Picked Up), to go back to when no paid invoice is left. */
    #[ORM\Column(name: 'status_before_invoiced', length: 24, nullable: true, enumType: RepairOrderStatus::class)]
    private ?RepairOrderStatus $statusBeforeInvoiced = null;

    /** When the customer declined the quote (Decline on the quote: the repair order is Cancelled). */
    #[ORM\Column(name: 'quote_declined_at', nullable: true)]
    private ?\DateTimeImmutable $quoteDeclinedAt = null;

    /** MA-045: when someone pressed Create Quote; null = no quote yet (opening the Quote tab no longer makes one). */
    #[ORM\Column(name: 'quote_created_at', nullable: true)]
    private ?\DateTimeImmutable $quoteCreatedAt = null;

    /**
     * MA-053: paid in full while it stays Completed (MA-046: paid while still open, it changes to
     * Completed, not Invoiced), so locked as an Invoiced one is. Follows the invoices
     * (RepairOrderInvoicing::followInvoices): cleared when an invoice is marked unpaid or cancelled.
     */
    #[ORM\Column(name: 'paid_lock', options: ['default' => false])]
    private bool $paidLock = false;

    /**
     * MA-053: how many service slots the page showed when it was last saved, blank ones included
     * (MA-013 keeps blank slots; a slot deleted by hand stays deleted). Null: never saved, five.
     */
    #[ORM\Column(name: 'job_slots', type: 'smallint', nullable: true)]
    private ?int $jobSlots = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdOn;

    #[ORM\Column]
    private \DateTimeImmutable $lastUpdated;

    /** @var Collection<int, RepairOrderJob> */
    #[ORM\OneToMany(targetEntity: RepairOrderJob::class, mappedBy: 'repairOrder', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $jobs;

    /** @var Collection<int, RepairOrderCharge> */
    #[ORM\OneToMany(targetEntity: RepairOrderCharge::class, mappedBy: 'repairOrder', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $charges;

    /** @var Collection<int, RepairOrderNote> */
    #[ORM\OneToMany(targetEntity: RepairOrderNote::class, mappedBy: 'repairOrder')]
    #[ORM\OrderBy(['createdAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $notes;

    /** @var Collection<int, Appointment> */
    #[ORM\OneToMany(targetEntity: Appointment::class, mappedBy: 'repairOrder')]
    #[ORM\OrderBy(['startTime' => 'ASC', 'id' => 'ASC'])]
    private Collection $appointments;

    public function __construct(int $gstRate, int $pstRate)
    {
        $this->gstRate = $gstRate;
        $this->pstRate = $pstRate;
        $this->createdOn = new \DateTimeImmutable();
        $this->lastUpdated = $this->createdOn;
        $this->jobs = new ArrayCollection();
        $this->charges = new ArrayCollection();
        $this->notes = new ArrayCollection();
        $this->appointments = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getVersion(): int { return $this->version; }

    public function getStatus(): RepairOrderStatus { return $this->status; }
    /** Once the work is done, every appointment of it that was not called off is completed, and every service's work is Done. */
    public function setStatus(RepairOrderStatus $status): self
    {
        $wasWorkDone = $this->status->isWorkDone();
        $this->status = $status;
        if (!in_array($status, [RepairOrderStatus::InProgress, RepairOrderStatus::AwaitingParts], true)) {
            $this->startedUnapproved = false;
        }
        $this->markJobsDone();
        // QA 844: moved back before/into the work, the Done marks that completing set are cleared
        // (else "1/1 done" stays on the card and Cancelled is refused for work that was never done).
        if ($wasWorkDone && !$status->isWorkDone() && $status !== RepairOrderStatus::Cancelled) {
            $workStatus = in_array($status, [RepairOrderStatus::InProgress, RepairOrderStatus::AwaitingParts], true) ? WorkStatus::InProgress : WorkStatus::NotStarted;
            foreach ($this->jobs as $job) {
                if ($job->getWorkStatus() === WorkStatus::Done) {
                    $job->setWorkStatus($workStatus);
                }
            }
        }
        if ($status->isWorkDone()) {
            foreach ($this->appointments as $appointment) {
                if (!$appointment->getStatus()->isCalledOff() && $appointment->getStatus() !== AppointmentStatus::Complete) {
                    $appointment->complete();
                }
            }
        }
        // Cancelled (or its quote declined): its appointments still pending are cancelled; finished or no-show ones stay.
        if ($status === RepairOrderStatus::Cancelled) {
            foreach ($this->appointments as $appointment) {
                if ($appointment->getStatus()->isPending()) {
                    $appointment->setStatus(AppointmentStatus::Cancelled);
                }
            }
        }

        return $this;
    }

    public function getClient(): ?Client { return $this->client; }
    public function getVehicle(): ?Vehicle { return $this->vehicle; }

    /** The customer, and one of their vehicles (or none). */
    public function setCustomer(?Client $client, ?Vehicle $vehicle): self
    {
        if ($vehicle !== null && $vehicle->getClient() !== $client) {
            throw new \DomainException('The vehicle belongs to another client.');
        }
        $this->client = $client;
        $this->vehicle = $vehicle;

        return $this;
    }

    /** The form's ids (RepairOrderData). */
    public function getClientId(): ?int { return $this->client?->getId(); }
    public function getVehicleId(): ?int { return $this->vehicle?->getId(); }
    public function getAdvisorId(): ?int { return $this->advisor?->getId(); }
    public function getMasterTechnicianId(): ?int { return $this->masterTechnician?->getId(); }
    public function getPickupAddressId(): ?int { return $this->pickupAddress?->getId(); }

    public function getMileage(): ?string { return $this->mileage; }
    public function setMileage(?string $mileage): self { $this->mileage = $mileage; return $this; }
    public function getMileageOut(): ?string { return $this->mileageOut; }
    public function setMileageOut(?string $mileageOut): self { $this->mileageOut = $mileageOut; return $this; }
    public function getMileageUnit(): MileageUnit { return $this->mileageUnit; }
    public function setMileageUnit(MileageUnit $mileageUnit): self { $this->mileageUnit = $mileageUnit; return $this; }

    public function getAdvisor(): ?AdminUser { return $this->advisor; }
    public function setAdvisor(?AdminUser $advisor): self { $this->advisor = $advisor; return $this; }

    public function getTagKey(): ?string { return $this->tagKey; }
    public function setTagKey(?string $tagKey): self { $this->tagKey = $tagKey; return $this; }

    public function getMasterTechnician(): ?AdminUser { return $this->masterTechnician; }

    /** Its appointments take the same technician (mockup 986d771). */
    public function setMasterTechnician(?AdminUser $technician): self
    {
        $this->masterTechnician = $technician;
        foreach ($this->appointments as $appointment) {
            $appointment->setTechnician($technician);
        }

        return $this;
    }

    /** "2/3": how many of its services are done, of how many (the board card); null with no services. */
    public function getWorkProgress(): ?string
    {
        $jobs = $this->getJobs();
        if ($jobs === []) {
            return null;
        }

        return sprintf('%d/%d', count(array_filter($jobs, static fn (RepairOrderJob $job): bool => $job->getWorkStatus() === WorkStatus::Done)), count($jobs));
    }

    public function getName(): ?string { return $this->name; }
    public function setName(?string $name): self { $this->name = $name; return $this; }

    public function getRecommendations(): ?string { return $this->recommendations; }
    public function setRecommendations(?string $recommendations): self { $this->recommendations = $recommendations; return $this; }
    public function getPickupAddress(): ?ClientAddress { return $this->pickupAddress; }

    /** One of its client's addresses, or none. */
    public function setPickupAddress(?ClientAddress $address): self
    {
        if ($address !== null && $address->getClient() !== $this->client) {
            throw new \DomainException('The pickup address is another client\'s.');
        }
        $this->pickupAddress = $address;

        return $this;
    }

    public function getConcern(): ?string { return $this->concern; }
    public function setConcern(?string $concern): self { $this->concern = $concern; return $this; }

    public function getCustomerConcern(): ?string { return $this->customerConcern; }
    public function setCustomerConcern(?string $concern): self { $this->customerConcern = $concern; return $this; }

    public function getGstRate(): int { return $this->gstRate; }
    public function getPstRate(): int { return $this->pstRate; }

    /** Its own GST / PST (mockup 55f432c): set from the Totals box; a new one starts at the shop's rates. */
    public function setGstRate(int $rate): self { $this->gstRate = max(0, min(100, $rate)); return $this; }
    public function setPstRate(int $rate): self { $this->pstRate = max(0, min(100, $rate)); return $this; }

    public function getSubtotal(): string { return $this->subtotal; }
    public function getChargeTotal(): string { return $this->chargeTotal; }
    public function getGst(): string { return $this->gst; }
    public function getPst(): string { return $this->pst; }
    public function getTotal(): string { return $this->total; }

    /** Stores RepairOrderCalculator's result. */
    public function setTotals(string $subtotal, string $chargeTotal, string $gst, string $pst, string $total): void
    {
        $this->subtotal = $subtotal;
        $this->chargeTotal = $chargeTotal;
        $this->gst = $gst;
        $this->pst = $pst;
        $this->total = $total;
    }

    public function holdsStock(): bool { return $this->holdsStock; }

    public function getWorkOrderNumber(): ?string { return $this->workOrderNumber; }
    public function setWorkOrderNumber(?string $number): void { $this->workOrderNumber = $number; }
    public function getWorkOrderFirstPrintedAt(): ?\DateTimeImmutable { return $this->workOrderFirstPrintedAt; }
    public function getQuoteApprovedAt(): ?\DateTimeImmutable { return $this->quoteApprovedAt; }

    /**
     * Paid, so locked (mockup ee7a843): an Invoiced repair order and its appointments are read-only
     * (its notes too, except for a Super Admin, MA-063), until its paid invoice is marked unpaid or cancelled (a refund).
     */
    public function isLocked(): bool
    {
        // MA-053: one paid in full that stays Completed (MA-046) is locked too.
        return $this->status === RepairOrderStatus::Invoiced || ($this->paidLock && $this->status->isWorkDone());
    }

    public function isPaidLock(): bool { return $this->paidLock; }

    /** MA-053: paid in full (or not any more); true when that changed. */
    public function setPaidLock(bool $paidLock): bool
    {
        if ($paidLock === $this->paidLock) {
            return false;
        }
        $this->paidLock = $paidLock;
        $this->touch();

        return true;
    }

    public function getJobSlots(): ?int { return $this->jobSlots; }

    /** MA-053: the service slots shown when saved (at least the services it has). */
    public function setJobSlots(?int $jobSlots): void
    {
        $this->jobSlots = $jobSlots;
    }

    /**
     * QA #35: the car has left. Completed, Picked Up; or paid (Invoiced, locked) after being picked up,
     * which is remembered as the status it goes back to on a refund.
     */
    public function isPickedUp(): bool
    {
        return $this->status === RepairOrderStatus::CompletedPickedUp
            || ($this->status === RepairOrderStatus::Invoiced && $this->statusBeforeInvoiced === RepairOrderStatus::CompletedPickedUp);
    }

    /**
     * QA #35: a paid (Invoiced, locked) repair order's car is picked up. It stays Invoiced and locked;
     * Picked Up is what it shows and what it goes back to if the invoice is refunded. False when it
     * was already picked up.
     */
    public function markPickedUp(): bool
    {
        // MA-053: paid in full while Completed (locked, not Invoiced): it becomes Completed, Picked Up.
        if ($this->paidLock && $this->status === RepairOrderStatus::Completed) {
            $this->setStatus(RepairOrderStatus::CompletedPickedUp);
            $this->touch();

            return true;
        }
        if ($this->paidLock && $this->status === RepairOrderStatus::CompletedPickedUp) {
            return false;
        }
        if ($this->status !== RepairOrderStatus::Invoiced) {
            throw new \DomainException('Only a paid (Invoiced) repair order is marked picked up here; otherwise set its status to Completed, Picked Up.');
        }
        if ($this->statusBeforeInvoiced === RepairOrderStatus::CompletedPickedUp) {
            return false;
        }
        $this->statusBeforeInvoiced = RepairOrderStatus::CompletedPickedUp;
        $this->touch();

        return true;
    }

    /**
     * Follows its invoices (mockup 8b30420): with a paid invoice, a Completed / Completed, Picked Up
     * repair order becomes Invoiced (keeping which it was); with none left, an Invoiced one goes back
     * to that status (Completed when unknown). Returns true when the status changed.
     */
    public function followPaidInvoice(bool $hasPaidInvoice): bool
    {
        // QA #45: a Cancelled one with a paid invoice (a cancellation or diagnosis fee) locks too.
        if ($hasPaidInvoice && in_array($this->status, [RepairOrderStatus::Completed, RepairOrderStatus::CompletedPickedUp, RepairOrderStatus::Cancelled], true)) {
            // MA-050: paid means the customer has taken the car, so a Completed one counts as picked up
            // (off Ready for pick up), and goes back to Completed, Picked Up on a refund.
            $this->statusBeforeInvoiced = $this->status === RepairOrderStatus::Completed ? RepairOrderStatus::CompletedPickedUp : $this->status;
            $this->setStatus(RepairOrderStatus::Invoiced);
            $this->touch();

            return true;
        }
        if (!$hasPaidInvoice && $this->status === RepairOrderStatus::Invoiced) {
            $this->setStatus(in_array($this->statusBeforeInvoiced, [RepairOrderStatus::CompletedPickedUp, RepairOrderStatus::Cancelled], true) ? $this->statusBeforeInvoiced : RepairOrderStatus::Completed);
            $this->statusBeforeInvoiced = null;
            $this->touch();

            return true;
        }

        return false;
    }
    public function getQuoteApprovedVia(): ?QuoteApproval { return $this->quoteApprovedVia; }
    public function getQuoteDeclinedAt(): ?\DateTimeImmutable { return $this->quoteDeclinedAt; }

    /**
     * MA-037 (replaces QA #22): the car is checked in, so the repair order is In Progress, approved or
     * not. Check-in does not approve a quote: one still open stays open, and the pages say so. Work
     * already past that point (Awaiting Parts, Completed, …) keeps its status.
     */
    public function startWorkOnArrival(): void
    {
        $unapproved = $this->isAtEstimate();
        if (!$unapproved && $this->status !== RepairOrderStatus::Authorized) {
            return;
        }
        $this->setStatus(RepairOrderStatus::InProgress);
        $this->startedUnapproved = $unapproved;
    }

    /** QA 674: the car has been checked in (an appointment In Progress or Extended). */
    public function isCarCheckedIn(): bool
    {
        foreach ($this->appointments as $appointment) {
            if (in_array($appointment->getStatus(), [AppointmentStatus::InProgress, AppointmentStatus::Extended], true)) {
                return true;
            }
        }

        return false;
    }

    public function getQuoteCreatedAt(): ?\DateTimeImmutable { return $this->quoteCreatedAt; }

    /**
     * MA-045: a quote exists only once it was created on purpose (Create Quote). One already sent
     * (Pending on Estimate), approved or declined counts as created, so older repair orders keep theirs.
     */
    public function hasQuote(): bool
    {
        return $this->quoteCreatedAt !== null || $this->quoteApprovedAt !== null || $this->quoteDeclinedAt !== null
            || $this->status === RepairOrderStatus::EstimateApproval;
    }

    /** MA-045: Create Quote. False when it already had one. */
    public function createQuote(\DateTimeImmutable $at = new \DateTimeImmutable()): bool
    {
        if ($this->hasQuote()) {
            return false;
        }
        $this->quoteCreatedAt = $at;
        $this->touch();

        return true;
    }

    /** MA-045: a quote made by mistake can be removed while nobody has sent it or answered it. */
    public function canRemoveQuote(): bool
    {
        return $this->quoteCreatedAt !== null && $this->quoteApprovedAt === null && $this->quoteDeclinedAt === null
            && $this->status !== RepairOrderStatus::EstimateApproval;
    }

    /** MA-045: Remove Quote (one made by mistake). */
    public function removeQuote(): void
    {
        if (!$this->canRemoveQuote()) {
            throw new \DomainException('This quote has been sent to the customer or answered, so it cannot be removed.');
        }
        $this->quoteCreatedAt = null;
        $this->touch();
    }

    /** The quote still waits on the customer's answer: at the estimate, or checked in before it was approved (MA-037). */
    public function isQuoteOpen(): bool
    {
        return $this->isAtEstimate() || $this->startedUnapproved;
    }

    /** Estimate Being Built or Pending on Estimate. */
    public function isAtEstimate(): bool
    {
        return in_array($this->status, [RepairOrderStatus::EstimateBeingBuilt, RepairOrderStatus::EstimateApproval], true);
    }

    /**
     * QA #25: services added after the quote was approved (a change order), still to be approved.
     * None until the quote has been approved once.
     *
     * @return list<RepairOrderJob>
     */
    public function getAddedJobs(): array
    {
        if ($this->quoteApprovedAt === null) {
            return [];
        }

        return array_values(array_filter($this->getJobs(), static fn (RepairOrderJob $job): bool => !$job->isApproved()));
    }

    /** QA #25: added work waits on the customer, on a repair order still open for changes. */
    public function hasAddedWorkPending(): bool
    {
        return !$this->isLocked() && $this->status !== RepairOrderStatus::Cancelled && $this->getAddedJobs() !== [];
    }

    /**
     * The customer approved the quote: the repair order is Authorized. QA #25: the first approval is
     * kept (when and how); each service carries its own, so approving added work later marks just
     * those and leaves the first one, and a repair order already at work keeps its status.
     */
    public function approveQuote(QuoteApproval $via, \DateTimeImmutable $at = new \DateTimeImmutable()): void
    {
        $open = $this->isQuoteOpen();
        if (!$open && !$this->hasAddedWorkPending()) {
            throw new \DomainException(sprintf('The quote is no longer waiting on the customer: the repair order is %s.', $this->status->label()));
        }
        foreach ($this->getJobs() as $job) {
            $job->approve($via, $at);
        }
        if ($this->quoteApprovedAt === null) {
            $this->quoteApprovedAt = $at;
            $this->quoteApprovedVia = $via;
        }
        $this->quoteDeclinedAt = null;
        $this->startedUnapproved = false;
        if ($this->isAtEstimate()) {
            $this->setStatus(RepairOrderStatus::Authorized);
        }
        $this->touch();
    }

    /** The customer declined the quote: the repair order is Cancelled, and so are its pending appointments. */
    public function declineQuote(\DateTimeImmutable $at = new \DateTimeImmutable()): void
    {
        if (!$this->isQuoteOpen()) {
            throw new \DomainException(sprintf('The quote is no longer waiting on the customer: the repair order is %s.', $this->status->label()));
        }
        $this->quoteDeclinedAt = $at;
        $this->setStatus(RepairOrderStatus::Cancelled);
        $this->touch();
    }

    /** The work order is printed: the first time sets "First Printed On"; false when it was already set. */
    public function markWorkOrderPrinted(\DateTimeImmutable $at = new \DateTimeImmutable()): bool
    {
        if ($this->workOrderFirstPrintedAt !== null) {
            return false;
        }
        $this->workOrderFirstPrintedAt = $at;

        return true;
    }

    public function getCreatedOn(): \DateTimeImmutable { return $this->createdOn; }
    public function getLastUpdated(): \DateTimeImmutable { return $this->lastUpdated; }

    public function touch(): void
    {
        $this->lastUpdated = new \DateTimeImmutable();
    }

    /** @return list<RepairOrderJob> in order, empty imported rows left out (RepairOrderJob::isBlank()) */
    public function getJobs(): array
    {
        return array_values(array_filter($this->jobs->toArray(), static fn (RepairOrderJob $job): bool => !$job->isBlank()));
    }

    /** @param list<RepairOrderJob> $jobs this repair order's, in order; one left out is deleted */
    public function replaceJobs(array $jobs): void
    {
        self::replace($this->jobs, $jobs, $this);
        $this->markJobsDone();
    }

    /** A completed, picked-up or invoiced repair order has no service still "Not started" (Asana 1221044157583917). */
    private function markJobsDone(): void
    {
        if (!$this->status->isWorkDone()) {
            return;
        }
        foreach ($this->jobs as $job) {
            if ($job->getWorkStatus() !== WorkStatus::Done) {
                $job->setWorkStatus(WorkStatus::Done);
            }
        }
    }

    /** @return list<RepairOrderCharge> in order */
    public function getCharges(): array { return array_values($this->charges->toArray()); }

    /** @param list<RepairOrderCharge> $charges this repair order's, in order; one left out is deleted */
    public function replaceCharges(array $charges): void
    {
        self::replace($this->charges, $charges, $this);
    }

    /** @return Collection<int, RepairOrderNote> newest first */
    public function getNotes(): Collection { return $this->notes; }

    public function newNote(): AbstractPartyNote
    {
        return new RepairOrderNote($this);
    }

    /** @return list<Appointment> by start time */
    public function getAppointments(): array { return array_values($this->appointments->toArray()); }

    /** The appointment the Repair Orders list shows (mockup 551ab32): the next one still pending, else the latest. */
    public function getCurrentAppointment(): ?Appointment
    {
        $appointments = $this->getAppointments();
        usort($appointments, static fn (Appointment $a, Appointment $b): int => $a->getStartTime() <=> $b->getStartTime());
        foreach ($appointments as $appointment) {
            if ($appointment->getStatus()->isPending()) {
                return $appointment;
            }
        }

        return $appointments !== [] ? $appointments[count($appointments) - 1] : null;
    }

    /**
     * @template T of RepairOrderJob|RepairOrderCharge
     *
     * @param Collection<int, T> $collection
     * @param list<T>            $items
     */
    private static function replace(Collection $collection, array $items, self $owner): void
    {
        OrderedCollection::replace($collection, $items, static fn (RepairOrderJob|RepairOrderCharge $item): bool => $item->getRepairOrder() === $owner, 'A line of another repair order cannot be added.');
    }
}
