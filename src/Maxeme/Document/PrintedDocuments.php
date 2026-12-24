<?php

declare(strict_types=1);

namespace App\Maxeme\Document;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Accounting\RepairOrderCalculator;
use App\Maxeme\Accounting\LineTax;
use App\Maxeme\Accounting\PartTaxes;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\WorkStatus;
use App\Maxeme\Validation\ContactFormat;
use App\Maxeme\Entity\InvoiceCharge;
use App\Maxeme\Entity\InvoiceServiceLine;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderCharge;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Entity\RepairOrderJobLine;
use App\Maxeme\Service\InvoicePayments;

/**
 * Builds the PrintedDocument of an invoice (from its frozen lines), and of a repair order's quote
 * and work order (from the repair order as it is now).
 */
final class PrintedDocuments
{
    public function __construct(
        private readonly DocumentNumbers $numbers,
        private readonly PartTaxes $partTaxes,
        private readonly InvoicePayments $payments,
        private readonly \App\Maxeme\Repository\DeclinedWorkRepository $declinedWork,
    ) {
    }

    public function invoice(Invoice $invoice): PrintedDocument
    {
        $rows = [];
        foreach ($invoice->getTopServiceLines() as $service) {
            // Qty and Price per unit filled for services too (QA #7); a continued service (the heading of
            // its remaining lines on another invoice, at 0) keeps them blank.
            $rows[] = $service->isContinued()
                ? self::row((string) $service->getName(), null, null, $service->totalCents(), false, $service->getTax())
                : self::row((string) $service->getName(), $service->getQuantity(), $service->getSalePrice() ?? '0', $service->totalCents(), false, $service->getTax());
            foreach ($invoice->getChargeThroughLines($service) as $line) {
                $rows[] = self::row((string) $line->getName(), $line->getQuantity(), $line->getSalePrice(), $line->totalCents(), true, $line->getTax());
            }
        }
        foreach ($invoice->getStandalonePartLines() as $part) {
            $rows[] = self::row((string) $part->getName(), (string) $part->getQuantity(), $part->getSalePrice(), $part->totalCents(), false);
        }

        return new PrintedDocument(
            kind: DocumentKind::Invoice,
            number: $this->numbers->number($invoice),
            date: $invoice->getDocumentDate(),
            status: $invoice->getStatus()->label(),
            clientName: $invoice->getClientFullName(),
            phones: array_map(ContactFormat::phone(...), $invoice->getShownPhones()),
            address: $invoice->getClientAddress(),
            email: $invoice->getClient()?->getEmail(),
            vehicleYear: $invoice->getVehicleYear(),
            vehicleMake: $invoice->getVehicleManufacturer(),
            vehicleModel: $invoice->getVehicleModel(),
            vehicleVin: $invoice->getVehicleVin(),
            vehicleLicense: $invoice->getVehicleLicense(),
            mileage: $invoice->getVehicleMileage(),
            mileageOut: $invoice->getRepairOrder()?->getMileageOut(),
            mileageUnit: $invoice->getVehicleMileageUnit()->label(),
            rows: $rows,
            charges: array_map(static fn (InvoiceCharge $charge): array => ['label' => $charge->getLabel(), 'amount' => Money::fromCents($charge->getSignedCents())], $invoice->getCharges()),
            discount: $invoice->getDiscountAmount(),
            subtotal: $invoice->getLinesTotal(),
            gstRate: $invoice->getGstRate(),
            gst: $invoice->getGstAmount(),
            pstRate: $invoice->getPstRate(),
            pst: $invoice->getPstAmount(),
            total: $invoice->getTotalPrice(),
            payment: $this->payments->summary($invoice),
            note: $invoice->getNote(),
            recommendations: $invoice->getRecommendations(),
            masterTechnician: self::technicianName($invoice->getRepairOrder()?->getMasterTechnician()),
            repairItems: array_map(static fn (InvoiceServiceLine $line): array => ['name' => (string) $line->getName(), 'lines' => []], $invoice->getTopServiceLines()),
        );
    }

    public function quote(RepairOrder $repairOrder): PrintedDocument
    {
        return $this->fromRepairOrder($repairOrder, DocumentKind::Quote);
    }

    public function workOrder(RepairOrder $repairOrder): PrintedDocument
    {
        return $this->fromRepairOrder($repairOrder, DocumentKind::WorkOrder);
    }

