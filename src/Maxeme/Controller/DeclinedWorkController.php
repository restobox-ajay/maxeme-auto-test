<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Concurrency\VersionGuard;
use App\Maxeme\Entity\DeclinedWork;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Listing\CsvExport;
use App\Maxeme\Repository\DeclinedWorkRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\DeclinedWorkService;
use App\Service\AppSettings;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * QA #46: declined work. The Declined Work follow-up list (Schedule › Declined Work: open ones by
 * default, newest first, to call the customer back), and Add to this repair order on the repair
 * order page's Declined work panel.
 */
final class DeclinedWorkController extends AbstractMaxemeController
{
    public function __construct(
        private readonly DeclinedWorkRepository $declinedWork,
        private readonly DocumentNumbers $numbers,
    ) {
    }

    #[Route('/admin/declined-work', name: 'maxeme_declined_work_index', methods: ['GET'])]
    #[RequiresPermission(Permission::WORK_ORDER_VIEW)]
    public function index(Request $request): Response
    {
        $all = $request->query->get('show') === 'all';
        $search = trim((string) $request->query->get('q', ''));
        $rows = $this->declinedWork->followUpList($all, $search);

        return $this->render('maxeme/declined_work/index.html.twig', [
            'pager' => ReportController::paged($rows, $request),
            'showAll' => $all,
            'search' => $search,
        ]);
    }

    #[Route('/admin/declined-work.csv', name: 'maxeme_declined_work_export', methods: ['GET'])]
    #[RequiresPermission(Permission::WORK_ORDER_VIEW)]
    public function export(Request $request, ActivityRecorder $activity, AppSettings $appSettings): Response
    {
        $all = $request->query->get('show') === 'all';
        $search = trim((string) $request->query->get('q', ''));
        $rows = $this->declinedWork->followUpList($all, $search);
        $timezone = $appSettings->timezone();
        $filename = CsvExport::datedFilename('declined-work', $timezone->getName());
        $activity->exported('work-order', 'DeclinedWork', $filename, count($rows), $all ? 'all, including added back' : 'open only');
        $numbers = $this->numbers;

        return CsvExport::response($filename, ['Declined', 'Repair Order #', 'Customer', 'Phone', 'Vehicle', 'Service', 'Qty', 'Price per unit', 'Amount before tax', 'Added back to'], (static function () use ($rows, $numbers, $timezone): \Generator {
            foreach ($rows as $row) {
                $repairOrder = $row->getRepairOrder();
                $client = $repairOrder->getClient();
                yield [
                    $row->getDeclinedAt()->setTimezone($timezone)->format('Y-m-d'),
                    $numbers->repairOrderNumber($repairOrder),
                    $client?->getFullName(),
                    $client?->getPhone1(),
                    $repairOrder->getVehicle()?->getFullName(),
                    $row->getName(),
                    $row->getQuantity(),
                    $row->getPrice(),
                    $row->getAmount(),
                    $row->getCarriedTo() !== null ? $numbers->repairOrderNumber($row->getCarriedTo()) : '',
                ];
            }
        })());
    }

    #[Route('/admin/repair-orders/{id}/declined-work/{declinedId}/add', name: 'maxeme_declined_work_add', requirements: ['id' => '\d+', 'declinedId' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function add(#[MapEntity(id: 'id')] RepairOrder $repairOrder, #[MapEntity(id: 'declinedId')] DeclinedWork $declined, DeclinedWorkService $service, Request $request): JsonResponse
    {
        try {
            $service->addBack($declined, $repairOrder, VersionGuard::posted($request));
        } catch (\DomainException $exception) {
            return $this->json(['message' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return $this->json(['message' => sprintf('%s added to %s.', $declined->getName(), $this->numbers->repairOrderNumber($repairOrder))]);
    }
}
