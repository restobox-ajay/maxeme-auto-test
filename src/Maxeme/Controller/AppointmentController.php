<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Dto\AppointmentData;
use App\Maxeme\Staff\Technicians;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Enum\ClientProfileTab;
use App\Maxeme\Schedule\ScheduleCalendar;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Maxeme\Enum\AppointmentStatus;
use App\Maxeme\Enum\AppointmentType;
use App\Entity\AdminUser;
use App\Maxeme\Repository\RepairOrderRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\AppointmentService;
use App\Maxeme\Service\RecordWriter;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Schedule an appointment / Edit an appointment (legacy Appointment/form.html.twig, which the
 * client profile opened in a modal; here they are pages that return to the profile).
 */
final class AppointmentController extends AbstractMaxemeController
{
    public function __construct(
        private readonly AppointmentService $appointments,
        private readonly RecordWriter $records,
        private readonly ScheduleSettings $settings,
        private readonly RepairOrderRepository $repairOrders,
        private readonly DocumentNumbers $numbers,
        private readonly Technicians $technicians,
        private readonly ScheduleCalendar $calendar,
    ) {
    }

    #[Route('/admin/clients/{id}/appointments/new', name: 'maxeme_appointment_new', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function new(#[MapEntity] Client $client, Request $request): Response
    {
        return $this->handle($request, $client, null);
    }

    #[Route('/admin/appointments/{id}/edit', name: 'maxeme_appointment_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::APPOINTMENT_EDIT)]
    public function edit(#[MapEntity] Appointment $appointment, Request $request): Response
    {
        return $this->handle($request, $appointment->getClient(), $appointment);
    }

    private function handle(Request $request, Client $client, ?Appointment $appointment): Response
    {
        // QA 676: an inactive (deleted) client takes no new booking until reactivated.
        if ($appointment === null && !$client->isActive()) {
            $this->addFlash('error', 'This client is inactive (deleted), so no new appointment can be booked. Reactivate the client first.');

            return $this->redirectToRoute('maxeme_client_show', ['id' => $client->getId()]);
        }
        $data = $appointment !== null ? AppointmentData::fromAppointment($appointment, $this->settings) : new AppointmentData();
        // ?vehicle= picks the vehicle of a new appointment (the Service Reminder Queue's Book).
        $vehicleId = $appointment === null ? self::idParam($request->query, 'vehicle') : null;
        if ($vehicleId !== null) {
            $data->vehicleId = (string) $vehicleId;
        }
        $errors = [];

        if ($request->isMethod('POST')) {
            $data = AppointmentData::fromRequest($request);
            $errors = $this->records->validate($data);

            if ($errors === []) {
                try {
                    $user = $this->getUser();
                    if ($appointment !== null) {
                        $this->appointments->update($appointment, $data);
                        $this->addFlash('success', 'Appointment updated.');
                    } else {
                        $booked = $this->appointments->book($client, $data, $user instanceof AdminUser ? $user : null);
                        $made = $data->repairOrderId === AppointmentData::NEW_REPAIR_ORDER && $booked->getRepairOrder() !== null;
                        $this->addFlash('success', $made ? sprintf('Appointment booked. Repair order %s created.', $this->numbers->repairOrderNumber($booked->getRepairOrder())) : 'Appointment booked.');
                    }
                    // QA 675: the same car booked twice, or every bay taken, at that time; else a full slot.
                    if (($busy = $this->calendar->overlapWarning($appointment ?? $booked) ?? $this->calendar->busyWarning($appointment ?? $booked)) !== null) {
                        $this->addFlash('warning', $busy);
                    }

                    return $this->redirectToRoute('maxeme_client_show', ['id' => $client->getId(), 'tab' => ClientProfileTab::Appointments->value]);
                } catch (\DomainException $exception) {
                    $errors = ['appointment' => $exception->getMessage()];
                }
            }
        }

        // A new appointment offers the client's open repair orders (and "+ Create new"); editing, all of them.
        $repairOrders = $appointment === null ? $this->repairOrders->findOpenForClient($client) : $this->repairOrders->findRecentForClient($client);
        if ($appointment?->getRepairOrder() !== null && !in_array($appointment->getRepairOrder(), $repairOrders, true)) {
            $repairOrders[] = $appointment->getRepairOrder();
        }
        if ($appointment === null && $data->type === null) {
            $data->type = AppointmentType::Repair->value;
        }
        // No open repair order to pick: a new repair appointment makes one.
        if ($appointment === null && !$request->isMethod('POST') && $repairOrders === [] && $this->isGranted(Permission::WORK_ORDER_EDIT)) {
            $data->repairOrderId = AppointmentData::NEW_REPAIR_ORDER;
        }

        return $this->render('maxeme/schedule/form.html.twig', [
            'client' => $client,
            'appointment' => $appointment,
            'data' => $data,
            'errors' => $errors,
            'settings' => $this->settings,
            'repairOrders' => $repairOrders,
            'statuses' => AppointmentStatus::cases(),
            'types' => AppointmentType::cases(),
            'technicians' => $this->technicians->choices($appointment?->getTechnician() ?? $appointment?->getRepairOrder()?->getMasterTechnician()),
        ], new Response(status: $errors === [] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