    /**
     * The name a service is billed under: the catalogue service's Label (its printed name) when the
     * repair order kept the service's own name, else the name typed on the repair order.
     */
    public static function billedName(RepairOrderJob $job): string
    {
        $service = $job->getService();
        $label = $service?->getPreferredName();

        return $service !== null && $label !== null && $label !== '' && $job->getName() === $service->getName() ? $label : $job->getName();
    }

    private function fromRepairOrder(RepairOrder $repairOrder, DocumentKind $kind): PrintedDocument
    {
        $rows = [];
        // QA #25: on a quote approved once, each service says whether it was approved or added since.
        $marked = $kind === DocumentKind::Quote && $repairOrder->getQuoteApprovedAt() !== null;
        foreach ($repairOrder->getJobs() as $job) {
            $serviceTax = RepairOrderCalculator::serviceTax($job);
            // One of the service at its price (QA #7: the Qty and Price per unit columns were blank).
            // QA #16: and its quantity, priced per unit.
            $row = self::row(self::billedName($job), \App\Maxeme\Accounting\Quantity::normalize($job->getQuantity()), $job->getPrice(), $job->getAmountCents(), false, $serviceTax);
            if ($marked) {
                $row['approval'] = $job->isApproved()
                    ? ['state' => 'approved', 'at' => $job->getApprovedAt(), 'via' => $job->getApprovedVia()?->phrase()]
                    : ['state' => 'added', 'at' => null, 'via' => null];
            }
            $rows[] = $row;
            foreach ($job->getChargeThroughLines() as $line) {
                $rows[] = self::row($line->getItemLabel(), $line->getQuantity(), $line->getUnitPrice(), $line->getExtendedCents(), true, $line->getTax());
            }
        }
        $client = $repairOrder->getClient();
        $vehicle = $repairOrder->getVehicle();

        return new PrintedDocument(
            kind: $kind,
            number: $this->numbers->repairOrderNumber($repairOrder, $kind),
            date: $repairOrder->getLastUpdated(),
            status: $repairOrder->getStatus()->label(),
            clientName: (string) $client?->getFullName(),
            phones: array_map(ContactFormat::phone(...), $client?->getShownPhones() ?? []),
            address: $client?->getPrimaryAddress()?->getOneLine(),
            email: $client?->getEmail(),
            vehicleYear: $vehicle?->getYear() !== null ? (string) $vehicle->getYear() : null,
            vehicleMake: $vehicle?->getManufacturer(),
            vehicleModel: $vehicle?->getModel(),
            vehicleVin: $vehicle?->getVin(),
            vehicleLicense: $vehicle?->getLicensePlate(),
            // MA-035: the repair order's own odometer only; deleted there, it prints as a blank to fill in.
            mileage: $repairOrder->getMileage(),
            mileageUnit: $repairOrder->getMileageUnit()->label(),
            rows: $rows,
            charges: array_map(static fn (RepairOrderCharge $charge): array => ['label' => $charge->getLabel(), 'amount' => Money::fromCents($charge->getSignedCents())], $repairOrder->getCharges()),
            discount: '0.00',
            subtotal: $repairOrder->getSubtotal(),
            gstRate: $repairOrder->getGstRate(),
            gst: $repairOrder->getGst(),
            pstRate: $repairOrder->getPstRate(),
            pst: $repairOrder->getPst(),
            total: $repairOrder->getTotal(),
            payment: null,
            note: $repairOrder->getConcern(),
            // QA #25: the quote shows them too (the customer decides on them there).
            recommendations: in_array($kind, [DocumentKind::WorkOrder, DocumentKind::Quote], true) ? $repairOrder->getRecommendations() : null,
            masterTechnician: self::technicianName($repairOrder->getMasterTechnician()),
            repairItems: array_map(static fn (RepairOrderJob $job): array => [
                'name' => self::billedName($job),
                'technician' => $job->getTechnician()?->getName(),
                'workStatus' => $job->getWorkStatus() !== WorkStatus::NotStarted ? $job->getWorkStatus()->label() : null,
                'lines' => array_map(static fn (RepairOrderJobLine $line): string => sprintf('x%s %s', (string) (float) $line->getQuantity(), $line->getType()->hasItem() ? $line->getItemLabel() : $line->getType()->label()), $job->getLines()),
            ], $repairOrder->getJobs()),
            firstPrinted: $kind === DocumentKind::WorkOrder ? $repairOrder->getWorkOrderFirstPrintedAt() : null,
            quoteStatus: $kind === DocumentKind::Quote ? self::quoteStatus($repairOrder) : null,
            mileageOut: $repairOrder->getMileageOut(),
            declined: $kind === DocumentKind::Quote && $repairOrder->getId() !== null ? array_map(static fn (\App\Maxeme\Entity\DeclinedWork $item): array => [
                'name' => $item->getName(),
                'quantity' => (string) (float) $item->getQuantity(),
                'unitPrice' => $item->getPrice(),
                'amount' => $item->getAmount(),
            ], $this->declinedWork->declinedOn($repairOrder)) : [],
            jobDetails: $kind === DocumentKind::WorkOrder ? [
                'concern' => $repairOrder->getCustomerConcern(),
                'tagKey' => $repairOrder->getTagKey(),
                'promised' => self::promised($repairOrder),
            ] : null,
        );
    }

