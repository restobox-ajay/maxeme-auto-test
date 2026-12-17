<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Dto\ClientData;
use App\Maxeme\Entity\Client;
use App\Maxeme\Enum\ClientPickPurpose;
use App\Maxeme\Enum\ClientProfileTab;
use App\Maxeme\Listing\CsvExport;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Listing\SearchTerm;
use App\Maxeme\Repository\AppointmentRepository;
use App\Maxeme\Repository\ClientRepository;
use App\Maxeme\Repository\InvoiceRepository;
use App\Maxeme\Repository\RepairOrderRepository;
use App\Maxeme\Repository\VehicleRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\RecordWriter;
use App\Maxeme\Service\RecordRules;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * People › Client List, the client profile and the sidebar client search (legacy
 * ClientListController, ClientController, ClientProfileController).
 *
 * Differences from the legacy app, on purpose: the list is paged on the server (the legacy grid
 * silently stopped at 500 clients), deleting asks for confirmation, and a single search match
 * redirects to the profile rather than rendering it under the search URL.
 */
#[Route('/admin/clients', name: 'maxeme_client_')]
final class ClientController extends AbstractMaxemeController
{
    /** The Client List's columns, as the export's header row. */
    private const EXPORT_COLUMNS = ['First name', 'Last name', 'Preferred name', 'Email', 'Phone', 'Address', 'Note', 'Last updated'];

