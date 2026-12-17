<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Entity\Appointment;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\AppointmentType;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Validation\Constraint\ValidDateRange;
use App\Validation\MaxInterval;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Schedule / Edit an appointment (legacy Appointment/form.html.twig): what it is for (a repair
 * order, Bodywork, Buying/selling cars, Other: mockup 689a4a1), the vehicle (none for Buying/selling
 * and Other), the start and end picked on the calendar (shop time, "Y-m-d H:i:s"), a note, the
 * repair order it schedules ("new" makes one, mockup 25368c7) and, when editing, its status.
 */
final class AppointmentData
{
    #[Assert\Choice(callback: [self::class, 'types'], message: 'Choose what the appointment is for.')]
    public ?string $type = null;

    /** A Vehicle id, or blank for none (Buying/selling cars and Other only). */
    #[Assert\Regex('/^\d+$/', message: 'Choose the vehicle.')]
    public ?string $vehicleId = null;

    #[Assert\NotBlank(message: 'Pick a start time from the calendar.')]
    #[Assert\DateTime(format: 'Y-m-d H:i:s', message: 'Pick a start time from the calendar.')]
    #[ValidDateRange(range: 'tight')]
    public ?string $start = null;

    #[Assert\NotBlank(message: 'The duration is missing.')]
    #[Assert\DateTime(format: 'Y-m-d H:i:s', message: 'The duration is missing.')]
    #[ValidDateRange(range: 'tight')]
    public ?string $end = null;

    #[Assert\Length(max: 65535)]
    public ?string $note = null;

    /** A RepairOrder id, "new" to make one, or blank for none. */
    #[Assert\Regex('/^(\d+|new)$/', message: 'Choose a repair order from the list.')]
    public ?string $repairOrderId = null;

    /** The assigned technician's user id, or blank for none; kept the same as its repair order's (mockup 986d771). */
    #[Assert\Regex('/^\d+$/', message: 'Choose a technician from the list.')]
    public ?string $technicianId = null;

    /** An AppointmentStatus value; blank keeps it (a new appointment is New). */
    #[Assert\Choice(callback: [self::class, 'statuses'], message: 'Choose a status from the list.')]
    public ?string $status = null;

    /** The repair order select's value that makes a new repair order. */
    public const NEW_REPAIR_ORDER = 'new';

    public static function fromRequest(Request $request): self
    {
        $data = new self();
        foreach (['type' => 'type', 'vehicleId' => 'vehicle_id', 'start' => 'start', 'end' => 'end', 'note' => 'note', 'repairOrderId' => 'repair_order_id', 'status' => 'status', 'technicianId' => 'technician_id'] as $property => $field) {
            $data->{$property} = \App\Service\TextInput::nullableString($request->request->get($field));
        }

        return $data;
    }

    /** The edit form's values, in shop time. */
    public static function fromAppointment(Appointment $appointment, ScheduleSettings $settings): self
    {
        $data = new self();
        $data->type = $appointment->getType()->value;
        $data->vehicleId = $appointment->getVehicle()?->getId() !== null ? (string) $appointment->getVehicle()->getId() : null;
        $data->start = $settings->toLocal($appointment->getStartTime())->format('Y-m-d H:i:s');
        $data->end = $settings->toLocal($appointment->getEndTime())->format('Y-m-d H:i:s');
        $data->note = $appointment->getNote();
        $data->repairOrderId = $appointment->getRepairOrder()?->getId() !== null ? (string) $appointment->getRepairOrder()->getId() : null;
        $data->status = $appointment->getStatus()->value;
        $technician = $appointment->getTechnician() ?? $appointment->getRepairOrder()?->getMasterTechnician();
        $data->technicianId = $technician?->getId() !== null ? (string) $technician->getId() : null;

        return $data;
    }

    /**
     * #932: the start as the form shows it ("2026-12-17 9:00 AM"), or null when it is blank or not a real
     * date and time. A re-render of a refused post holds whatever was typed ("1e5", "abc-01-01",
     * Arabic digits, a five-digit year), and the template's |date filter threw on those: a 500.
     */
    public function startLabel(): ?string
    {
        $real = $this->start !== null ? ScheduleSettings::realDateTime($this->start) : null;

        return $real !== null ? (new \DateTimeImmutable($real))->format('Y-m-d g:i A') : null;
    }

    /** #932: the day the booking calendar opens on: the start's, when it is a real one. */
    public function startDay(): ?string
    {
        $real = $this->start !== null ? ScheduleSettings::realDateTime($this->start) : null;

        return $real !== null ? substr($real, 0, 10) : null;
    }

    public function appointmentType(): AppointmentType
    {
        return AppointmentType::tryFrom((string) $this->type) ?? AppointmentType::Repair;
    }

    /** A Repair order or Bodywork appointment needs its vehicle; the length is half an hour to a day. */
    #[Assert\Callback]
    public function validateRules(ExecutionContextInterface $context): void
    {
        if ($this->vehicleId === null && $this->appointmentType()->needsVehicle()) {
            $context->buildViolation(sprintf('Choose the vehicle: a %s appointment needs one.', $this->appointmentType()->label()))->atPath('vehicleId')->addViolation();
        }
        $start = $this->start !== null ? \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $this->start) : false;
        $end = $this->end !== null ? \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $this->end) : false;
        if ($start !== false && $end !== false) {
            $seconds = $end->getTimestamp() - $start->getTimestamp();
            if (!MaxInterval::appointment()->allows($seconds)) {
                $context->buildViolation('The duration must be between 0.5 and 24 hours.')->atPath('end')->addViolation();
            }
        }
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        return array_map(static fn (AppointmentStatus $status): string => $status->value, AppointmentStatus::cases());
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_map(static fn (AppointmentType $type): string => $type->value, AppointmentType::cases());
    }
}
