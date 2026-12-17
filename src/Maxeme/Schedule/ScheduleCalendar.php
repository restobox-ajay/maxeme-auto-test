<?php

declare(strict_types=1);

namespace App\Maxeme\Schedule;

use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Repository\AppointmentRepository;
use App\Maxeme\Validation\ContactFormat;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The JSON the appointment calendar and the booking form's calendar read (legacy
 * AppointmentController feeds), in shop time: FullCalendar is given local times without an offset.
 */
final class ScheduleCalendar
{
    private const LOCAL = 'Y-m-d\TH:i:s';

    public function __construct(
        private readonly AppointmentRepository $appointments,
        private readonly ScheduleSettings $settings,
        private readonly UrlGeneratorInterface $urls,
        private readonly DocumentNumbers $numbers,
    ) {
    }

    /**
     * Calendar events for [$start, $end) (shop dates), legacy convertAppointmentToArray().
     *
     * @return list<array<string, mixed>>
     */
    public function events(string $start, string $end): array
    {
        return array_map(
            $this->event(...),
            $this->appointments->startingBetween($this->settings->dayStartsAt($this->day($start)), $this->settings->dayStartsAt($this->day($end))),
        );
    }

    /**
     * One event: "[status] vehicle", the customer, the phone and the description (the repair order's
     * short description, else the appointment's note) on lines of their own; coloured by its
     * service (or its own colour), else by its status.
     *
     * @return array<string, mixed>
     */
    public function event(Appointment $appointment): array
    {
        $client = $appointment->getClient();
        $id = ['id' => $appointment->getId()];
        $repairOrder = $appointment->getRepairOrder();
        $type = $appointment->getType();
        $description = $repairOrder?->getName() ?: $appointment->getNote();
        $lines = [
            // "[New] 2011 TOYOTA CAMRY"; a direct booking says what it is for: "[New · Bodywork] …".
            sprintf('[%s%s] %s', $appointment->getStatus()->label(), $type->hasRepairOrder() ? '' : ' · ' . $type->label(), $appointment->getVehicle()?->getFullName() ?? '(no vehicle)'),
            $client->getFullName(),
            ContactFormat::phone($client->getPhone1()),
            sprintf('Description: %s', $description),
        ];
        // Its own technician, else its repair order's (mockup 986d771).
        if (($technician = $appointment->getTechnician() ?? $repairOrder?->getMasterTechnician()) !== null) {
            $lines[] = 'Assigned Technician: ' . $technician->getName();
        }
        $colour = $appointment->getCalendarColour();
        $vehicle = $appointment->getVehicle();

        return [
            'id' => (string) $appointment->getId(),
            'title' => implode(' ', $lines),
            'start' => $this->local($appointment->getStartTime()),
            'end' => $this->local($appointment->getEndTime()),
            'classNames' => ['appt-' . $appointment->getStatus()->value, ...($appointment->isFixedOnCalendar() ? ['appt-fixed'] : [])],
            // Completed, cancelled or paid: no dragging or resizing (mockup appointments.html).
            ...($appointment->isFixedOnCalendar() ? ['editable' => false] : []),
            ...($colour !== null ? ['backgroundColor' => $colour, 'borderColor' => $colour] : []),
            'extendedProps' => [
                'status' => $appointment->getStatus()->value,
                'type' => $type->value,
                'lines' => $lines,
                // The narrow block (overlapping appointments) shows the vehicle on its own line.
                'vehicle' => $vehicle?->getFullName(),
                'repairOrder' => $repairOrder !== null ? $this->numbers->repairOrderNumber($repairOrder) : null,
                'urls' => [
                    'client' => $this->urls->generate('maxeme_appointment_client', $id),
                    'invoice' => $this->urls->generate('maxeme_invoice_for_appointment', $id),
                    'time' => $this->urls->generate('maxeme_appointment_time', $id),
                    'delete' => $this->urls->generate('maxeme_appointment_delete', $id),
                    'checkIn' => $this->urls->generate('maxeme_appointment_check_in', $id),
                    // Its repair order, or a new one for the client and vehicle (mockup 051cc07); none for a direct booking.
                    'repairOrder' => match (true) {
                        $repairOrder !== null => $this->urls->generate('maxeme_repair_order_edit', ['id' => $repairOrder->getId()]),
                        $type->hasRepairOrder() => $this->urls->generate('maxeme_repair_order_new', ['appointment' => $appointment->getId()]),
                        default => null,
                    },
                ],
            ],
        ];
    }

