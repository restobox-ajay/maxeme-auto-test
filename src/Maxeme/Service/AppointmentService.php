<?php

declare(strict_types=1);

namespace App\Maxeme\Service;

use App\Validation\DateBounds;
use App\Validation\MaxInterval;
use App\Maxeme\Security\Permission;
use Symfony\Bundle\SecurityBundle\Security;
use App\Entity\AdminUser;
use App\Maxeme\Dto\AppointmentData;
use App\Maxeme\Staff\Technicians;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Schedule\ScheduleSettings;
use Doctrine\ORM\EntityManagerInterface;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrderInventoryReservation;
use App\Maxeme\Entity\ServiceReminderQueueEntry;
use App\Maxeme\Enum\RepairOrderStatus;

/**
 * Appointment changes (legacy AppointmentController save / edit / time edit / status / delete).
 * Times arrive in shop time and are stored in UTC.
 *
 * Every method throws \DomainException with a user-facing message when the change is refused.
 */
final class AppointmentService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ScheduleSettings $settings,
        private readonly InvoiceService $invoices,
        private readonly RepairOrderWriter $repairOrders,
        private readonly Technicians $technicians,
        private readonly Security $security,
    ) {
    }

    /**
     * A new appointment. A repair-order appointment must pick one of the client's open repair orders
     * or make a new one (mockup 25368c7): the new repair order is for the same client and vehicle,
     * with the note as its internal comment.
     *
     * @param AppointmentData $data already validated
     */
    public function book(Client $client, AppointmentData $data, ?AdminUser $user = null): Appointment
    {
        // QA 676: a deleted (inactive) client is hidden from lists and searches: no new bookings until
        // they are reactivated.
        if (!$client->isActive()) {
            throw new \DomainException(sprintf('%s is inactive (deleted), so no new appointment can be booked. Reactivate the client on their page first.', trim($client->getFullName()) ?: 'This client'));
        }
        $type = $data->appointmentType();
        [$start, $end] = $this->times((string) $data->start, (string) $data->end);
        $appointment = new Appointment($client, $this->vehicle($client, $data->vehicleId), $start, $end);
        $appointment->setType($type);
        $appointment->setNote($data->note);

        if ($type->hasRepairOrder()) {
            if ($data->repairOrderId === null) {
                throw new \DomainException('Choose the repair order this appointment is for, or "+ Create new repair order".');
            }
            if ($data->repairOrderId === AppointmentData::NEW_REPAIR_ORDER) {
                // Spec §17: opening a repair order is the Work Order area (Receptionist has View only).
                if (!$this->security->isGranted(Permission::WORK_ORDER_EDIT)) {
                    throw new \DomainException('Your role cannot open a repair order. Choose one of the client\'s open repair orders, or book the appointment as Other.');
                }
                if ($appointment->getVehicle() === null) {
                    throw new \DomainException('Choose the vehicle before making a repair order for it.');
                }
                $repairOrder = $this->repairOrders->start($user, $client, $appointment->getVehicle());
                $repairOrder->setConcern($data->note);
                // The odometer starts at the vehicle's last reading, as on the new repair order page.
                // Deleted there, it stays deleted (MA-035): check-in does not fill it in again.
                if (trim((string) $appointment->getVehicle()->getMileage()) !== '') {
                    $repairOrder->setMileage($appointment->getVehicle()->getMileage())->setMileageUnit($appointment->getVehicle()->getMileageUnit());
                }
                // QA #26: the booking note is also the repair name (the calendar shows it).
                if (trim((string) $data->note) !== '') {
                    $repairOrder->setName(mb_substr(trim((string) $data->note), 0, 255));
                }
                $this->entityManager->persist($repairOrder);
                $appointment->attachTo($repairOrder);
            } else {
                $this->useRepairOrder($appointment, $data);
            }
        }

        $this->assignTechnician($appointment, $data);
        $this->entityManager->persist($appointment);
        $this->entityManager->flush();

        return $appointment;
    }

    /** @param AppointmentData $data already validated */
    public function update(Appointment $appointment, AppointmentData $data): void
    {
        // Locked (its repair order is paid): only the note is kept from the form.
        if ($appointment->isLocked()) {
            $appointment->setNote($data->note);
            $this->entityManager->flush();

            return;
        }
        // QA 836: refuse before anything is changed, as booking does: a Repair appointment must keep a
        // repair order (detaching it would leave the previous one an orphan empty shell).
        if ($data->appointmentType()->hasRepairOrder() && $data->repairOrderId === null) {
            throw new \DomainException('Choose the repair order this appointment is for, or "+ Create new repair order".');
        }
        // QA 834: the same transition rules as markStatus()/checkIn(), checked before anything changes.
        if ($data->status !== null) {
            $this->assertEditableStatus($appointment, AppointmentStatus::from($data->status));
        }
        $appointment->changeVehicle($this->vehicle($appointment->getClient(), $data->vehicleId, $appointment->getVehicle()));
        $appointment->reschedule(...$this->times((string) $data->start, (string) $data->end));
        $appointment->setNote($data->note);
        $appointment->setType($data->appointmentType());
        if ($data->appointmentType()->hasRepairOrder()) {
            $this->useRepairOrder($appointment, $data);
        }
        $this->assignTechnician($appointment, $data);
        if ($data->status !== null) {
            $status = AppointmentStatus::from($data->status);
            $arrives = $status === AppointmentStatus::InProgress && !in_array($appointment->getStatus(), [AppointmentStatus::InProgress, AppointmentStatus::Extended], true);
            $appointment->setStatus($status);
            // MA-037: In Progress picked here is a check-in too.
            if ($arrives) {
                $this->repairOrders->carArrived($appointment);
            }
        }
        $this->entityManager->flush();
    }

    /**
     * QA 834: the edit form's status select follows the status buttons' rules. Keeping the status is
     * always fine; Completed needs the car checked in first and can never be undone (else it could be
     * cancelled and deleted, bypassing the completed-cannot-be-deleted guard); Extended is only for a
     * vehicle that has arrived (mockup 551ab32).
     */
    private function assertEditableStatus(Appointment $appointment, AppointmentStatus $status): void
    {
        $current = $appointment->getStatus();
        if ($status === $current) {
            return;
        }
        $arrived = in_array($current, [AppointmentStatus::InProgress, AppointmentStatus::Extended], true);
        if ($current === AppointmentStatus::Complete) {
            throw new \DomainException(sprintf('A completed appointment cannot be changed to %s.', $status->label()));
        }
        if ($status === AppointmentStatus::Complete && !$arrived) {
            throw new \DomainException(sprintf('%s appointment cannot be marked Completed: check the vehicle in (In Progress) first.', $current === AppointmentStatus::New ? 'A new' : 'A '.strtolower($current->label())));
        }
        if ($status === AppointmentStatus::Extended && !$arrived) {
            throw new \DomainException('Extended is only for a vehicle that has arrived: check it in (In Progress) first.');
        }
    }

    /** Dragged or resized on the calendar. */
    public function move(Appointment $appointment, string $start, string $end): void
    {
        $appointment->assertUnlocked();
        if ($appointment->isFixedOnCalendar()) {
            throw new \DomainException(sprintf('A %s appointment stays where it is: it can not be moved.', strtolower($appointment->getStatus()->label())));
        }
        [$from, $to] = $this->times($start, $end);
        // The same rules as the edit form (AppointmentData): half an hour to a day, inside the scheduling range.
        if (!MaxInterval::appointment()->allows($to->getTimestamp() - $from->getTimestamp())) {
            throw new \DomainException('The duration must be between 0.5 and 24 hours.');
        }
        foreach ([$from, $to] as $time) {
            if (!DateBounds::tight()->contains($time)) {
                throw new \DomainException(DateBounds::tight()->message());
            }
        }
        $appointment->reschedule($from, $to);
        $this->entityManager->flush();
    }

    /**
     * QA #47: No Show and Cancelled for a booked (New) appointment, Extended for a car already here
     * (In Progress), straight from the lists, so staff do not Delete instead (losing the history and
     * the dashboard's no-show count).
     */
    public function markStatus(Appointment $appointment, AppointmentStatus $status): void
    {
        $appointment->assertUnlocked();
        $allowed = match ($status) {
            AppointmentStatus::NoShow, AppointmentStatus::Cancelled => $appointment->getStatus() === AppointmentStatus::New,
            AppointmentStatus::Extended => $appointment->getStatus() === AppointmentStatus::InProgress,
            // QA 672: the customer came late after No Show was pressed: booked again (the History keeps the No Show).
            AppointmentStatus::New => $appointment->getStatus() === AppointmentStatus::NoShow,
            default => false,
        };
        if (!$allowed) {
            $current = strtolower($appointment->getStatus()->label());
            throw new \DomainException(sprintf('%s %s appointment cannot be marked %s.', preg_match('/^[aeiou]/', $current) === 1 ? 'An' : 'A', $current, $status->label()));
        }
        $appointment->setStatus($status);
        $this->entityManager->flush();
    }

    /** The car is here: the appointment is In Progress, and its repair order's work starts (as on the repair order page). */
    public function checkIn(Appointment $appointment): void
    {
        $appointment->assertUnlocked();
        $this->repairOrders->checkIn($appointment);
    }

    /** Only while it is not completed; its invoice goes with it. */
    /**
     * Deleted with its invoice. Its repair order goes too when it is still an untouched shell (made
     * for this booking and never worked on: see isEmptyShell), unless $keepRepairOrder (deleted from
     * that repair order's own page). A repair order with any work in it stays.
     *
     * @return bool whether its empty repair order was deleted with it
     */
    public function delete(Appointment $appointment, bool $keepRepairOrder = false): bool
    {
        $appointment->assertUnlocked();
        if ($appointment->getStatus() === AppointmentStatus::Complete) {
            throw new \DomainException('A completed appointment cannot be deleted.');
        }
        $repairOrder = $appointment->getRepairOrder();
        $dropRepairOrder = !$keepRepairOrder && $repairOrder !== null && $this->isEmptyShell($repairOrder, $appointment);
        $this->invoices->deleteFor($appointment);
        $this->entityManager->remove($appointment);
        if ($dropRepairOrder) {
            $this->entityManager->remove($repairOrder);
        }
        $this->entityManager->flush();

        return $dropRepairOrder;
    }

    /**
     * Still as booking made it: Estimate Being Built, no services, fees or notes, no other
     * appointment, and nothing else refers to it (invoice, stock hold, reminder).
     */
    private function isEmptyShell(RepairOrder $repairOrder, Appointment $appointment): bool
    {
        if ($repairOrder->getStatus() !== RepairOrderStatus::EstimateBeingBuilt
            || $repairOrder->getJobs() !== [] || $repairOrder->getCharges() !== [] || !$repairOrder->getNotes()->isEmpty()) {
            return false;
        }
        foreach ($repairOrder->getAppointments() as $other) {
            if ($other !== $appointment) {
                return false;
            }
        }
        foreach ([Invoice::class, RepairOrderInventoryReservation::class, ServiceReminderQueueEntry::class] as $class) {
            $count = (int) $this->entityManager->createQueryBuilder()
                ->select('COUNT(x)')->from($class, 'x')->where('x.repairOrder = :ro')->setParameter('ro', $repairOrder)
                ->getQuery()->getSingleScalarResult();
            if ($count > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * The technician picked on the form (mockup 986d771): an active technician, or the one it already
     * had. On a repair order's appointment it becomes the repair order's technician too, and so its
     * other appointments' (RepairOrder::setMasterTechnician); a repair order's technician is never
     * blanked by an appointment that leaves the field empty when it had none.
     */
    private function assignTechnician(Appointment $appointment, AppointmentData $data): void
    {
        $own = $appointment->getTechnician();
        $repairOrder = $appointment->getRepairOrder();
        $technician = $this->technicians->pick($data->technicianId, $own ?? $repairOrder?->getMasterTechnician());
        if ($repairOrder !== null && ($technician !== null || $own !== null)) {
            if ($repairOrder->getMasterTechnician() !== $technician) {
                $repairOrder->setMasterTechnician($technician);
                $repairOrder->touch();
            }
        }
        $appointment->setTechnician($technician);
    }

    /** The repair order picked on the form: one of the client's, for the appointment's vehicle, or none. */
    private function useRepairOrder(Appointment $appointment, AppointmentData $data): void
    {
        if ($data->repairOrderId === null || $data->repairOrderId === AppointmentData::NEW_REPAIR_ORDER) {
            $appointment->detachRepairOrder();

            return;
        }
        $repairOrder = $this->entityManager->find(RepairOrder::class, (int) $data->repairOrderId);
        if ($repairOrder === null || $repairOrder->getClient() !== $appointment->getClient()) {
            throw new \DomainException("Choose one of the client's repair orders.");
        }
        if ($repairOrder->getVehicle() !== $appointment->getVehicle()) {
            throw new \DomainException('That repair order is for another vehicle; choose the vehicle it is for, or another repair order.');
        }
        $appointment->attachTo($repairOrder);
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} UTC */
    private function times(string $start, string $end): array
    {
        // Strict "Y-m-d H:i:s" only: no free-form text ("tomorrow", "@1900000000"), no rollover (2028-02-30),
        // and an empty or missing time is refused, never read as "now".
        foreach (['start' => $start, 'end' => $end] as $name => $text) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $text);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d H:i:s') !== $text) {
                throw new \DomainException(sprintf('Enter the %s time as a date and time (Y-m-d H:i:s).', $name));
            }
        }
        try {
            return [$this->settings->toUtc($start), $this->settings->toUtc($end)];
        } catch (\InvalidArgumentException $exception) {
            throw new \DomainException($exception->getMessage(), previous: $exception);
        }
    }

    /** One of the client's active vehicles, or the one the appointment already has even if no longer active; null for none. */
    private function vehicle(Client $client, ?string $vehicleId, ?Vehicle $current = null): ?Vehicle
    {
        if ($vehicleId === null) {
            return null;
        }
        $vehicle = $this->entityManager->find(Vehicle::class, (int) $vehicleId);
        if (!$vehicle instanceof Vehicle || $vehicle->getClient() !== $client || (!$vehicle->isActive() && $vehicle !== $current)) {
            throw new \DomainException('Choose one of this client\'s vehicles.');
        }

        return $vehicle;
    }
}
