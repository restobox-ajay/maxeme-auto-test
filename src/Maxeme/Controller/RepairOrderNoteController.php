<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Security\StaffRole;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Repair order › Notes: add, edit and delete (admins and technicians: work order edit). MA-063: once the
 * repair order is paid and locked its notes are too, except for a Super Admin.
 */
#[Route('/admin/repair-orders/{id}/notes', name: 'maxeme_repair_order_note_', requirements: ['id' => '\d+'])]
final class RepairOrderNoteController extends AbstractNoteController
{
    private const LOCKED = 'This repair order is paid and locked, so only a Super Admin can add or change its notes.';

    #[Route('', name: 'create', methods: ['POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function create(#[MapEntity] RepairOrder $repairOrder, Request $request): RedirectResponse
    {
        if ($this->notesLocked($repairOrder)) {
            $this->addFlash('error', self::LOCKED);

            return $this->toRepairOrder($repairOrder);
        }
        $this->addNote($repairOrder, $request);

        return $this->toRepairOrder($repairOrder);
    }

    #[Route('/update', name: 'update', methods: ['POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function update(#[MapEntity] RepairOrder $repairOrder, Request $request): RedirectResponse
    {
        if ($this->notesLocked($repairOrder)) {
            $this->addFlash('error', self::LOCKED);

            return $this->toRepairOrder($repairOrder);
        }
        $this->updateNote($repairOrder, $request);

        return $this->toRepairOrder($repairOrder);
    }

    #[Route('/{noteId}/delete', name: 'delete', requirements: ['noteId' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::WORK_ORDER_EDIT)]
    public function delete(#[MapEntity] RepairOrder $repairOrder, int $noteId): JsonResponse
    {
        if ($this->notesLocked($repairOrder)) {
            return $this->json(['message' => self::LOCKED], Response::HTTP_FORBIDDEN);
        }

        return $this->deleteNote($repairOrder, $noteId);
    }

    private function notesLocked(RepairOrder $repairOrder): bool
    {
        return $repairOrder->isLocked() && !$this->isGranted(StaffRole::SuperAdmin->value);
    }

    private function toRepairOrder(RepairOrder $repairOrder): RedirectResponse
    {
        return $this->redirectToRoute('maxeme_repair_order_edit', ['id' => $repairOrder->getId(), '_fragment' => 'notes-card']);
    }
}