    /**
     * MA-051: the work order names the Assigned Technician once, by first name ("Assigned Technician:
     * Kent", not "Kent Technician"); the full name when the account has no first name.
     */
    private static function technicianName(?\App\Entity\AdminUser $technician): ?string
    {
        if ($technician === null) {
            return null;
        }
        $first = trim((string) $technician->getFirstName());

        return $first !== '' ? $first : $technician->getName();
    }

    /** When the car was promised ready: the latest appointment (not cancelled) that has a promised time. */
    private static function promised(RepairOrder $repairOrder): ?\DateTimeImmutable
    {
        $promised = null;
        $latestStart = null;
        foreach ($repairOrder->getAppointments() as $appointment) {
            if ($appointment->getStatus() === AppointmentStatus::Cancelled || $appointment->getPromisedAt() === null) {
                continue;
            }
            if ($latestStart === null || $appointment->getStartTime() > $latestStart) {
                $latestStart = $appointment->getStartTime();
                $promised = $appointment->getPromisedAt();
            }
        }

        return $promised;
    }

    /**
     * The quote's answer (mockup 345c037): Declined when it was turned down; Awaiting approval while the
     * repair order is still at the estimate (or cancelled some other way); else Accepted, with how and
     * when when that was recorded.
     *
     * @return array{state: string, via: ?string, at: ?\DateTimeImmutable}
     */
    private static function quoteStatus(RepairOrder $repairOrder): array
    {
        $declined = $repairOrder->getQuoteDeclinedAt();
        if ($repairOrder->getStatus() === RepairOrderStatus::Cancelled && $declined !== null) {
            return ['state' => 'declined', 'via' => null, 'at' => $declined];
        }
        if ($repairOrder->isQuoteOpen() || $repairOrder->getStatus() === RepairOrderStatus::Cancelled) {
            return ['state' => 'awaiting', 'via' => null, 'at' => null];
        }

        // QA #25: the first approval stays; work added since is counted apart.
        $added = 0;
        foreach ($repairOrder->getAddedJobs() as $job) {
            $added += $job->getAmountCents();
            foreach ($job->getChargeThroughLines() as $line) {
                $added += $line->getExtendedCents();
            }
        }

        return ['state' => 'accepted', 'via' => $repairOrder->getQuoteApprovedVia()?->phrase(), 'at' => $repairOrder->getQuoteApprovedAt(), 'added' => $repairOrder->getAddedJobs() !== [] ? Money::fromCents($added) : null];
    }

    /** @return array{name: string, quantity: ?string, unitPrice: ?string, amount: string, chargeThrough: bool, taxNote: ?string} */
    private static function row(string $name, ?string $quantity, ?string $unitPrice, int $cents, bool $chargeThrough, ?LineTax $tax = null): array
    {
        return [
            'name' => $name,
            'quantity' => $quantity !== null ? (string) (float) $quantity : null,
            'unitPrice' => $unitPrice !== null ? Money::fromCents(Money::toCents($unitPrice)) : null,
            'amount' => Money::fromCents($cents),
            'chargeThrough' => $chargeThrough,
            // "GST only" / "PST only" / "Tax exempt" when the line isn't taxed both.
            'taxNote' => $tax?->note(),
        ];
    }
}