    public function __construct(
        private readonly ClientRepository $clients,
        private readonly RecordWriter $records,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    #[RequiresPermission(Permission::PEOPLE_VIEW)]
    public function index(Request $request): Response
    {
        return $this->renderList($request, SearchTerm::fromRequest($request));
    }

    /** The sidebar Customer box: one match opens the profile, otherwise the Client List of matches. */
    #[Route('/search', name: 'search', methods: ['GET'])]
    #[RequiresPermission(Permission::PEOPLE_VIEW)]
    public function search(Request $request): Response
    {
        $find = SearchTerm::fromRequest($request);
        $matches = $this->clients->findPage($find, ListQuery::fromRequest($request, array_keys(ClientRepository::SORTS)));

        if ($matches->total === 1) {
            return $this->redirectToRoute('maxeme_client_show', ['id' => $matches->items[0]->getId()]);
        }

        return $this->redirectToRoute('maxeme_client_index', [SearchTerm::PARAM => $find->text]);
    }

    /**
     * Client List › Export CSV: every client of the current view (the sidebar search, the grid's
     * search box, the column search boxes and sort), not just the page shown, in the list's columns.
     */
    #[Route('/export.csv', name: 'export', methods: ['GET'])]
    #[RequiresPermission(Permission::PEOPLE_VIEW)]
    public function export(Request $request, ActivityRecorder $activity, \App\Service\AppSettings $appSettings): Response
    {
        // The shop's timezone setting (Settings), the zone every screen shows; not the fixed maxeme.timezone parameter.
        $timezone = $appSettings->timezone()->getName();
        $find = SearchTerm::fromRequest($request);
        $list = ListQuery::fromRequest($request, array_keys(ClientRepository::SORTS));
        $clients = $this->clients->findAllInView($find, $list, $request->query->getBoolean('inactive'));
        $filename = CsvExport::datedFilename('clients', $timezone);

        $view = ($find->text !== '' ? sprintf('search "%s", ', $find->text) : '') . $list->describe();
        $activity->exported('people', 'Client', $filename, count($clients), $view);

        $shopZone = new \DateTimeZone($timezone);

        return CsvExport::response($filename, self::EXPORT_COLUMNS, (static function () use ($clients, $shopZone): \Generator {
            foreach ($clients as $client) {
                yield [
                    $client->getFirstName(),
                    $client->getLastName(),
                    $client->getPreferredName(),
                    $client->getEmail(),
                    implode(' / ', $client->getPhones()),
                    $client->getPrimaryAddress()?->getOneLine(),
                    $client->getLatestNote()?->getText(),
                    $client->getLastUpdated()->setTimezone($shopZone)->format('Y-m-d H:i:s'),
                ];
            }
        })());
    }

    #[Route('', name: 'create', methods: ['POST'])]
    #[RequiresPermission(Permission::PEOPLE_EDIT)]
    public function create(Request $request, RecordRules $rules, EntityManagerInterface $entityManager): Response
    {
        $data = ClientData::fromRequest($request);
        $data->sharedPhoneOk = $request->request->getBoolean('shared_phone_ok');
        $errors = $this->records->validate($data);
        // #936: the duplicate check and the insert run under one write lock, so two saves of the same form at once
        // cannot both pass the check and both insert.
        $connection = $entityManager->getConnection();
        $ownsTransaction = $errors === [] && !$connection->isTransactionActive();
        if ($ownsTransaction) {
            $connection->executeStatement('BEGIN IMMEDIATE');
        }
        try {
            if ($errors === [] && ($duplicate = $rules->clientDuplicate($data)) !== null) {
                $errors['email'] = $duplicate;
            }
            if ($errors === []) {
                $this->records->save($client = new Client(), $data);
            }
            if ($ownsTransaction) {
                $connection->executeStatement('COMMIT');
            }
        } catch (\Throwable $exception) {
            if ($ownsTransaction) {
                $connection->executeStatement('ROLLBACK');
            }

            throw $exception;
        }
        if ($errors !== []) {
            $this->flashErrors($errors);

            return $this->redirectBack($request, 'maxeme_client_index');
        }

        // Created from Choose a client (mockup 258fdc2): carry on to what was being made, for this client;
        // "Save and add vehicle" (mockup 8b7138d) adds a vehicle first, then carries on.
        $next = ClientPickPurpose::tryFrom((string) $request->request->get('next', ''));
        $next = $next !== null && $this->isGranted($next->permission()) ? $next : null;
        if ($request->request->get('then') === 'vehicle' && $this->isGranted(Permission::CAR_EDIT)) {
            $this->addFlash('success', sprintf('%s added. Now add their vehicle.', $client->getFullName()));

            return $this->redirectToRoute('maxeme_vehicle_new', ['client' => $client->getId()] + ($next !== null ? ['next' => $next->value] : []));
        }
        if ($next !== null) {
            $this->addFlash('success', sprintf('%s added.', $client->getFullName()));

            return $this->redirectToRoute($next->route(), ['id' => $client->getId()]);
        }

        return $this->redirectToRoute('maxeme_client_show', ['id' => $client->getId()]);
    }

    /** An inactive client's profile › Reactivate: back in the Client List and every search. */
    #[Route('/{id}/reactivate', name: 'reactivate', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::PEOPLE_EDIT)]
    public function reactivate(#[MapEntity] Client $client, EntityManagerInterface $entityManager): Response
    {
        $client->reactivate();
        $entityManager->flush();
        $this->addFlash('success', sprintf('%s is active again.', $client->getFullName()));

        return $this->redirectToRoute('maxeme_client_show', ['id' => $client->getId()]);
    }

    /** Client Profile › Appointments › Past Appointments › Export CSV (mockup a38e7a2): every row of its search and sort. */
    #[Route('/{id}/past-appointments.csv', name: 'export_past_appointments', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[RequiresPermission(Permission::PEOPLE_VIEW)]
    public function exportPastAppointments(#[MapEntity] Client $client, Request $request, AppointmentRepository $appointments, ActivityRecorder $activity, DocumentNumbers $numbers, \App\Service\AppSettings $appSettings): Response
    {
        // The shop's timezone setting (Settings), the zone every screen shows; not the fixed maxeme.timezone parameter.
        $timezone = $appSettings->timezone()->getName();
        $list = ListQuery::fromRequest($request, array_keys(AppointmentRepository::PAST_SORTS), 'desc');
        $rows = $appointments->findCompletedForClient($client, $list);
        $filename = sprintf('past-appointments-%d.csv', $client->getId());
        $activity->exported('appointment', 'Appointment', $filename, count($rows), sprintf('%s, %s', $client->getFullName(), $list->describe()));
        $zone = new \DateTimeZone($timezone);

        return CsvExport::response($filename, ['Date', 'Time', 'Vehicle', 'Duration (h)', 'Status', 'Repair Order', 'Note'], (static function () use ($rows, $zone, $numbers): \Generator {
            foreach ($rows as $appointment) {
                yield [
                    $appointment->getStartTime()->setTimezone($zone)->format('m/d/Y'),
                    $appointment->getStartTime()->setTimezone($zone)->format('g:i A'),
                    $appointment->getVehicle()?->getFullName(),
                    $appointment->getDurationInHours(),
                    $appointment->getStatus()->label(),
                    $appointment->getRepairOrder() !== null ? $numbers->repairOrderNumber($appointment->getRepairOrder()) : null,
                    $appointment->getNote(),
                ];
            }
        })());
    }

    /** Client Profile › Repair Orders › Export CSV (mockup a38e7a2): every row of its search and sort. */
    #[Route('/{id}/repair-orders.csv', name: 'export_repair_orders', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[RequiresPermission(Permission::PEOPLE_VIEW)]
    public function exportRepairOrders(#[MapEntity] Client $client, Request $request, RepairOrderRepository $repairOrders, ActivityRecorder $activity, DocumentNumbers $numbers, \App\Service\AppSettings $appSettings): Response
    {
        // The shop's timezone setting (Settings), the zone every screen shows; not the fixed maxeme.timezone parameter.
        $timezone = $appSettings->timezone()->getName();
        $list = ListQuery::fromRequest($request, array_keys(RepairOrderRepository::SORTS), 'desc');
        $rows = $repairOrders->findForClient($client, $list);
        $filename = sprintf('repair-orders-%d.csv', $client->getId());
        $activity->exported('work-order', 'RepairOrder', $filename, count($rows), sprintf('%s, %s', $client->getFullName(), $list->describe()));
        $zone = new \DateTimeZone($timezone);

        return CsvExport::response($filename, ['RO #', 'Date', 'Vehicle', 'Repair Name', 'Status', 'Total'], (static function () use ($rows, $zone, $numbers): \Generator {
            foreach ($rows as $repairOrder) {
                yield [
                    $numbers->repairOrderNumber($repairOrder),
                    $repairOrder->getCreatedOn()->setTimezone($zone)->format('m/d/Y'),
                    $repairOrder->getVehicle()?->getFullName(),
                    $repairOrder->getName(),
                    $repairOrder->getStatus()->label(),
                    $repairOrder->getTotal(),
                ];
            }
        })());
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[RequiresPermission(Permission::PEOPLE_VIEW)]
    public function show(#[MapEntity] Client $client, Request $request, VehicleRepository $vehicles, AppointmentRepository $appointments, InvoiceRepository $invoices, RepairOrderRepository $repairOrders): Response
    {
        // An inactive client's profile still opens, with a banner and Reactivate (audit fix 34181b0).
        $tab = ClientProfileTab::fromRequest($request);

        // Only the open tab's list: the tabs share the URL's sort / page parameters.
        $pending = $tab === ClientProfileTab::Appointments ? $appointments->pendingForClient($client) : [];
        $past = $tab === ClientProfileTab::Appointments ? $appointments->findCompletedPageForClient($client, ListQuery::fromRequest($request, array_keys(AppointmentRepository::PAST_SORTS), 'desc')) : null;

        return $this->render('maxeme/client/show.html.twig', [
            'client' => $client,
            'form' => ClientData::fromEntity($client),
            'tab' => $tab,
            'tabs' => ClientProfileTab::cases(),
            'vehicles' => $tab === ClientProfileTab::Vehicles ? $vehicles->findPageForClient($client, ListQuery::fromRequest($request, array_keys(VehicleRepository::SORTS)), $request->query->getBoolean('inactive')) : null,
            'inactiveVehicles' => $request->query->getBoolean('inactive'),
            'pending' => $pending,
            'past' => $past,
            'invoiceKeys' => $invoices->keysByAppointment([...$pending, ...($past?->items ?? [])]),
            'recentAppointments' => $tab === ClientProfileTab::Info ? $appointments->recentForClient($client) : null,
            'repairOrders' => $tab === ClientProfileTab::WorkOrders ? $repairOrders->findPageForClient($client, ListQuery::fromRequest($request, array_keys(RepairOrderRepository::SORTS), 'desc')) : null,
        ]);
    }

    #[Route('/{id}', name: 'update', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::PEOPLE_EDIT)]
    public function update(#[MapEntity] Client $client, Request $request, RecordRules $rules): Response
    {
        $this->denyUnlessActive($client);

        $data = ClientData::fromRequest($request);
        $data->sharedPhoneOk = $request->request->getBoolean('shared_phone_ok');
        $errors = $this->records->validate($data);
        // QA #32: a client brought over from the old app with no name at all can still be saved
        // (e.g. to add a phone) without making one up; a name is asked for once one is typed.
        if (isset($errors['firstName']) && !self::hasName($client->getFirstName(), $client->getLastName(), $client->getPreferredName())
            && !self::hasName($data->firstName, $data->lastName, $data->preferredName)) {
            unset($errors['firstName']);
        }
        if ($errors === [] && ($duplicate = $rules->clientDuplicate($data, $client)) !== null) {
            $errors['email'] = $duplicate;
        }
        if ($errors !== []) {
            $this->flashErrors($errors);
        } else {
            $this->records->save($client, $data);
            $this->addFlash('success', sprintf('%s saved.', $client->getFullName()));
        }

        return $this->redirectBack($request, 'maxeme_client_show', ['id' => $client->getId()]);
    }

    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::PEOPLE_EDIT)]
    public function delete(#[MapEntity] Client $client): JsonResponse
    {
        $this->records->delete($client);

        return $this->json(['message' => sprintf('%s deleted.', $client->getFullName())]);
    }

    private function renderList(Request $request, SearchTerm $find): Response
    {
        $inactive = $request->query->getBoolean('inactive');
        $page = $this->clients->findPage($find, ListQuery::fromRequest($request, array_keys(ClientRepository::SORTS)), $inactive);
        $this->clients->loadAddressesAndNotes($page->items);

        return $this->render('maxeme/client/index.html.twig', [
            'page' => $page,
            'find' => $find,
            'inactive' => $inactive,
        ]);
    }

    private static function hasName(?string ...$names): bool
    {
        foreach ($names as $name) {
            if (trim((string) $name) !== '') {
                return true;
            }
        }

        return false;
    }

    /** A deleted client is gone from the app, as in the legacy lists and searches. */
    private function denyUnlessActive(Client $client): void
    {
        if (!$client->isActive()) {
            throw new NotFoundHttpException('This client has been deleted.');
        }
    }
}
