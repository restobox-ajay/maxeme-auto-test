<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Entity\AdminUser;
use App\Maxeme\Audit\ActivityLog;
use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Listing\CsvExport;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Dto\RepairOrderAppointmentData;
use App\Maxeme\Dto\RepairOrderForm;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\ClientAddress;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\ServiceLine;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\DocumentChargeKind;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\ServiceLineType;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Repository\ClientRepository;
use App\Maxeme\Repository\RepairOrderRepository;
use App\Maxeme\Repository\ServiceItemRepository;
use App\Maxeme\Staff\Technicians;
use App\Maxeme\Validation\ContactFormat;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Maxeme\Enum\WorkStatus;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\AppointmentService;
use App\Maxeme\Service\RepairOrderWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use App\Maxeme\Concurrency\StaleVersionException;
use App\Maxeme\Concurrency\VersionGuard;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Schedule › Repair Order: the list, and the repair order page (new / edit), which saves its own
 * fields, services with their lines, custom fees and discounts, and upcoming appointments in one
 * go. Notes are RepairOrderNoteController's; an appointment's Check-in and Delete are here.
 */
#[Route('/admin/repair-orders', name: 'maxeme_repair_order_')]
final class RepairOrderController extends AbstractMaxemeController
{
    /** How many of its latest Activity Log rows the page shows; the Logs button has them all. */
    /** The History box shows this many at first; Show all opens the rest (Asana 1221190185019823). */
    private const HISTORY_ROWS = 15;
    /** The most the box loads; an RO with more sends the reader to its Logs. */
    private const HISTORY_MAX = 500;

