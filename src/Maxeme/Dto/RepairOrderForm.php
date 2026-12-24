<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Validation\RowLimits;
use Symfony\Component\HttpFoundation\Request;

/**
 * Everything the repair order page posts, as typed: its own fields, a customer and a vehicle typed
 * in (new_client[...], new_vehicle[...]), its services with their lines, its custom fees and
 * discounts, and its upcoming appointments; confirm_move is the yes to a status move that asks first
 * (RepairOrderStatusChange); from_appointment the appointment a new one was started from (linked
 * to it on save). A refused save shows it again as it was.
 */
final class RepairOrderForm
{
    /**
     * @param list<RepairOrderJobData>         $jobs
     * @param list<DocumentChargeData>      $charges
     * @param list<RepairOrderAppointmentData> $appointments
     */
    public function __construct(
        public readonly RepairOrderData $data,
        public readonly ClientData $newClient,
        public readonly VehicleData $newVehicle,
        public readonly array $jobs,
        public readonly array $charges,
        public readonly array $appointments,
        public readonly bool $confirmMove = false,
        public readonly ?string $fromAppointmentId = null,
        /** #808: why the posted form is refused whole (too many rows, or fields PHP dropped), or null. */
        public readonly ?string $overflow = null,
        /** MA-053: the service slots to show: the services with something in them, at least one (null: five, as on a new one). */
        public readonly ?int $jobSlots = null,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        $posted = $request->request->all();
        $jobs = RepairOrderJobData::listFromRequest($posted['jobs'] ?? []);
        $charges = DocumentChargeData::listFromRequest($posted['charges'] ?? []);
        $appointments = RepairOrderAppointmentData::listFromRequest($posted['appointments'] ?? []);

        return new self(
            RepairOrderData::fromArray($posted),
            self::newClient(is_array($posted['new_client'] ?? null) ? $posted['new_client'] : []),
            VehicleData::fromArray(is_array($posted['new_vehicle'] ?? null) ? $posted['new_vehicle'] : []),
            $jobs,
            $charges,
            $appointments,
            ($posted['confirm_move'] ?? '') === '1',
            is_string($posted['from_appointment'] ?? null) && ctype_digit($posted['from_appointment']) ? $posted['from_appointment'] : null,
            self::overflow($posted, $jobs, $charges, $appointments),
            // MA-053: blank service rows disappear on Save (the user, 2026-12-23): the page keeps a slot
            // only for each service with something in it; declined ones leave on save. One empty slot
            // stays when there is no service at all, to type the first one in.
            // (jobs_on_page says the services box was posted.)
            isset($posted['jobs']) || isset($posted['jobs_on_page']) ? max(1, count(array_filter($jobs, static fn (RepairOrderJobData $job): bool => !$job->declined))) : null,
        );
    }

    /**
     * #808: a form with more fields than PHP reads (max_input_vars) arrives with its tail cut off, and one with
     * more rows than a repair order may have is refused: either way the whole save fails loudly.
     * The truncation check comes first because a cut-off form also looks like one missing its GST / PST rates.
     *
     * @param array<string, mixed>             $posted
     * @param list<RepairOrderJobData>         $jobs
     * @param list<DocumentChargeData>         $charges
     * @param list<RepairOrderAppointmentData> $appointments
     */
    private static function overflow(array $posted, array $jobs, array $charges, array $appointments): ?string
    {
        $message = RowLimits::truncationMessage($posted)
            ?? RowLimits::overflowMessage('services', count($jobs), RowLimits::SERVICES)
            ?? RowLimits::overflowMessage('fees and discounts', count($charges), RowLimits::CHARGES)
            ?? RowLimits::overflowMessage('appointments', count($appointments), RowLimits::APPOINTMENTS);
        foreach ($jobs as $n => $job) {
            $message ??= RowLimits::overflowMessage(sprintf('lines on service %d', $n + 1), count($job->lines), RowLimits::LINES_PER_SERVICE);
        }

        return $message;
    }

    /**
     * The customer typed in on the page.
     *
     * @param array<string, mixed> $posted
     */
    private static function newClient(array $posted): ClientData
    {
        return ClientData::fromArray($posted);
    }

    /** The saved repair order, for the page (its appointments are shown from the entity). */
    public static function fromEntity(RepairOrder $repairOrder): self
    {
        return new self(
            RepairOrderData::fromEntity($repairOrder),
            new ClientData(),
            new VehicleData(),
            array_map(RepairOrderJobData::fromEntity(...), $repairOrder->getJobs()),
            array_map(DocumentChargeData::fromEntity(...), $repairOrder->getCharges()),
            [],
            jobSlots: $repairOrder->getJobSlots(),
        );
    }
}
