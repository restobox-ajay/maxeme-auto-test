<?php

declare(strict_types=1);

namespace App\Maxeme\Repository;

use App\Maxeme\Entity\DeclinedWork;
use App\Maxeme\Entity\RepairOrder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<DeclinedWork> */
final class DeclinedWorkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DeclinedWork::class);
    }

    /**
     * The repair order page's Declined work: what was declined on it, and what is still open for its
     * vehicle from earlier repair orders. Newest first.
     *
     * @return list<DeclinedWork>
     */
    public function forRepairOrder(RepairOrder $repairOrder): array
    {
        if ($repairOrder->getId() === null) {
            return [];
        }
        $qb = $this->createQueryBuilder('d')->join('d.repairOrder', 'r')
            ->where('d.repairOrder = :ro OR d.carriedTo = :ro')
            ->setParameter('ro', $repairOrder);
        if ($repairOrder->getVehicle() !== null) {
            $qb->orWhere('r.vehicle = :vehicle AND d.carriedTo IS NULL')->setParameter('vehicle', $repairOrder->getVehicle());
        }

        return $qb->orderBy('d.declinedAt', 'DESC')->addOrderBy('d.id', 'DESC')->getQuery()->getResult();
    }

    /** @return list<DeclinedWork> declined on $repairOrder and not added back to it (the quote's Declined section) */
    public function declinedOn(RepairOrder $repairOrder): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.repairOrder = :ro AND (d.carriedTo IS NULL OR d.carriedTo <> :ro)')
            ->setParameter('ro', $repairOrder)
            ->orderBy('d.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * The Declined Work follow-up list: open ones (optionally all), newest first, with their repair
     * order, customer and vehicle.
     *
     * @return list<DeclinedWork>
     */
    public function followUpList(bool $includeAddedBack = false, ?string $search = null): array
    {
        $qb = $this->createQueryBuilder('d')
            ->addSelect('r', 'c', 'v')
            ->join('d.repairOrder', 'r')
            ->leftJoin('r.client', 'c')
            ->leftJoin('r.vehicle', 'v');
        if (!$includeAddedBack) {
            $qb->andWhere('d.carriedTo IS NULL');
        }
        if ($search !== null && trim($search) !== '') {
            // QA 830: "First Last" must match. The whole text may match one field (a service called
            // "Oil change"), or every word may match some field (first name and last name apart).
            $needle = mb_strtolower(trim($search));
            $any = static function (string $parameter): string {
                $matches = array_map(static fn (string $field): string => sprintf("%s LIKE :%s ESCAPE '!'", $field, $parameter), ['LOWER(d.name)', 'LOWER(c.firstName)', 'LOWER(c.lastName)']);

                return '('.implode(' OR ', $matches).')';
            };
            $alternatives = [$any('q')];
            $qb->setParameter('q', \App\Maxeme\Listing\Like::contains($needle));
            $words = preg_split('/\s+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($words) > 1) {
                $all = [];
                foreach ($words as $index => $word) {
                    $all[] = $any('w'.$index);
                    $qb->setParameter('w'.$index, \App\Maxeme\Listing\Like::contains($word));
                }
                $alternatives[] = '('.implode(' AND ', $all).')';
            }
            $qb->andWhere(implode(' OR ', $alternatives));
        }

        return $qb->orderBy('d.declinedAt', 'DESC')->addOrderBy('d.id', 'DESC')->getQuery()->getResult();
    }
}