    public function __construct(
        private readonly RepairOrderRepository $repairOrders,
        private readonly RepairOrderWriter $writer,
        private readonly EntityManagerInterface $entityManager,
        private readonly DocumentNumbers $numbers,
        private readonly Technicians $technicians,
        private readonly RepairOrderInvoicing $invoicing,
        private readonly ActivityLog $activityLog,
        private readonly ScheduleSettings $schedule,
        private readonly \App\Maxeme\Repository\DeclinedWorkRepository $declinedWork,
        private readonly \App\Maxeme\Document\DocumentNumberEditor $numberEditor,
        private readonly \App\Maxeme\Audit\HistorySentence $historySentence,
        private readonly \App\Maxeme\Schedule\ScheduleCalendar $calendar,
        private readonly \App\Maxeme\Inventory\RepairOrderPartShortfall $partShortfall,
        private readonly VersionGuard $versions,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[RequiresPermission(Permission::WORK_ORDER_VIEW)]
    public function index(Request $request): Response
    {
        return $this->render('maxeme/repair_order/index.html.twig', [
            'page' => $this->repairOrders->findPage(ListQuery::fromRequest($request, array_keys(RepairOrderRepository::SORTS), 'desc')),
            'statuses' => RepairOrderStatus::cases(),
            'appointmentStatuses' => AppointmentStatus::cases(),
        ]);
    }

    /** Repair Orders › Export CSV: every repair order of the current view (search boxes, status, sort), not just the page. */
    #[Route('/export.csv', name: 'export', methods: ['GET'])]
    #[RequiresPermission(Permission::WORK_ORDER_VIEW)]
    public function export(Request $request, ActivityRecorder $activity, \App\Service\AppSettings $appSettings): Response
    {
        // The shop's timezone setting (Settings), the zone every screen shows; not the fixed maxeme.timezone parameter.
        $timezone = $appSettings->timezone()->getName();
        $list = ListQuery::fromRequest($request, array_keys(RepairOrderRepository::SORTS), 'desc');
        $repairOrders = $this->repairOrders->findAllInView($list);
        $filename = CsvExport::datedFilename('repair-orders', $timezone);
        $activity->exported('work-order', 'RepairOrder', $filename, count($repairOrders), $list->describe());
        $numbers = $this->numbers;

        return CsvExport::response($filename, ['RO #', 'Date', 'Customer', 'Vehicle', 'Licence Plate', 'Repair Name', 'Status', 'Total'], (static function () use ($repairOrders, $numbers, $timezone): \Generator {
            foreach ($repairOrders as $repairOrder) {
                yield [
                    $numbers->repairOrderNumber($repairOrder),
                    $repairOrder->getCreatedOn()->setTimezone(new \DateTimeZone($timezone))->format('m/d/Y'),
                    $repairOrder->getClient()?->getFullName(),
                    $repairOrder->getVehicle()?->getFullName(),
                    $repairOrder->getVehicle()?->getLicensePlate(),
                    $repairOrder->getName(),
                    $repairOrder->getStatus()->label(),
                    $repairOrder->getTotal(),
                ];
            }
        })());
    }

    /**
     * A new repair order; ?id= starts it for that client (Choose a client links so), ?vehicle= with that
     * vehicle, ?appointment= from that appointment (its client, vehicle and note; the appointment becomes
     * this repair order's when it is saved, audit fix 34181b0). An appointment that already has one opens it.
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function new(Request $request): Response
    {
        $user = $this->getUser();
        $appointmentId = self::idParam($request->query, 'appointment');
        $appointment = $appointmentId !== null ? $this->entityManager->find(Appointment::class, $appointmentId) : null;
        if ($appointment?->getRepairOrder() !== null) {
            return $this->redirectToRoute('maxeme_repair_order_edit', ['id' => $appointment->getRepairOrder()->getId()]);
        }
        // MA-056: a Bodywork, Buying/selling or Other appointment can start one too (the calendar's Repair Order button).
        if ($appointment !== null) {
            $repairOrder = $this->writer->start($user instanceof AdminUser ? $user : null, $appointment->getClient(), $appointment->getVehicle());
            if (!$request->isMethod('POST')) {
                $repairOrder->setName($appointment->getNote() !== null ? mb_substr($appointment->getNote(), 0, 255) : null);
            }

            return $this->form($repairOrder, $request, 'New Repair Order', $appointment);
        }
        $clientId = self::idParam($request->query, 'id');
        $client = $clientId !== null ? $this->entityManager->getRepository(Client::class)->findOneBy(['id' => $clientId, 'active' => true]) : null;
        // ?vehicle= also picks one of the client's vehicles (the Service Reminder Queue's Book).
        $vehicleId = self::idParam($request->query, 'vehicle');
        $vehicle = $vehicleId !== null ? $this->entityManager->find(Vehicle::class, $vehicleId) : null;

        return $this->form($this->writer->start($user instanceof AdminUser ? $user : null, $client, $vehicle), $request, 'New Repair Order');
    }

    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function edit(int $id, Request $request): Response
    {
        $repairOrder = $this->repairOrders->findForEdit($id) ?? throw new NotFoundHttpException('No such repair order.');

        return $this->form($repairOrder, $request, sprintf('Repair Order %s', $this->numbers->repairOrderNumber($repairOrder)));
    }

    /** The Customer box: active clients by name, preferred name or phone, with their vehicles and notes. */
    #[Route('/clients', name: 'clients', methods: ['GET'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function clients(Request $request, ClientRepository $clients): JsonResponse
    {
        return $this->json(array_map(
            fn (Client $client): array => [
                'value' => $client->getId(),
                'label' => $client->getFullName(),
                'category' => null,
                'price' => null,
                // A list, not the phone1..phone4 keys: keyed, it reaches the page as a JSON object and the
                // picker failed. Each already labelled "Phone 3: …", the first two filled in (Asana 1221190185019819).
                'phones' => array_map(static fn (int $n, string $phone): string => sprintf('Phone %d: %s', $n, ContactFormat::phone($phone)), array_keys($client->getShownPhones()), array_values($client->getShownPhones())),
                'email' => $client->getEmail(),
                'vehicles' => array_map(self::vehicleOption(...), array_values($client->getVehicles()->toArray())),
                'addresses' => array_map(self::addressOption(...), array_values($client->getAddresses()->toArray())),
                // MA-027: the customer's notes (tire storage …), as the page shows them.
                'notesHtml' => $this->renderView('maxeme/repair_order/_client_notes.html.twig', ['client' => $client]),
            ],
            $clients->suggest(trim((string) $request->query->get('q', ''))),
        ));
    }

    /** The Add Service box: active services, each with its default price, category and lines to pre-load. */
    #[Route('/services', name: 'services', methods: ['GET'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function services(Request $request, ServiceItemRepository $services): JsonResponse
    {
        return $this->json(array_map(
            static fn (ServiceItem $service): array => [
                'value' => $service->getId(),
                'label' => $service->getName(),
                'category' => $service->getCategory()?->getPath(),
                'price' => $service->getPrice(),
                'lines' => array_map(static fn (ServiceLine $line): array => [
                    'type' => $line->getType()->value,
                    'itemId' => $line->getItemId(),
                    'itemLabel' => $line->getType()->hasItem() ? $line->getItemLabel() : '',
                    'quantity' => $line->getQuantity(),
                    'unitPrice' => $line->getUnitPrice(),
                    'chargeThrough' => $line->isChargeThrough(),
                ], $service->getLines()),
            ],
            $services->searchWithLines(trim((string) $request->query->get('q', ''))),
        ));
    }

    /** QA #35: a paid, locked repair order's car is picked up (it stays Invoiced). */
    #[Route('/{id}/picked-up', name: 'picked_up', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function pickedUp(#[MapEntity] RepairOrder $repairOrder, EntityManagerInterface $entityManager): JsonResponse
    {
        try {
            // The history says "Marked picked up" (HistorySentence::pickedUp).
            if ($repairOrder->markPickedUp()) {
                $entityManager->flush();
            }
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['message' => 'Marked picked up.']);
    }

    #[Route('/{id}/appointments/{appointmentId}/check-in', name: 'appointment_check_in', requirements: ['id' => '\d+', 'appointmentId' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)] // spec §17: booking/check-in is the Appointment area
    public function checkIn(#[MapEntity] RepairOrder $repairOrder, int $appointmentId): JsonResponse
    {
        try {
            $this->writer->checkIn($this->appointmentOf($repairOrder, $appointmentId));
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['message' => 'Checked in.']);
    }

    #[Route('/{id}/appointments/{appointmentId}/delete', name: 'appointment_delete', requirements: ['id' => '\d+', 'appointmentId' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)] // spec §17: booking/check-in is the Appointment area
    public function deleteAppointment(#[MapEntity] RepairOrder $repairOrder, int $appointmentId, AppointmentService $appointments): JsonResponse
    {
        $appointment = $this->appointmentOf($repairOrder, $appointmentId);
        if ($appointment->isPast()) {
            return $this->json(['message' => 'A past appointment cannot be deleted.'], Response::HTTP_CONFLICT);
        }
        try {
            $appointments->delete($appointment, keepRepairOrder: true);
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['message' => 'Appointment deleted.']);
    }

    /**
     * The History box's rows, newest first: every change but the saves that changed nothing a reader
     * sees ("Saved service … (no change)"), which stay in the full Logs (Asana 1221190185019823).
     *
     * @return list<\App\Entity\AuditLog>
     */
    private function history(RepairOrder $repairOrder): array
    {
        return array_values(array_filter(
            $this->activityLog->latestFor($repairOrder, self::HISTORY_MAX),
            fn (\App\Entity\AuditLog $entry): bool => !str_ends_with($this->historySentence->describe($entry), '(no change)'),
        ));
    }

    private function form(RepairOrder $repairOrder, Request $request, string $title, ?Appointment $fromAppointment = null): Response
    {
        $form = RepairOrderForm::fromEntity($repairOrder);
        $errors = [];

        $confirmMove = false;
        $workOrderNumber = $repairOrder->getWorkOrderNumber() ?? '';
        if ($request->isMethod('POST')) {
            $form = RepairOrderForm::fromRequest($request);
            // QA 677 / #802 / #804: a page opened before someone else saved this repair order (another tab
            // or another person) may not save over their changes; it reloads first. The token is the
            // repair order's version: a missing or blank one is refused like a stale one (fail closed),
            // and the check, the claim and the save happen under one lock (VersionGuard), so of two
            // simultaneous saves only the first commits.
            $expectedVersion = null;
            if ($repairOrder->getId() !== null) {
                try {
                    $expectedVersion = VersionGuard::expected($request->request->get('edit_token'), $this->numbers->repairOrderNumber($repairOrder));
                } catch (StaleVersionException $exception) {
                    $errors['edit_token'] = $exception->getMessage();
                }
            }
            $wasDone = $repairOrder->getId() !== null && $repairOrder->getStatus() === RepairOrderStatus::Completed;
            $save = function () use ($repairOrder, $form, $request, &$workOrderNumber): array {
                // Work Order # (spec item 19, Asana 1221190185019821): a number typed in replaces the
                // automatic one; one already used by another work order is refused, and nothing is saved.
                // A paid (locked) RO saves nothing from this form, its number included: the work order page's
                // Change Work Order # still can.
                if ($repairOrder->getId() !== null && !$repairOrder->isLocked() && $request->request->has('work_order_number')) {
                    $workOrderNumber = trim((string) $request->request->get('work_order_number'));
                    if ($workOrderNumber !== ($repairOrder->getWorkOrderNumber() ?? '') && ($error = $this->numberEditor->changeWorkOrderNumber($repairOrder, $workOrderNumber)) !== null) {
                        return ['work_order_number' => $error];
                    }
                }

                return $this->writer->save($repairOrder, $form);
            };
            if ($errors !== []) {
                // refused above: nothing is saved
            } elseif ($expectedVersion === null) {
                $errors = $save();
            } else {
                try {
                    // Validation errors roll the claim back too, so the page's version stays valid for the corrected resubmit.
                    $errors = $this->versions->run([[$repairOrder, $expectedVersion]], $save, static fn (array $result): bool => $result === [], what: $this->numbers->repairOrderNumber($repairOrder));
                } catch (StaleVersionException $exception) {
                    $errors = ['edit_token' => $exception->getMessage()];
                }
            }
            $confirmMove = isset($errors[RepairOrderWriter::CONFIRM_MOVE]);
            unset($errors[RepairOrderWriter::CONFIRM_MOVE]);
            if ($errors === []) {
                $this->addFlash('success', sprintf('Repair order %s saved.', $this->numbers->repairOrderNumber($repairOrder)));
                // QA 675: the same car booked twice at that time is pointed out (MA-056: other cars are fine).
                foreach ($this->writer->savedAppointments() as $saved) {
                    if (($warning = $this->calendar->overlapWarning($saved)) !== null) {
                        $this->addFlash('warning', $warning);
                    }
                }
                // QA 680: more of a part than the stock has.
                if (($short = $this->partShortfall->of($repairOrder)) !== []) {
                    $this->addFlash('warning', 'Not enough in stock: ' . implode('; ', $short) . '. Order more, or change the quantity.');
                }
                // QA 669: a service saved with no price entered is free: say so, so a forgotten price is seen.
                $unpriced = array_map(static fn (\App\Maxeme\Dto\RepairOrderJobData $job): string => (string) $job->name, array_filter($form->jobs, static fn (\App\Maxeme\Dto\RepairOrderJobData $job): bool => $job->priceWasBlank && !$job->declined));
                if ($unpriced !== []) {
                    $this->addFlash('warning', sprintf('No price was entered for %s, so %s at $0.00. Enter a price if it is not free.', implode(', ', $unpriced), count($unpriced) === 1 ? 'it is charged' : 'they are charged'));
                }
                // Just Completed, with something to bill and no invoice yet: offer to issue it now (mockup 88ddf43).
                $offer = !$wasDone && $repairOrder->getStatus() === RepairOrderStatus::Completed && !$this->invoicing->hasLiveInvoice($repairOrder)
                    && ($repairOrder->getJobs() !== [] || $repairOrder->getCharges() !== []);

                return $this->redirectToRoute('maxeme_repair_order_edit', ['id' => $repairOrder->getId()] + ($offer ? ['offerInvoice' => 1] : []));
            }
        }

        $client = $this->chosenClient($repairOrder, $form);

        return $this->render('maxeme/repair_order/form.html.twig', [
            'title' => $title,
            'repairOrder' => $repairOrder,
            'form' => $form,
            'errors' => $errors,
            'workOrderNumber' => $workOrderNumber,
            // The saved version this page shows: a refused save keeps the one it was opened with.
            'editToken' => $repairOrder->getId() === null ? '' : ($request->isMethod('POST') ? (string) $request->request->get('edit_token', '') : (string) $repairOrder->getVersion()),
            'client' => $client,
            'clientVehicles' => array_map(self::vehicleOption(...), array_values($client?->getVehicles()->toArray() ?? [])),
            'appointmentRows' => $this->appointmentRows($repairOrder, $form, $request->isMethod('POST')),
            'statuses' => RepairOrderStatus::cases(),
            'lineTypes' => ServiceLineType::cases(),
            'chargeKinds' => DocumentChargeKind::cases(),
            'technicians' => $this->technicians->choices($repairOrder->getMasterTechnician()),
            'confirmMove' => $confirmMove,
            'fromAppointment' => $fromAppointment,
            'clientAddresses' => array_map(self::addressOption(...), array_values($client?->getAddresses()->toArray() ?? [])),
            'offerInvoice' => $request->query->get('offerInvoice') === '1' && $repairOrder->getId() !== null && $repairOrder->getStatus() === RepairOrderStatus::Completed
                && !$this->invoicing->hasLiveInvoice($repairOrder) && $this->isGranted(Permission::ACCOUNTING_EDIT),
            'jobTechnicians' => $this->technicians->active(),
            'workStatuses' => WorkStatus::cases(),
            'history' => $repairOrder->getId() !== null ? $this->history($repairOrder) : [],
            'historyRows' => self::HISTORY_ROWS,
            'historyMax' => self::HISTORY_MAX,
            // QA #46: declined on this one, added back to it, or still open for its vehicle.
            'declinedWork' => $this->declinedWork->forRepairOrder($repairOrder),
            'timezone' => $this->schedule->timezone(),
        ], new Response('', $errors !== [] ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** @return array{id: ?int, label: string} "1. Home — 2-2300 Simpson Rd, Richmond" */
    private static function addressOption(ClientAddress $address, int $index = 0): array
    {
        return ['id' => $address->getId(), 'label' => sprintf('%s — %s', $address->getLabel() ?: 'Pickup address', $address->getOneLine())];
    }

    /** The customer the form shows: the one picked (a refused save keeps the pick), else the saved one. */
    private function chosenClient(RepairOrder $repairOrder, RepairOrderForm $form): ?Client
    {
        $id = $form->data->clientId;
        if ($id === null || !ctype_digit($id)) {
            return $id === null ? null : $repairOrder->getClient();
        }

        $saved = $repairOrder->getClient();
        if ($saved !== null && $saved->getId() === (int) $id) {
            return $saved; // its own customer, even once deleted
        }

        return $this->entityManager->getRepository(Client::class)->findOneBy(['id' => (int) $id, 'active' => true]);
    }

    /**
     * The Appointments section: past ones shown as they were, upcoming ones editable (as posted, when a
     * save was refused), each numbered in time order.
     *
     * @return list<array{appointment: ?Appointment, data: ?RepairOrderAppointmentData}>
     */
    private function appointmentRows(RepairOrder $repairOrder, RepairOrderForm $form, bool $posted): array
    {
        $rows = [];
        $postedById = [];
        foreach ($form->appointments as $data) {
            if ($data->id !== null) {
                $postedById[$data->id] = $data;
            }
        }
        foreach ($repairOrder->getAppointments() as $appointment) {
            if ($appointment->isPast()) {
                $rows[] = ['appointment' => $appointment, 'data' => null];
                continue;
            }
            $data = $postedById[(string) $appointment->getId()] ?? null;
            if ($data === null) {
                $data = new RepairOrderAppointmentData();
                $data->id = (string) $appointment->getId();
                $data->start = $this->schedule->toLocal($appointment->getStartTime())->format('Y-m-d\TH:i');
                $data->duration = (string) (round($appointment->getDurationInHours() * 2) / 2);
                $data->promised = $appointment->getPromisedAt() !== null ? $this->schedule->toLocal($appointment->getPromisedAt())->format('Y-m-d\TH:i') : null;
            }
            $rows[] = ['appointment' => $appointment, 'data' => $data];
        }
        if ($posted) {
            foreach ($form->appointments as $data) {
                if ($data->id === null) {
                    $rows[] = ['appointment' => null, 'data' => $data];
                }
            }
        }

        return $rows;
    }

    private function appointmentOf(RepairOrder $repairOrder, int $appointmentId): Appointment
    {
        foreach ($repairOrder->getAppointments() as $appointment) {
            if ($appointment->getId() === $appointmentId) {
                return $appointment;
            }
        }

        throw new NotFoundHttpException('This appointment is not on the repair order.');
    }

    /** @return array{id: ?int, label: string, mileage: ?string} "2011 TOYOTA CAMRY · 008NLT" */
    private static function vehicleOption(Vehicle $vehicle): array
    {
        $plate = $vehicle->getLicensePlate();

        return ['id' => $vehicle->getId(), 'label' => $vehicle->getFullName() . ($plate !== null && $plate !== '' ? ' · ' . $plate : ''), 'mileage' => $vehicle->getMileage(), 'mileageUnit' => $vehicle->getMileageUnit()->value];
    }
}