    /**
     * Every slot of $date's working day with how many appointments start in it (legacy
     * getAppointmentCountsInTimeslots, which only counted exact start matches; this counts any start
     * inside the slot).
     *
     * @return list<array{title: string, start: string, end: string, count: int}>
     */
    public function slotCounts(string $date): array
    {
        $date = $this->day($date);
        $zone = $this->settings->timezone();
        $slot = new \DateTimeImmutable($date . ' ' . $this->settings->dayStart, $zone);
        $close = new \DateTimeImmutable($date . ' ' . $this->settings->dayEnd, $zone);
        $step = new \DateInterval(sprintf('PT%dM', $this->settings->slotMinutes));

        $counts = [];
        foreach (self::occupying($this->appointments->startingBetween($slot->setTimezone(new \DateTimeZone('UTC')), $close->setTimezone(new \DateTimeZone('UTC')))) as $appointment) {
            $key = $this->slotOf($this->settings->toLocal($appointment->getStartTime()));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        $slots = [];
        for (; $slot < $close; $slot = $slot->add($step)) {
            $slots[] = [
                'title' => $slot->format('g:i A'),
                'start' => $slot->format(self::LOCAL),
                'end' => $slot->add($step)->format(self::LOCAL),
                'count' => $counts[$slot->format(self::LOCAL)] ?? 0,
            ];
        }

        return $slots;
    }

    /**
     * How many appointments start on each day of [$start, $end) (legacy getAppointmentCountsInDays).
     *
     * @return list<array{title: string, start: string, allDay: true}>
     */
    public function dayCounts(string $start, string $end): array
    {
        $days = [];
        foreach (self::occupying($this->appointments->startingBetween($this->settings->dayStartsAt($this->day($start)), $this->settings->dayStartsAt($this->day($end)))) as $appointment) {
            $day = $this->settings->toLocal($appointment->getStartTime())->format('Y-m-d');
            $days[$day] = ($days[$day] ?? 0) + 1;
        }

        $events = [];
        foreach ($days as $day => $count) {
            $events[] = ['title' => (string) $count, 'start' => $day, 'allDay' => true];
        }

        return $events;
    }

    /**
     * Who starts in the slot beginning at $slotStart (shop time), legacy getEventsStartOnDatetime.
     *
     * @return list<array{name: string, vehicle: string, start: string, end: string}>
     */
    public function slotAppointments(string $slotStart): array
    {
        // #930: a time that is not a real one ("25:00", "10:61", "2027-12-32 09:00") has nobody starting in it.
        $real = ScheduleSettings::realDateTime($slotStart);
        if ($real === null) {
            return [];
        }
        $from = $this->settings->toUtc($real);
        $to = $from->add(new \DateInterval(sprintf('PT%dM', $this->settings->slotMinutes)));

        return array_map(fn (Appointment $appointment): array => [
            'name' => $appointment->getClient()->getFullName(),
            'vehicle' => $appointment->getVehicle()?->getFullName() ?? '(no vehicle)',
            'start' => $this->settings->toLocal($appointment->getStartTime())->format('h:i A'),
            'end' => $this->settings->toLocal($appointment->getEndTime())->format('h:i A'),
        ], self::occupying($this->appointments->startingBetween($from, $to)));
    }

    /**
     * QA #47: the day and slot counts counted cancelled appointments too ("Dec 4" still had the
     * cancelled one). A cancelled or no-show appointment holds no bay, so it is left out.
     *
     * @param list<Appointment> $appointments
     *
     * @return list<Appointment>
     */
    private static function occupying(array $appointments): array
    {
        return array_values(array_filter($appointments, static fn (Appointment $appointment): bool => !in_array($appointment->getStatus(), [AppointmentStatus::Cancelled, AppointmentStatus::NoShow], true)));
    }

    /**
     * QA #47: the calendar took 3 cars in one 9:00 slot without a word. When the slot $appointment
     * starts in now holds more than the shop's busy_slot_count, a warning to show (the booking stands).
     */
    public function busyWarning(Appointment $appointment): ?string
    {
        $local = $this->settings->toLocal($appointment->getStartTime());
        $slotStart = $this->settings->toUtc($this->slotOf($local));
        $slotEnd = $slotStart->add(new \DateInterval(sprintf('PT%dM', $this->settings->slotMinutes)));
        $count = count(self::occupying($this->appointments->startingBetween($slotStart, $slotEnd)));
        if ($count <= $this->settings->busySlotCount) {
            return null;
        }

        return sprintf('Note: %d cars are now booked at %s on %s, more than the %d a time slot takes. Check the bays are free, or move one.', $count, $local->format('g:i A'), $local->format('m/d/Y'), $this->settings->busySlotCount);
    }

    /**
     * QA 675: an appointment saved over another one with no word. A warning (the booking stands)
     * naming the same car's other booking at that time, or the bookings filling every bay then.
     */
    public function overlapWarning(Appointment $appointment): ?string
    {
        if (!$appointment->getStatus()->isPending()) {
            return null;
        }
        $others = $this->appointments->overlapping($appointment);
        $label = fn (Appointment $other): string => sprintf('%s-%s (%s)', $this->settings->toLocal($other->getStartTime())->format('m/d/Y g:i A'), $this->settings->toLocal($other->getEndTime())->format('g:i A'), trim($other->getClient()->getDisplayName()));
        $sameCar = array_values(array_filter($others, static fn (Appointment $other): bool => $appointment->getVehicle() !== null ? $other->getVehicle() === $appointment->getVehicle() : $other->getClient() === $appointment->getClient()));
        if ($sameCar !== []) {
            return sprintf('Note: this car is already booked at that time: %s. Check it is not booked twice.', implode('; ', array_map($label, $sameCar)));
        }
        if (count($others) + 1 > $this->settings->busySlotCount) {
            return sprintf('Note: %d cars are booked at overlapping times, more than the %d bays: %s. Check the bays are free, or move one.', count($others) + 1, $this->settings->busySlotCount, implode('; ', array_map($label, $others)));
        }

        return null;
    }

    /** #930: a real Y-m-d, else today in shop time (what the controller does for text it cannot read): defence in depth for callers other than the controller. */
    private function day(string $date): string
    {
        return ScheduleSettings::realDate($date) ?? $this->settings->toLocal(new \DateTimeImmutable())->format('Y-m-d');
    }

    private function local(\DateTimeImmutable $time): string
    {
        return $this->settings->toLocal($time)->format(self::LOCAL);
    }

    /** The start of the slot $time falls in, as a local calendar string. */
    private function slotOf(\DateTimeImmutable $time): string
    {
        $minutes = (int) $time->format('i');

        return $time->setTime((int) $time->format('H'), $minutes - $minutes % $this->settings->slotMinutes)->format(self::LOCAL);
    }
}
