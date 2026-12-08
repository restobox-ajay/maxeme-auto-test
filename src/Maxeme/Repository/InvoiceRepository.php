<?php

declare(strict_types=1);

namespace App\Maxeme\Repository;

use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Listing\ListPage;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Listing\SearchTerm;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Invoice>
 */
final class InvoiceRepository extends ServiceEntityRepository
{
    /** The list's search box columns. */
    private const LIST_SEARCH_COLUMNS = ['i.clientFirstName', 'i.clientLastName', 'i.vehicleManufacturer', 'i.vehicleModel', 'i.vehicleLicense'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invoice::class);
    }

    public function findOneByKey(string $invoiceKey): ?Invoice
    {
        return $this->findOneBy(['invoiceKey' => $invoiceKey]);
    }

    /** @return list<Invoice> a repair order's invoices, newest first */
    public function findForRepairOrder(RepairOrder $repairOrder): array
    {
        return $this->findBy(['repairOrder' => $repairOrder], ['id' => 'DESC']);
    }

    /** The invoice "Go to Invoice" opens: the newest not cancelled, else the newest. */
    public function findCurrentForRepairOrder(RepairOrder $repairOrder): ?Invoice
    {
        $invoices = $this->findForRepairOrder($repairOrder);
        foreach ($invoices as $invoice) {
            if ($invoice->getStatus() !== InvoiceStatus::Cancelled) {
                return $invoice;
            }
        }

        return $invoices[0] ?? null;
    }

    public function findOneByAppointment(Appointment $appointment): ?Invoice
    {
        return $this->findOneBy(['appointment' => $appointment]);
    }

    /** Invoices list sort key => column (first = default sort). */
    public const LIST_SORTS = [
        'id' => 'i.id',
        'createdOn' => 'i.createdOn',
        // As the columns read (mockup: first + last name (preferred); year, make and model), case-insensitive.
        'client' => "LOWER(TRIM(CONCAT(COALESCE(i.clientFirstName, ''), ' ', COALESCE(i.clientLastName, ''), ' ', COALESCE(i.clientPreferredName, ''))))",
        'vehicle' => "LOWER(TRIM(CONCAT(COALESCE(i.vehicleYear, ''), ' ', COALESCE(i.vehicleManufacturer, ''), ' ', COALESCE(i.vehicleModel, ''))))",
        'status' => 'i.status',
        'totalPrice' => 'i.totalPrice + 0', // + 0: a few totals are stored as text, which SQLite sorts after every number
    ];

    /** The sidebar Invoice # box: the invoice number as shown, leading zeros and "#" optional. */
    public function findOneByNumber(SearchTerm $find): ?Invoice
    {
        // A number typed in (Change Invoice #) first, as it is printed.
        if (trim($find->text) !== '') {
            $custom = $this->createQueryBuilder('i')
                ->andWhere('LOWER(i.customNumber) = :number')->setParameter('number', mb_strtolower(trim($find->text)))
                ->setMaxResults(1)->getQuery()->getOneOrNullResult();
            if ($custom instanceof Invoice) {
                return $custom;
            }
        }
        $number = $find->invoiceNumber();

        return $number !== null ? $this->find($number) : null;
    }

    /**
     * @return ListPage<Invoice> invoices whose number starts with the sidebar Invoice # box's digits
     *                           (all of them when it is empty), and the grid's search box
     */
    public function findPage(SearchTerm $find, ListQuery $list): ListPage
    {
        return ListPage::paginate($this->listQuery($find), $list, self::LIST_SORTS, self::LIST_SEARCH_COLUMNS, [], self::searchByNumber(...));
    }

    /** How many invoices the Invoices list's current view holds (no page), for its CSV's activity entry. */
    public function countAllInView(SearchTerm $find, ListQuery $list): int
    {
        return (int) $this->allInView($find, $list)->select('COUNT(i.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
    }

    /**
     * Every invoice of the Invoices list's current view (no page), for its CSV, one at a time: the
     * whole table (15 000+ imported invoices) hydrated at once ran past PHP's memory limit, so the
     * entity manager lets go of each batch once it has been written.
     *
     * @return iterable<Invoice>
     */
    public function iterateAllInView(SearchTerm $find, ListQuery $list, int $batchSize = 200): iterable
    {
        $em = $this->getEntityManager();
        $query = $this->allInView($find, $list)->getQuery();
        $i = 0;
        foreach ($query->toIterable() as $invoice) {
            yield $invoice;
            if (++$i % $batchSize === 0) {
                $em->clear();
            }
        }
        $em->clear();
    }

    /** The Invoices list's current view (search boxes and sort), not paged: what its CSV holds. */
    private function allInView(SearchTerm $find, ListQuery $list): QueryBuilder
    {
        return ListPage::filter($this->listQuery($find), $list, self::LIST_SORTS, self::LIST_SEARCH_COLUMNS, [], self::searchByNumber(...));
    }

    /**
     * The list's search box also finds an invoice by its number as shown ("INV-015842", "15842",
     * "#15842") or by its custom number, as the mockup's search does.
     */
    private static function searchByNumber(QueryBuilder $query, string $text): string
    {
        $or = ['LOWER(i.customNumber) LIKE :list_search ESCAPE \'!\''];
        $number = SearchTerm::of($text)->invoiceNumber();
        if ($number !== null) {
            $query->setParameter('list_search_number', $number);
            $or[] = 'i.id = :list_search_number';
        }

        return '(' . implode(' OR ', $or) . ')';
    }

    private function listQuery(SearchTerm $find): QueryBuilder
    {
        $query = $this->createQueryBuilder('i');
        if (!$find->isEmpty()) {
            $number = $find->invoiceNumber();
            $query->andWhere('i.id LIKE :number')->setParameter('number', $number !== null ? $number . '%' : '-');
        }

        return $query;
    }

    /**
     * Invoice keys of the given appointments, for their Invoice / Work Order links.
     *
     * @param list<Appointment> $appointments
     *
     * @return array<int, string> appointment id => invoice key
     */
    public function keysByAppointment(array $appointments): array
    {
        if ($appointments === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('i')
            ->select('IDENTITY(i.appointment) AS appointment', 'i.invoiceKey AS invoiceKey')
            ->andWhere('i.appointment IN (:appointments)')
            ->setParameter('appointments', $appointments)
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'invoiceKey', 'appointment');
    }

    /**
     * The Summary Report's invoices: dated (lastModified) within [$from, $to] (UTC), with their
     * part lines for the material cost, in id order as the legacy report listed them.
     *
     * @return list<Invoice>
     */
    public function datedBetween(\DateTimeImmutable $from, \DateTimeImmutable $to, ?PaymentType $method = null): array
    {
        $query = $this->createQueryBuilder('i')
            ->addSelect('p', 't')
            ->leftJoin('i.partLines', 'p')
            ->leftJoin('i.paymentType', 't')
            ->andWhere('i.lastModified >= :from AND i.lastModified <= :to')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('i.id', 'ASC');

        if ($method !== null) {
            $query->andWhere('i.paymentType = :method')->setParameter('method', $method);
        }

        return $query->getQuery()->getResult();
    }
}
