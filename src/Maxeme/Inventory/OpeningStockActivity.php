<?php

declare(strict_types=1);

namespace App\Maxeme\Inventory;

use App\Contract\Inventory\ProductActivityProviderInterface;
use App\Entity\AuditLog;
use App\Entity\ProductCore;
use App\Entity\ProductInventory;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Repository\BundleStatusRepository;
use App\Service\QuantityScale;
use Doctrine\ORM\EntityManagerInterface;

/**
 * QA 683: a product made with stock (Add Product, Main inventory 1) showed On hand 1 and "No recent
 * activity": the first quantity of every part had no trail. Each warehouse's stock row made with a
 * quantity is listed as "Opening stock", who set it and when, read off the Activity Log entry that
 * recorded the row being made.
 */
final class OpeningStockActivity implements ProductActivityProviderInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ScheduleSettings $schedule,
    ) {
    }

    public function getType(): string
    {
        return 'movement';
    }

    public function getSource(): string
    {
        return BundleStatusRepository::CORE_SOURCE;
    }

    public function activityFor(ProductCore $product, int $limit): array
    {
        $stock = $this->entityManager->getRepository(ProductInventory::class)->findBy(['product' => $product]);
        $byId = [];
        foreach ($stock as $row) {
            if ($row->getId() !== null) {
                $byId[$row->getId()] = $row;
            }
        }
        if ($byId === []) {
            return [];
        }

        /** @var list<AuditLog> $entries */
        $entries = $this->entityManager->getRepository(AuditLog::class)->createQueryBuilder('a')
            ->andWhere('a.entityType = :type')->setParameter('type', 'ProductInventory')
            ->andWhere('a.action = :created')->setParameter('created', 'created')
            ->andWhere('a.entityId IN (:ids)')->setParameter('ids', array_keys($byId))
            ->orderBy('a.occurredAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()->getResult();

        $rows = [];
        foreach ($entries as $entry) {
            $data = json_decode((string) $entry->getDataAfter(), true);
            $quantity = is_array($data) && is_numeric($data['quantity'] ?? null) ? QuantityScale::canonical((string) $data['quantity']) : '0';
            if (QuantityScale::compare($quantity, '0') <= 0) {
                continue;
            }
            $warehouse = $byId[$entry->getEntityId()]->getWarehouse()?->getName();
            $rows[] = [
                'date' => $this->schedule->toLocal($entry->getOccurredAt())->format('Y-m-d'),
                'label' => trim(sprintf('Opening stock%s, by %s', $warehouse !== null ? ' (' . $warehouse . ')' : '', $entry->getActorName())),
                'quantity' => '+' . (str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity),
                'url' => null,
            ];
        }

        return $rows;
    }
}
