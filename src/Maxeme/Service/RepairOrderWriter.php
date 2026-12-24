<?php

declare(strict_types=1);

namespace App\Maxeme\Service;

use App\Validation\DateBounds;
use App\Entity\AdminUser;
use App\Maxeme\Accounting\InvoiceSettings;
use App\Maxeme\Accounting\Money;
use App\Maxeme\Accounting\RepairOrderCalculator;
use App\Maxeme\Dto\RepairOrderAppointmentData;
use App\Maxeme\Dto\DocumentChargeData;
use App\Maxeme\Dto\RepairOrderData;
use App\Maxeme\Dto\RepairOrderForm;
use App\Maxeme\Dto\RepairOrderJobData;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\ClientAddress;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderCharge;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Entity\RepairOrderJobLine;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Enum\WorkStatus;
use App\Maxeme\Staff\Technicians;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\AppointmentType;
use App\Maxeme\Enum\MileageUnit;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\ServiceLineType;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Maxeme\Security\Permission;
use App\Maxeme\Validation\AmountTier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Saves the repair order page: checks everything first (each message keyed by the field it is
 * about), and only when nothing is wrong applies it all and saves in one flush, recalculating
 * the totals. Nothing is written when anything is refused.
 */
final class RepairOrderWriter
{
    /** A new appointment's length when none is typed, in hours (mockup 2371126). */
    private const APPOINTMENT_HOURS = 2.0;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly ServiceLineBuilder $lineBuilder,
        private readonly RepairOrderCalculator $calculator,
        private readonly InvoiceSettings $taxRates,
        private readonly \App\Maxeme\Accounting\RepairOrderTaxFreezer $taxFreezer,
        private readonly ScheduleSettings $schedule,
        private readonly Technicians $technicians,
        private readonly RepairOrderStatusChange $statusChange,
        private readonly DocumentNumbers $numbers,
        private readonly RecordRules $rules,
        private readonly DeclinedWorkService $declinedWork,
        private readonly Security $security,
    ) {
    }

    /** A new, unsaved repair order: today's tax rates, the person starting it as advisor, and the customer when known. */
    /** A new repair order, for $client (and $vehicle, when it is one of the client's) if given. */
    public function start(?AdminUser $advisor, ?Client $client = null, ?Vehicle $vehicle = null): RepairOrder
    {
        $repairOrder = new RepairOrder($this->taxRates->gstRate(), $this->taxRates->pstRate());
        $repairOrder->setAdvisor($advisor);
        if ($client !== null) {
            $repairOrder->setCustomer($client, $vehicle !== null && $vehicle->getClient() === $client && $vehicle->isActive() ? $vehicle : null);
        }

        return $repairOrder;
    }

    /** The key of save()'s errors that means "the status move needs a yes": the page shows the confirm box. */
    public const CONFIRM_MOVE = '_confirmMove';

    /** @return array<string, string> field => message; empty when it was saved */
    public function save(RepairOrder $repairOrder, RepairOrderForm $form): array
    {
        $data = $form->data;
        // Paid, so locked (mockup ee7a843): only notes, which are saved elsewhere.
        if ($repairOrder->isLocked()) {
            return ['status' => sprintf('%s is paid, so it is locked. Mark its invoice unpaid or cancelled first (a refund) and it unlocks.', $this->numbers->repairOrderNumber($repairOrder))];
        }
        // #808: too many rows, or a form PHP cut short: nothing is saved, and the page says why.
        if ($form->overflow !== null) {
            return ['rows' => $form->overflow];
        }
        $errors = FieldErrors::from($this->validator->validate($data));
        // QA 668: Odometer in / out as on the vehicle form (a whole number, not negative, at most
        // 9,999,999). An old repair order's free text ("76426 miles") left as it was still saves.
        foreach (['mileage' => $repairOrder->getMileage(), 'mileageOut' => $repairOrder->getMileageOut()] as $field => $saved) {
            $typed = trim((string) $data->{$field});
            if ($typed !== '' && $typed !== trim((string) $saved) && preg_match(\App\Maxeme\Validation\InputRule::Mileage->regex(), $typed) !== 1) {
                $errors[$field] = sprintf('%s: %s', $field === 'mileage' ? 'Odometer' : 'Odometer out', \App\Maxeme\Validation\InputRule::Mileage->message());
            }
        }
        $to = RepairOrderStatus::tryFrom((string) $data->status) ?? $repairOrder->getStatus();
        $from = $repairOrder->getStatus();
        // QA 678: the work done as saved, before this save changes the services' work statuses.
        $savedDone = self::doneJobNames($repairOrder->getJobs());
        $before = self::fingerprint($repairOrder);
        $savedTotals = [$repairOrder->getSubtotal(), $repairOrder->getChargeTotal(), $repairOrder->getGst(), $repairOrder->getPst(), $repairOrder->getTotal()];

        [$client, $clientErrors] = $this->client($form, $repairOrder);
        [$vehicle, $vehicleErrors] = $this->vehicle($form, $client, $repairOrder);
        $errors += $clientErrors + $vehicleErrors;

        // The advisor is no longer on the page (mockup 986d771): it stays the person who started it.
        try {
            $technician = $this->technicians->pick($data->masterTechnicianId, $repairOrder->getMasterTechnician());
        } catch (\DomainException) {
            $technician = null;
            $errors['masterTechnicianId'] = 'Choose an assigned technician from the list.';
        }

        // Every repair order is for a customer and one of their vehicles (audit fix 34181b0).
        if ($client === null && !isset($errors['clientId'])) {
            $errors['clientId'] = 'Choose the customer, or add a new one.';
        }
        if ($vehicle === null && !isset($errors['vehicleId'])) {
            $errors['vehicleId'] = 'Choose the vehicle, or add a new one.';
        }
        // The pickup address: one of the customer's address book, or none (mockup a38e7a2).
        $pickup = null;
        if ($data->pickupAddressId !== null && $client !== null && $client->getId() !== null) {
            $pickup = $this->entityManager->find(ClientAddress::class, (int) $data->pickupAddressId);
            if ($pickup === null || $pickup->getClient() !== $client) {
                $pickup = null;
                $errors['pickupAddressId'] = 'Choose one of the customer\'s addresses, or none.';
            }
        }
        // Started from an appointment that has no repair order (?appointment=): it becomes this one's.
        $fromAppointment = $repairOrder->getId() === null && $form->fromAppointmentId !== null ? $this->entityManager->find(Appointment::class, (int) $form->fromAppointmentId) : null;
        if ($fromAppointment !== null && ($fromAppointment->getRepairOrder() !== null || $fromAppointment->isLocked() || ($client !== null && $fromAppointment->getClient() !== $client))) {
            $fromAppointment = null;
        }

        [$jobs, $jobErrors, $declinedJobs] = $this->jobs($repairOrder, $form->jobs, $technician);
        [$charges, $chargeErrors] = $this->charges($repairOrder, $form->charges);
        $errors += $jobErrors + $chargeErrors;
        // The status rules see the services as posted (QA 673, 678), and the work done as saved.
        $errors += $this->statusRules($repairOrder, $to, $form->confirmMove, $jobs, $savedDone);

        // Spec §17: booking is the Appointment area. A role with Work Order Edit but only Appointment View
        // (Technician) sees the appointments read-only; anything posted for them is ignored, the saved ones stay.
        $canBook = $this->security->isGranted(Permission::APPOINTMENT_EDIT);
        $appointmentErrors = $canBook ? $this->checkAppointments($repairOrder, $form->appointments, $client, $vehicle) : [];
        $errors += $appointmentErrors;

        if ($errors !== []) {
            return $errors;
        }

        // A customer or vehicle typed in on the page is created with it.
        foreach ([$client, $vehicle] as $new) {
            if ($new !== null && $new->getId() === null) {
                $this->entityManager->persist($new);
            }
        }

        $oldName = $repairOrder->getName();
        $data->applyTo($repairOrder);
        self::renameAppointments($repairOrder, $oldName);
        // Into Invoiced from Completed / Picked Up keeps which it was (to go back to on a refund).
        if (!($to === RepairOrderStatus::Invoiced && $from !== $to && $repairOrder->followPaidInvoice(true))) {
            $repairOrder->setStatus($to);
        }
        $repairOrder
            ->setCustomer($client, $vehicle)
            ->setPickupAddress($pickup)
            ->setMasterTechnician($technician);
        // QA #46: a service marked Declined is taken off and kept as declined work (not charged).
        foreach ($declinedJobs as $declinedJob) {
            $this->declinedWork->keep($declinedJob, $repairOrder);
        }
        $repairOrder->replaceJobs($jobs);
        $repairOrder->replaceCharges($charges);
        if (!$this->calculator->apply($repairOrder)) {
            return ['charges' => \App\Maxeme\Accounting\BelowZero::message()];
        }
        // #806: the totals must fit the DECIMAL(10,2) columns they are stored in.
        foreach ([$repairOrder->getSubtotal(), $repairOrder->getTotal()] as $sum) {
            if (AmountTier::DocumentTotal->exceeds($sum)) {
                return ['total' => AmountTier::DocumentTotal->message()];
            }
        }
        // Finished work saved without touching its services, fees or rates keeps the money it was saved
        // with (audit fix 34181b0): a later change in a tax class or price never re-prices it.
        if ($from->isWorkDone() && $to->isWorkDone() && self::fingerprint($repairOrder) === $before) {
            $repairOrder->setTotals(...$savedTotals);
        }

        // MA-053: the service slots to show next time: blank rows disappear on Save.
        if ($form->jobSlots !== null) {
            $repairOrder->setJobSlots(max($form->jobSlots, count($repairOrder->getJobs())));
        }
        $this->entityManager->persist($repairOrder);
        if ($fromAppointment !== null && $vehicle !== null) {
            if ($fromAppointment->getVehicle() !== $vehicle) {
                $fromAppointment->changeVehicle($vehicle);
            }
            // MA-056: a direct booking (Bodywork, …) that got a repair order is now that repair order's visit.
            if (!$fromAppointment->getType()->hasRepairOrder()) {
                $fromAppointment->setType(AppointmentType::Repair);
            }
            $fromAppointment->attachTo($repairOrder);
            $fromAppointment->setTechnician($repairOrder->getMasterTechnician() ?? $fromAppointment->getTechnician());
        }
        if ($canBook) {
            $this->applyAppointments($repairOrder, $form->appointments, $vehicle);
        }
        self::updateVehicleMileage($repairOrder, $vehicle);
        $this->entityManager->flush();

        return [];
    }

    /**
     * The repair order's Odometer In is kept on the vehicle (as the invoice form does, legacy
     * setupVehicleInfo) when it is higher than the vehicle's reading, so the vehicle page and the
     * reminders show the latest mileage. A lower reading (a typo, an older repair order saved again)
     * leaves the vehicle as it is; a vehicle with no reading, or free text, takes it.
     */
    private static function updateVehicleMileage(RepairOrder $repairOrder, ?Vehicle $vehicle): void
    {
        // Odometer out (QA #42), when it is there and not below the reading in, is the later one.
        $in = self::mileageNumber($repairOrder->getMileage());
        $out = self::mileageNumber($repairOrder->getMileageOut());
        $text = $out !== null && ($in === null || $out >= $in) ? $repairOrder->getMileageOut() : $repairOrder->getMileage();
        $reading = $out !== null && ($in === null || $out >= $in) ? $out : $in;
        if ($vehicle === null || $reading === null) {
            return;
        }
        $current = self::mileageNumber($vehicle->getMileage());
        if ($current !== null && $vehicle->getMileageUnit() !== $repairOrder->getMileageUnit()) {
            // Compared in the repair order's unit: 1 mile = 1.609344 km.
            $current = $repairOrder->getMileageUnit() === MileageUnit::Km ? $current * 1.609344 : $current / 1.609344;
        }
        if ($current !== null && $reading <= $current) {
            return;
        }
        $vehicle
            ->setMileage($text)
            ->setMileageUnit($repairOrder->getMileageUnit());
    }

    /** "120000", "120,000" or "120000.5" as a number; null for blank or free text ("unknown"). */
    private static function mileageNumber(?string $mileage): ?float
    {
        $text = str_replace(',', '', trim((string) $mileage));

        return preg_match('/^\d+(\.\d+)?$/', $text) === 1 ? (float) $text : null;
    }

    /**
     * The status rules of a save (the board's, RepairOrderStatusChange): a new repair order cannot start
     * Invoiced or Completed, Picked Up (it has no invoice); a saved one is refused or asked first as on
     * the board.
     *
     * @return array<string, string>
     */
    private function statusRules(RepairOrder $repairOrder, RepairOrderStatus $to, bool $confirmed, array $jobs = [], array $savedDone = []): array
    {
        $from = $repairOrder->getStatus();
        // QA 678: Cancelled is for a repair order where no work was done, counting work marked Done on
        // the page as well as work saved as Done.
        if ($to === RepairOrderStatus::Cancelled && $from !== $to) {
            $done = array_values(array_unique([...$savedDone, ...self::doneJobNames($jobs)]));
            if ($done !== []) {
                return ['status' => sprintf('This repair order has work done (%s), so it cannot be Cancelled: Cancelled is for a repair order where no work was done. Remove the services that were not done, complete it and invoice the work done.', implode(', ', $done))];
            }
        }
        // Ticket 12547 (2): no "services not finished" question any more (it replaced QA 673's): the
        // page has no per-service Work status, and completing the repair order marks every service Done.

        if ($repairOrder->getId() === null) {
            return match ($to) {
                RepairOrderStatus::Invoiced => ['status' => 'A new repair order has no paid invoice, so it cannot be Invoiced. Issue an invoice and mark it Paid: the repair order then becomes Invoiced by itself.'],
                RepairOrderStatus::CompletedPickedUp => ['status' => 'A new repair order has no invoice yet. Save it, issue the invoice, then mark it Completed, Picked Up.'],
                default => [],
            };
        }
        try {
            $question = $this->statusChange->confirmationFor($repairOrder, $to);
        } catch (\DomainException $exception) {
            return ['status' => $exception->getMessage()];
        }
        return $question !== null && $question !== '' && !$confirmed ? ['status' => $question, self::CONFIRM_MOVE => '1'] : [];
    }

    /**
     * @param list<RepairOrderJob> $jobs
     *
     * @return list<string> the names of those marked Done
     */
    private static function doneJobNames(array $jobs): array
    {
        return array_values(array_map(
            static fn (RepairOrderJob $job): string => (string) $job->getName(),
            array_filter($jobs, static fn (RepairOrderJob $job): bool => !$job->isBlank() && $job->getWorkStatus() === WorkStatus::Done),
        ));
    }

    /** What its money is made of: services, their lines, fees / discounts and rates. */
    private static function fingerprint(RepairOrder $repairOrder): string
    {
        $number = static fn (?string $value): string => sprintf('%.4f', (float) $value);
        $jobs = array_map(static fn (RepairOrderJob $job): array => [
            $job->getService()?->getId(), $job->getName(), $number($job->getPrice()), $number($job->getQuantity()),
            array_map(static fn (RepairOrderJobLine $line): array => [$line->getType()->value, $line->getItemId(), $number($line->getQuantity()), $number($line->getUnitPrice()), $line->isChargeThrough()], $job->getLines()),
        ], $repairOrder->getJobs());
        $charges = array_map(static fn (RepairOrderCharge $charge): array => [$charge->getKind()->value, $number($charge->getAmount())], $repairOrder->getCharges());

        return (string) json_encode([$repairOrder->getGstRate(), $repairOrder->getPstRate(), $jobs, $charges]);
    }

    /**
     * MA-036: a changed Repair Name shows on its appointments too. One whose note is blank or was the old
     * name follows it; a note of its own ("second visit, parts in") stays.
     */
    private static function renameAppointments(RepairOrder $repairOrder, ?string $oldName): void
    {
        $name = $repairOrder->getName();
        if ($name === null || $name === $oldName) {
            return;
        }
        foreach ($repairOrder->getAppointments() as $appointment) {
            $note = trim((string) $appointment->getNote());
            if ($note === '' || mb_substr($note, 0, 255) === trim((string) $oldName)) {
                $appointment->setNote($name);
            }
        }
    }

    /** An appointment's Check-in: the car is here; work starts if it had not. */
    public function checkIn(Appointment $appointment): void
    {
        $appointment->assertUnlocked();
        $appointment->checkIn();
        $this->carArrived($appointment);
        $this->entityManager->flush();
    }

    /** What $appointment's car being here means for its repair order, however it was checked in; not flushed. */
    public function carArrived(Appointment $appointment): void
    {
        $repairOrder = $appointment->getRepairOrder();
        if ($repairOrder !== null) {
            // QA #27: a job that carries over to another day. Checking in the later appointment ends
            // the earlier ones still open (In Progress or Extended), so only one day shows the car.
            foreach ($repairOrder->getAppointments() as $other) {
                if ($other !== $appointment && $other->getStartTime() < $appointment->getStartTime()
                    && in_array($other->getStatus(), [AppointmentStatus::InProgress, AppointmentStatus::Extended], true)) {
                    $other->complete();
                }
            }
            // MA-037: the repair order follows to In Progress, also with the quote not approved yet.
            $repairOrder->startWorkOnArrival();
            // The appointment's note is the repair name when the repair order has none yet. (The odometer
            // is not filled in here: one deleted on the repair order stays deleted, MA-035.)
            $note = trim((string) $appointment->getNote());
            if (($repairOrder->getName() === null || trim($repairOrder->getName()) === '') && $note !== '') {
                $repairOrder->setName(mb_substr($note, 0, 255));
            }
            $repairOrder->touch();
        }
    }

    /** @return array{0: ?Client, 1: array<string, string>} */
    private function client(RepairOrderForm $form, RepairOrder $repairOrder): array
    {
        $id = $form->data->clientId;
        if ($id === null) {
            return [null, []];
        }
        if ($id === RepairOrderData::NEW) {
            // Spec §17: adding a customer needs People Edit (the "+ New customer" button is hidden without it).
            if (!$this->security->isGranted(Permission::PEOPLE_EDIT)) {
                return [null, ['new_client.firstName' => 'Your role cannot add customers. Pick an existing customer.']];
            }
            $errors = self::prefixed('new_client.', FieldErrors::from($this->validator->validate($form->newClient)));
            if ($form->newClient->firstName === null && $form->newClient->lastName === null) {
                $errors['new_client.firstName'] = 'Enter the new customer\'s name.';
            }
            if ($errors === [] && ($duplicate = $this->rules->clientDuplicate($form->newClient)) !== null) {
                $errors['new_client.email'] = $duplicate;
            }
            $client = new Client();
            if ($errors === []) {
                $form->newClient->applyTo($client);
            }

            return [$client, $errors];
        }

        // Its own customer stays even once deleted (a deleted client keeps their repair orders); a new pick must be active.
        $saved = $repairOrder->getClient();
        $client = $saved !== null && $saved->getId() === (int) $id
            ? $saved
            : $this->entityManager->getRepository(Client::class)->findOneBy(['id' => (int) $id, 'active' => true]);

        return $client !== null ? [$client, []] : [null, ['clientId' => 'Choose a customer from the list.']];
    }

    /** @return array{0: ?Vehicle, 1: array<string, string>} */
    private function vehicle(RepairOrderForm $form, ?Client $client, RepairOrder $repairOrder): array
    {
        $id = $form->data->vehicleId;
        if ($id === null) {
            return [null, []];
        }
        if ($client === null) {
            return [null, ['vehicleId' => 'Choose the customer first, then their vehicle.']];
        }
        if ($id === RepairOrderData::NEW) {
            $errors = self::prefixed('new_vehicle.', FieldErrors::from($this->validator->validate($form->newVehicle)));
            if ($form->newVehicle->manufacturer === null && $form->newVehicle->model === null && $form->newVehicle->licensePlate === null && $form->newVehicle->vin === null) {
                $errors['new_vehicle.model'] = 'Enter the new vehicle\'s make, model, licence plate or VIN.';
            }
            $vehicle = new Vehicle($client);
            if ($errors === []) {
                $form->newVehicle->applyTo($vehicle);
            }

            return [$vehicle, $errors];
        }

        $saved = $repairOrder->getVehicle();
        $vehicle = $saved !== null && $saved->getId() === (int) $id
            ? $saved
            : $this->entityManager->getRepository(Vehicle::class)->findOneBy(['id' => (int) $id, 'active' => true]);
        if ($vehicle === null || $vehicle->getClient() !== $client) {
            return [null, ['vehicleId' => 'Choose one of the customer\'s vehicles.']];
        }

        return [$vehicle, []];
    }

    /**
     * @param list<RepairOrderJobData> $rows
     *
     * @return array{0: list<RepairOrderJob>, 1: array<string, string>, 2: list<RepairOrderJob>} the services kept, the errors, the ones declined (QA #46)
     */
    private function jobs(RepairOrder $repairOrder, array $rows, ?AdminUser $technician): array
    {
        $existing = [];
        foreach ($repairOrder->getJobs() as $job) {
            $existing[(string) $job->getId()] = $job;
        }

        $jobs = [];
        $declined = [];
        $errors = [];
        foreach ($rows as $n => $row) {
            $rowErrors = FieldErrors::from($this->validator->validate($row));
            $service = null;
            if ($row->serviceId !== null && !isset($rowErrors['serviceId'])) {
                $service = $this->entityManager->find(ServiceItem::class, (int) $row->serviceId);
                if ($service === null) {
                    $rowErrors['serviceId'] = 'Choose a service from the list.';
                }
            }
            if (!isset($rowErrors['quantity']) && !isset($rowErrors['price']) && ($totalError = ServiceLineBuilder::lineTotalError($row->quantity, $row->price)) !== null) {
                $rowErrors['price'] = $totalError;
            }
            foreach ($rowErrors as $property => $message) {
                $errors[sprintf('jobs.%d.%s', $n, $property)] = sprintf('Service %d: %s', $n + 1, $message);
            }

            $job = $existing[(string) $row->id] ?? new RepairOrderJob($repairOrder);
            $before = $job->getId() !== null ? \App\Maxeme\Accounting\RepairOrderTaxFreezer::snapshot($job) : null;
            // MA-022: a service has no technician of its own any more; it is always the repair order's
            // Assigned Technician (set above), so the work order names them on every item.
            $jobTechnician = $technician;
            $built = $this->lineBuilder->build(
                $job->getLines(),
                $row->lines,
                static fn (ServiceLineType $type): RepairOrderJobLine => new RepairOrderJobLine($job, $type),
                sprintf('jobs.%d.lines', $n),
                sprintf('Service %d, line', $n + 1),
            );
            $errors += $built['errors'];
            if ($rowErrors !== [] || $built['errors'] !== []) {
                continue;
            }

            $job->setService($service)->setName((string) $row->name)->setPrice((string) Money::rounded($row->price))
                ->setQuantity(\App\Maxeme\Accounting\Quantity::normalize($row->quantity))
                ->setTechnician($jobTechnician)
                // Ticket 12547 (2): the page has no per-service Work status any more, so a service keeps
                // the one it has (a new one Not started); completing the repair order marks it Done.
                ->setWorkStatus(WorkStatus::tryFrom((string) $row->workStatus) ?? $job->getWorkStatus());
            $job->replaceLines($built['lines']);
            // Taxability is frozen when a service or line is added (or pointed elsewhere), not read live.
            $this->taxFreezer->freeze($job, $before);
            if ($row->declined) {
                $declined[] = $job;
                continue;
            }
            $jobs[] = $job;
        }

        return [$jobs, $errors, $declined];
    }

    /**
     * @param list<DocumentChargeData> $rows
     *
     * @return array{0: list<RepairOrderCharge>, 1: array<string, string>}
     */
    private function charges(RepairOrder $repairOrder, array $rows): array
    {
        $existing = [];
        foreach ($repairOrder->getCharges() as $charge) {
            $existing[(string) $charge->getId()] = $charge;
        }

        $charges = [];
        $errors = [];
        foreach ($rows as $n => $row) {
            $rowErrors = FieldErrors::from($this->validator->validate($row));
            foreach ($rowErrors as $property => $message) {
                $errors[sprintf('charges.%d.%s', $n, $property)] = sprintf('Fee / discount %d: %s', $n + 1, $message);
            }
            $kind = $row->getKind();
            if ($rowErrors !== [] || $kind === null) {
                continue;
            }

            $charge = $existing[(string) $row->id] ?? new RepairOrderCharge($repairOrder, $kind);
            $charges[] = $charge->setKind($kind)->setLabel((string) $row->label)->setAmount((string) Money::rounded($row->amount));
        }

        return [$charges, $errors];
    }

    /**
     * Appointments need the vehicle, belong to the repair order's customer, and only upcoming ones
     * change; past ones are not posted.
     *
     * @param list<RepairOrderAppointmentData> $rows
     *
     * @return array<string, string>
     */
    private function checkAppointments(RepairOrder $repairOrder, array $rows, ?Client $client, ?Vehicle $vehicle): array
    {
        $errors = [];
        foreach ($repairOrder->getAppointments() as $appointment) {
            if ($appointment->getClient() !== $client) {
                $errors['clientId'] = 'This repair order has appointments for its customer; delete them before changing the customer.';
                break;
            }
        }

        foreach ($rows as $n => $row) {
            foreach (FieldErrors::from($this->validator->validate($row)) as $property => $message) {
                $errors[sprintf('appointments.%d.%s', $n, $property)] = sprintf('Appointment %d: %s', $n + 1, $message);
            }
            if ($row->id !== null && $this->appointment($repairOrder, $row)?->isPast() !== false) {
                $errors[sprintf('appointments.%d.start', $n)] = sprintf('Appointment %d: a past appointment cannot be changed.', $n + 1);
            }
            if ($vehicle === null) {
                $errors[sprintf('appointments.%d.start', $n)] = sprintf('Appointment %d: choose the vehicle before booking an appointment.', $n + 1);
            }
        }

        return $errors + $this->checkAppointmentTimes($repairOrder, $rows);
    }

    /**
     * QA #18: a typo such as 2015-01-06 booked an appointment that could then never be changed or
     * deleted (past ones are read-only), a promised time before the start was taken, and the same
     * slot could be booked ten times. A new or moved appointment may not start in the past, the
     * promised time may not be before the start, and the repair order may not have two appointments
     * starting at the same time. One already under way keeps its start and saves as it is.
     *
     * @param list<RepairOrderAppointmentData> $rows
     *
     * @return array<string, string>
     */
    private function checkAppointmentTimes(RepairOrder $repairOrder, array $rows): array
    {
        $errors = [];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $starts = [];
        $posted = [];
        foreach ($rows as $row) {
            if ($row->id !== null) {
                $posted[$row->id] = true;
            }
        }
        // The repair order's other appointments (not on the page, or not changed by it) take their slot.
        foreach ($repairOrder->getAppointments() as $appointment) {
            if (!isset($posted[(string) $appointment->getId()]) && $appointment->getStatus() !== AppointmentStatus::Cancelled) {
                $starts[$appointment->getStartTime()->getTimestamp()] = true;
            }
        }
        foreach ($rows as $n => $row) {
            if ($row->start === null || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $row->start) !== 1) {
                continue;
            }
            $key = sprintf('appointments.%d.start', $n);
            $start = $this->schedule->toUtc($row->start);
            $existing = $row->id !== null ? $this->appointment($repairOrder, $row) : null;
            $moved = $existing === null || $existing->getStartTime()->getTimestamp() !== $start->getTimestamp();
            if ($moved && $start < $now->modify('-15 minutes')) {
                $errors[$key] = sprintf('Appointment %d: %s is in the past. Check the date (a past appointment cannot be changed or deleted afterwards).', $n + 1, $this->schedule->toLocal($start)->format('m/d/Y g:i A'));
            } elseif (isset($starts[$start->getTimestamp()])) {
                $errors[$key] = sprintf('Appointment %d: this repair order already has an appointment at %s.', $n + 1, $this->schedule->toLocal($start)->format('m/d/Y g:i A'));
            }
            $starts[$start->getTimestamp()] = true;
            if ($row->promised !== null && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $row->promised) === 1
                && $this->schedule->toUtc($row->promised) < $start) {
                $errors[sprintf('appointments.%d.promised', $n)] = sprintf('Appointment %d: the promised time is before the appointment starts.', $n + 1);
            }
        }

        return $errors;
    }

    /** @param list<RepairOrderAppointmentData> $rows already checked */
    private function applyAppointments(RepairOrder $repairOrder, array $rows, ?Vehicle $vehicle): void
    {
        if ($vehicle === null) {
            return;
        }
        // The repair order's upcoming appointments follow it to another of the customer's vehicles.
        foreach ($repairOrder->getAppointments() as $appointment) {
            if (!$appointment->isPast() && $appointment->getVehicle() !== $vehicle) {
                $appointment->changeVehicle($vehicle);
            }
        }

        $this->savedAppointments = [];
        foreach ($rows as $row) {
            $start = $this->schedule->toUtc((string) $row->start);
            $appointment = $row->id !== null ? $this->appointment($repairOrder, $row) : null;
            $seconds = $row->duration !== null
                ? (int) round((float) $row->duration * 3600)
                : ($appointment !== null ? $appointment->getEndTime()->getTimestamp() - $appointment->getStartTime()->getTimestamp() : (int) (self::APPOINTMENT_HOURS * 3600));
            $end = $start->add(new \DateInterval(sprintf('PT%dS', $seconds)));
            // Backstop for the front gate (InputGateSubscriber), which a non-HTTP write never passes: a derived end outside the range is never stored.
            DateBounds::tight()->assertWithin($end, 'appointment end');
            $moved = true;
            if ($appointment === null) {
                $appointment = new Appointment($vehicle->getClient(), $vehicle, $start, $end);
                $appointment->attachTo($repairOrder);
                $this->entityManager->persist($appointment);
            } else {
                $moved = $appointment->getStartTime() != $start || $appointment->getEndTime() != $end;
                $appointment->reschedule($start, $end);
            }
            $appointment->setPromisedAt($row->promised !== null ? $this->schedule->toUtc($row->promised) : null);
            if ($moved) {
                $this->savedAppointments[] = $appointment;
            }
        }
    }

    /** @var list<Appointment> the appointments the last save added or rescheduled (QA 675: checked for overlaps) */
    private array $savedAppointments = [];

    /** @return list<Appointment> */
    public function savedAppointments(): array
    {
        return $this->savedAppointments;
    }

    private function appointment(RepairOrder $repairOrder, RepairOrderAppointmentData $row): ?Appointment
    {
        foreach ($repairOrder->getAppointments() as $appointment) {
            if ((string) $appointment->getId() === $row->id) {
                return $appointment;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $errors
     *
     * @return array<string, string>
     */
    private static function prefixed(string $prefix, array $errors): array
    {
        $keyed = [];
        foreach ($errors as $property => $message) {
            $keyed[$prefix . $property] = $message;
        }

        return $keyed;
    }
}
