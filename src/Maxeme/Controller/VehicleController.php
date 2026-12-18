<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Listing\CsvExport;
use App\Maxeme\Dto\VehicleData;
use App\Maxeme\Entity\Client;
use App\Maxeme\Enum\ClientPickPurpose;
use App\Maxeme\Service\RecordRules;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\ServiceItem;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Enum\ClientProfileTab;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Listing\SearchTerm;
use App\Maxeme\Repository\AppointmentRepository;
use App\Maxeme\Repository\ClientRepository;
use App\Maxeme\Repository\RepairOrderRepository;
use App\Maxeme\Repository\ServiceCategoryRepository;
use App\Maxeme\Repository\VehicleRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\RecordWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * People › Vehicles: every active vehicle (and the sidebar Vehicle box's results), a vehicle's own
 * page (its stats, repair order history and notes), its add and edit pages (where it can be
 * assigned to another client), and delete (legacy VehiclesController,
 * ClientProfileController::removeClientCarAction).
 */
final class VehicleController extends AbstractMaxemeController
{
    public function __construct(
        private readonly RecordWriter $records,
        private readonly VehicleRepository $vehicles,
        private readonly EntityManagerInterface $entityManager,
        private readonly RecordRules $rules,
    ) {
    }

    /** The vehicle page: its details and stats, its repair orders (by service or service category), its notes. */
    #[Route('/admin/vehicles/{id}', name: 'maxeme_vehicle_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[RequiresPermission(Permission::CAR_VIEW)]
    public function show(#[MapEntity] Vehicle $vehicle, Request $request, RepairOrderRepository $repairOrders, ServiceCategoryRepository $categories, AppointmentRepository $appointmentRepository): Response
    {
        // QA #37: an inactive (sold or deleted) vehicle still opens, with its history and Reactivate.
        // The service filter goes by the service's name on the repair order, typed-in services
        // included, not only catalog ones (Asana 1221190185019815).
        $serviceName = trim((string) $request->query->get('service', ''));
        $serviceName = $serviceName !== '' ? $serviceName : null;
        $categoryId = self::idParam($request->query, 'category');
        $category = $categoryId !== null ? $categories->find($categoryId) : null;
        $history = $repairOrders->findHistoryForVehicle($vehicle, $serviceName, $category !== null ? $categories->idsWithin($category) : []);
        $all = $serviceName === null && $category === null ? $history : $repairOrders->findHistoryForVehicle($vehicle);

        // Every service this vehicle has had, by its name on the repair order (one entry per name,
        // whatever its case or spacing), for the Service filter.
        $usedServices = [];
        foreach ($all as $repairOrder) {
            foreach ($repairOrder->getJobs() as $job) {
                $name = trim((string) $job->getName());
                if ($name !== '') {
                    $usedServices[mb_strtolower($name)] ??= $name;
                }
            }
        }
        uasort($usedServices, static fn (string $a, string $b): int => strcasecmp($a, $b));

        // Its appointments (mockup): the pending ones first, then the rest, newest first; or by the
        // Date header (sort=start, the mockup's sortable Date).
        $appointmentSort = ListQuery::fromRequest($request, ['default', 'start']);
        $appointments = $appointmentRepository->findBy(['vehicle' => $vehicle], ['startTime' => 'DESC']);
        if ($appointmentSort->sort === 'start') {
            $sign = $appointmentSort->dir === 'desc' ? -1 : 1;
            usort($appointments, static fn ($a, $b): int => $sign * ($a->getStartTime() <=> $b->getStartTime()));
        } else {
            usort($appointments, static fn ($a, $b): int => (int) $b->getStatus()->isPending() <=> (int) $a->getStatus()->isPending() ?: $b->getStartTime() <=> $a->getStartTime());
        }

        return $this->render('maxeme/vehicle/show.html.twig', [
            'vehicle' => $vehicle,
            'appointments' => $appointments,
            'appointmentSort' => $appointmentSort,
            'history' => $history,
            'stats' => self::stats($all),
            'services' => array_values($usedServices),
            'categories' => $categories->findTree(),
            'serviceName' => $serviceName,
            'category' => $category,
        ]);
    }

    /** Add a vehicle (?client= picks its owner, as the client's Vehicles tab links). */
    #[Route('/admin/vehicles/new', name: 'maxeme_vehicle_new', methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function new(Request $request): Response
    {
        $clientId = self::idParam($request->query, 'client');
        $client = $clientId !== null ? $this->entityManager->getRepository(Client::class)->findOneBy(['id' => $clientId, 'active' => true]) : null;

        return $this->form($request, null, $client, 'Add Vehicle');
    }

    #[Route('/admin/vehicles/{id}/edit', name: 'maxeme_vehicle_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function edit(#[MapEntity] Vehicle $vehicle, Request $request): Response
    {
        return $this->form($request, $vehicle, $vehicle->getClient(), sprintf('Edit Vehicle: %s', $vehicle->getFullName()));
    }

    /** The add / edit page's client box: active clients by name or phone. */
    #[Route('/admin/vehicles/clients', name: 'maxeme_vehicle_clients', methods: ['GET'], priority: 10)]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function clients(Request $request, ClientRepository $clients): JsonResponse
    {
        return $this->json(array_map(
            static fn (Client $client): array => ['value' => $client->getId(), 'label' => $client->getFullName(), 'category' => null, 'price' => null],
            $clients->suggest(trim((string) $request->query->get('q', ''))),
        ));
    }

    #[Route('/admin/vehicles', name: 'maxeme_vehicle_index', methods: ['GET'])]
    #[RequiresPermission(Permission::CAR_VIEW)]
    public function index(Request $request): Response
    {
        $find = SearchTerm::fromRequest($request);
        $inactive = $request->query->getBoolean('inactive');

        return $this->render('maxeme/vehicle/index.html.twig', [
            'page' => $this->vehicles->findPage($find, ListQuery::fromRequest($request, array_keys(VehicleRepository::LIST_SORTS)), $inactive),
            'find' => $find,
            'inactive' => $inactive,
        ]);
    }

    /** Vehicles › Export CSV: every vehicle of the current view (search, search boxes, sort), not just the page. */
    #[Route('/admin/vehicles/export.csv', name: 'maxeme_vehicle_export', methods: ['GET'], priority: 10)]
    #[RequiresPermission(Permission::CAR_VIEW)]
    public function export(Request $request, ActivityRecorder $activity, \App\Service\AppSettings $appSettings): Response
    {
        // The shop's timezone setting (Settings), the zone every screen shows; not the fixed maxeme.timezone parameter.
        $timezone = $appSettings->timezone()->getName();
        $list = ListQuery::fromRequest($request, array_keys(VehicleRepository::LIST_SORTS));
        $vehicles = $this->vehicles->findAllInView(SearchTerm::fromRequest($request), $list, $request->query->getBoolean('inactive'));
        $filename = CsvExport::datedFilename('vehicles', $timezone);
        $activity->exported('car', 'Vehicle', $filename, count($vehicles), $list->describe());

        return CsvExport::response($filename, ['Customer', 'Year', 'Make', 'Model', 'Colour', 'Licence Plate', 'VIN', 'Mileage'], (static function () use ($vehicles): \Generator {
            foreach ($vehicles as $vehicle) {
                yield [$vehicle->getClient()->getFullName(), $vehicle->getYear(), $vehicle->getManufacturer(), $vehicle->getModel(), $vehicle->getColor(), $vehicle->getLicensePlate(), $vehicle->getVin(), $vehicle->getMileage()];
            }
        })());
    }

    /** The sidebar Vehicle box: one match opens its vehicle page, otherwise the Vehicles list of matches. */
    #[Route('/admin/vehicles/search', name: 'maxeme_vehicle_search', methods: ['GET'], priority: 10)]
    #[RequiresPermission(Permission::CAR_VIEW)]
    public function search(Request $request): RedirectResponse
    {
        $find = SearchTerm::fromRequest($request);
        $matches = $this->vehicles->findPage($find, ListQuery::fromRequest($request, array_keys(VehicleRepository::LIST_SORTS)));

        if ($matches->total === 1) {
            return $this->redirectToRoute('maxeme_vehicle_show', ['id' => $matches->items[0]->getId()]);
        }

        return $this->redirectToRoute('maxeme_vehicle_index', [SearchTerm::PARAM => $find->text]);
    }

    #[Route('/admin/clients/{id}/vehicles', name: 'maxeme_vehicle_create', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function create(#[MapEntity] Client $client, Request $request, RecordRules $rules): RedirectResponse
    {
        $data = VehicleData::fromRequest($request);
        $errors = $this->records->validate($data);
        if ($errors !== []) {
            $this->flashErrors($errors);
        } else {
            $this->flashVinAlsoOn($rules->vinAlsoOn($data->vin));
            $this->records->save($vehicle = new Vehicle($client), $data);
            $this->addFlash('success', sprintf('%s added.', $vehicle->getFullName()));
        }

        return $this->toVehiclesTab($client);
    }

    #[Route('/admin/vehicles/{id}', name: 'maxeme_vehicle_update', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function update(#[MapEntity] Vehicle $vehicle, Request $request, RecordRules $rules): RedirectResponse
    {
        $data = VehicleData::fromRequest($request);
        $errors = $this->records->validateEdit($data, $vehicle, $kept);
        if ($errors !== []) {
            $this->flashErrors($errors);
        } else {
            $this->flashVinAlsoOn($rules->vinAlsoOn($data->vin, $vehicle));
            $this->flashKeptLegacyValues($kept);
            $this->records->save($vehicle, $data);
            $this->addFlash('success', sprintf('%s saved.', $vehicle->getFullName()));
        }

        return $this->toVehiclesTab($vehicle->getClient());
    }

    /** QA #30: the car was sold (or is gone): inactive, out of the lists and searches. Never required before the new owner's record with the same VIN is saved. */
    #[Route('/admin/vehicles/{id}/sold', name: 'maxeme_vehicle_sold', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function sold(#[MapEntity] Vehicle $vehicle): JsonResponse
    {
        $this->records->delete($vehicle);

        return $this->json(['message' => sprintf('%s marked sold: it is inactive now.', $vehicle->getFullName())]);
    }

    /** QA #37: an inactive vehicle back in the lists. A VIN shared with another vehicle only adds a notice (#607 owner decision). */
    #[Route('/admin/vehicles/{id}/reactivate', name: 'maxeme_vehicle_reactivate', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function reactivate(#[MapEntity] Vehicle $vehicle): Response
    {
        if (!$vehicle->getClient()->isActive()) {
            $this->addFlash('error', sprintf('%s is inactive: reactivate the client first.', $vehicle->getClient()->getFullName()));
        } else {
            $this->flashVinAlsoOn($this->rules->vinAlsoOn($vehicle->getVin(), $vehicle));
            $vehicle->reactivate();
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('%s is active again.', $vehicle->getFullName()));
        }

        return $this->redirectToRoute('maxeme_vehicle_show', ['id' => $vehicle->getId()]);
    }

    #[Route('/admin/vehicles/{id}/delete', name: 'maxeme_vehicle_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::CAR_EDIT)]
    public function delete(#[MapEntity] Vehicle $vehicle): JsonResponse
    {
        $this->records->delete($vehicle);

        return $this->json(['message' => sprintf('%s deleted.', $vehicle->getFullName())]);
    }

    /** #607: an old value the rules refuse, left as stored: saved, but flagged so staff can fix it. */
    private function flashKeptLegacyValues(array $kept): void
    {
        if ($kept !== []) {
            $this->addFlash('warning', sprintf('Saved. Old data kept as it was, please correct it when you can: %s.', implode('; ', array_map(static fn (string $field, string $why): string => $field . ' (' . $why . ')', array_keys($kept), $kept))));
        }
    }

    private function form(Request $request, ?Vehicle $vehicle, ?Client $client, string $title): Response
    {
        $data = $vehicle !== null ? VehicleData::fromEntity($vehicle) : new VehicleData();
        $errors = [];

        if ($request->isMethod('POST')) {
            $data = VehicleData::fromRequest($request);
            $errors = $vehicle !== null ? $this->records->validateEdit($data, $vehicle, $kept) : $this->records->validate($data);
            $clientId = self::idParam($request->request, 'client_id');
            $client = $clientId !== null ? $this->entityManager->getRepository(Client::class)->findOneBy(['id' => $clientId, 'active' => true]) : null;
            if ($client === null) {
                $errors['clientId'] = 'Choose the client the vehicle belongs to.';
            }
            if ($errors === []) {
                $this->flashVinAlsoOn($this->rules->vinAlsoOn($data->vin, $vehicle));
            }
            if ($errors === [] && $client !== null) {
                if ($vehicle === null) {
                    $vehicle = new Vehicle($client);
                } elseif ($vehicle->getClient() !== $client) {
                    $vehicle->assignTo($client);
                }
                $isNew = $vehicle->getId() === null;
                $this->flashKeptLegacyValues($kept ?? []);
                $this->records->save($vehicle, $data);
                $this->addFlash('success', sprintf('%s saved.', $vehicle->getFullName() ?: 'Vehicle'));
                // The create-client flow (mockup 8b7138d): carry on to what was being made, with this client and vehicle.
                $next = $isNew ? ClientPickPurpose::tryFrom((string) $request->query->get('next', '')) : null;
                if ($next !== null && $this->isGranted($next->permission())) {
                    return $this->redirectToRoute($next->route(), ['id' => $client->getId()] + ($next === ClientPickPurpose::Reminder ? [] : ['vehicle' => $vehicle->getId()]));
                }

                return $this->redirectToRoute('maxeme_vehicle_show', ['id' => $vehicle->getId()]);
            }
        }

        return $this->render('maxeme/vehicle/form.html.twig', [
            'title' => $title,
            'vehicle' => $vehicle,
            'client' => $client,
            'data' => $data,
            'errors' => $errors,
        ], new Response('', $errors !== [] ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * @param list<RepairOrder> $repairOrders newest first (only the finished ones count)
     *
     * @return array{repairOrders: int, visits: int, spent: string, first: ?\DateTimeImmutable, last: ?\DateTimeImmutable, services: int}
     */
    private static function stats(array $repairOrders): array
    {
        // The first tile counts every repair order on the vehicle (mockup: "Repair orders"); the rest are finished work only.
        $all = count($repairOrders);
        // Finished work only (audit fix 34181b0): Completed, Picked Up or Invoiced; estimates, open and cancelled ones are not visits yet.
        $repairOrders = array_values(array_filter($repairOrders, static fn (RepairOrder $repairOrder): bool => $repairOrder->getStatus()->isWorkDone()));
        $spent = 0;
        $services = 0;
        foreach ($repairOrders as $repairOrder) {
            $spent += Money::toCents($repairOrder->getTotal());
            $services += count($repairOrder->getJobs());
        }

        return [
            'repairOrders' => $all,
            'visits' => count($repairOrders),
            'spent' => Money::fromCents($spent),
            'first' => $repairOrders !== [] ? $repairOrders[array_key_last($repairOrders)]->getCreatedOn() : null,
            'last' => $repairOrders !== [] ? $repairOrders[0]->getCreatedOn() : null,
            'services' => $services,
        ];
    }

    private function toVehiclesTab(Client $client): RedirectResponse
    {
        return $this->redirectToRoute('maxeme_client_show', ['id' => $client->getId(), 'tab' => ClientProfileTab::Vehicles->value]);
    }

    /** A shared VIN is shown, never refused (owner decision). */
    private function flashVinAlsoOn(?string $notice): void
    {
        if ($notice !== null) {
            $this->addFlash('warning', $notice);
        }
    }
}
