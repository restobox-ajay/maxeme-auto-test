<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\InvoicePayment;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Repository\InvoiceRepository;
use App\Maxeme\Service\InvoicePayments;
use Doctrine\DBAL\Types\Types;

/**
 * Accounting › Payment Report (legacy Daily Summary; mockups c857353 … 28b649a, 8b30420): the money taken
 * in a period, "based on date of PAYMENT": one row per payment, on the day it was taken, filtered by any
 * of the ticked payment methods, each with its Subtotal (before tax, after fees and discounts), Taxes and
 * Grand Total, and the period's totals. Beside it: what each payment method took in the period with tax,
 * and the invoices issued in the period that nobody has paid anything on yet (out of the totals).
 *
 * Asana 1221190185019825: an invoice paid on two days shows each payment on its own day (it showed the
 * whole invoice on the day of its last payment), and a deposit or part payment is listed too (only fully
 * paid invoices were). A payment's Subtotal and Taxes are its share of the invoice's; one payment that
 * paid the whole invoice takes the invoice's amounts (cash rounded to the nickel does not move them).
 * An invoice paid before payments were recorded (imported) has none: it is listed once, by its date.
 */
final class PaymentReport
{
    /** The columns, in order: row key => heading (the page and the CSV share them). The breakdown is in the Service report. */
    public const AMOUNTS = [
        'subtotal' => 'Subtotal',
        'taxes' => 'Taxes',
        'total' => 'Grand Total',
    ];

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly InvoicePayments $payments,
        private readonly \Doctrine\ORM\EntityManagerInterface $entityManager,
    ) {
    }

    /** Payments / invoices read, and held as entities, at a time: memory stays flat however long the period (QA 882). */
    private const CHUNK = 200;

    /** The most "issued, nothing paid yet" invoices listed under the table (the page says how many more there are). */
    public const UNPAID_LISTED = 500;

    /**
     * QA 882: one pass over the period in chunks (no entity is kept between chunks), so "all time"
     * runs in flat memory. Only the rows from $offset on, at most $limit of them (all when null), are
     * returned, with the invoice attached; the totals and the per-method lines cover every row.
     *
     * @param list<PaymentType> $methods the ticked ones; none = every method
     * @param list<PaymentType> $allMethods every method, for the per-method totals
     *
     * @return array{rows: list<array{invoice: Invoice, date: \DateTimeImmutable, amounts: array<string, string>, method: string, partial: bool}>, count: int, totals: array<string, string>, byMethod: list<array{method: PaymentType, count: int, total: string}>, noMethod: array{count: int, total: string}, unpaid: list<Invoice>, unpaidCount: int}
     */
    public function run(ReportPeriod $period, array $methods, array $allMethods, int $offset = 0, ?int $limit = null): array
    {
        $picked = array_map(static fn (PaymentType $method): ?int => $method->getId(), $methods);
        $totals = array_fill_keys(array_keys(self::AMOUNTS), 0);
        $byMethod = [];
        // QA 666: entries with no method (small balances written off, QA #2) are counted apart, so the
        // per-method line plus "Written off" adds up to the table's count and its Overall.
        $noMethod = ['count' => 0, 'cents' => 0];
        $count = 0;
        $window = [];
        $unpaidIds = [];
        $unpaidCount = 0;

        foreach ($this->entries($period, $picked) as $entry) {
            if ($entry['unpaid']) {
                ++$unpaidCount;
                if (count($unpaidIds) < self::UNPAID_LISTED) {
                    $unpaidIds[] = $entry['invoiceId'];
                }
                continue;
            }
            $methodId = $entry['typeId'];
            if ($methodId !== null) {
                $byMethod[$methodId] ??= ['count' => 0, 'cents' => 0];
                ++$byMethod[$methodId]['count'];
                $byMethod[$methodId]['cents'] += $entry['split']['total'];
            }
            if (!$entry['included']) {
                continue;
            }
            if ($methodId === null) {
                ++$noMethod['count'];
                $noMethod['cents'] += $entry['split']['total'];
            }
            foreach ($totals as $key => $sum) {
                $totals[$key] = $sum + $entry['split'][$key];
            }
            if ($count >= $offset && ($limit === null || $count < $offset + $limit)) {
                $window[] = $entry;
            }
            ++$count;
        }

        $invoices = $this->invoicesById(array_merge(array_column($window, 'invoiceId'), $unpaidIds));
        $rows = array_map(fn (array $entry): array => $this->row($entry, $invoices[$entry['invoiceId']]), $window);
        $unpaid = array_map(static fn (int $id): Invoice => $invoices[$id], $unpaidIds);

        $perMethod = [];
        foreach ($allMethods as $method) {
            if (isset($byMethod[$method->getId()])) {
                $perMethod[] = ['method' => $method, 'count' => $byMethod[$method->getId()]['count'], 'total' => Money::fromCents($byMethod[$method->getId()]['cents'])];
            }
        }

        return [
            'rows' => $rows,
            'count' => $count,
            'totals' => array_map(Money::fromCents(...), $totals),
            'byMethod' => $perMethod,
            'noMethod' => ['count' => $noMethod['count'], 'total' => Money::fromCents($noMethod['cents'])],
            // Nothing paid yet: only shown when no method is picked (they have none yet).
            'unpaid' => $picked === [] ? $unpaid : [],
            'unpaidCount' => $picked === [] ? $unpaidCount : 0,
        ];
    }

    /**
     * Every row of the period, in order, each with its invoice attached, for the CSV: streamed, so a
     * download of any length holds one batch at a time. The invoice is only valid until the next row
     * after the batch is asked for: use it as it comes.
     *
     * @param list<PaymentType> $methods the ticked ones; none = every method
     *
     * @return \Generator<int, array{invoice: Invoice, date: \DateTimeImmutable, amounts: array<string, string>, method: string, partial: bool, cents: array<string, int>}>
     */
    public function stream(ReportPeriod $period, array $methods): \Generator
    {
        $picked = array_map(static fn (PaymentType $method): ?int => $method->getId(), $methods);
        $batch = [];
        $flush = function () use (&$batch): \Generator {
            $invoices = $this->invoicesById(array_column($batch, 'invoiceId'));
            foreach ($batch as $entry) {
                yield $this->row($entry, $invoices[$entry['invoiceId']]) + ['cents' => array_intersect_key($entry['split'], self::AMOUNTS)];
            }
            $batch = [];
            $this->entityManager->clear();
        };
        foreach ($this->entries($period, $picked) as $entry) {
            if ($entry['unpaid'] || !$entry['included']) {
                continue;
            }
            $batch[] = $entry;
            if (count($batch) >= self::CHUNK) {
                yield from $flush();
            }
        }
        yield from $flush();
    }

    /**
     * @param array{invoiceId: int, date: \DateTimeImmutable, split: array<string, int>, method: string, partial: bool} $entry
     *
     * @return array{invoice: Invoice, date: \DateTimeImmutable, amounts: array<string, string>, method: string, partial: bool}
     */
    private function row(array $entry, Invoice $invoice): array
    {
        return ['invoice' => $invoice, 'date' => $entry['date'], 'amounts' => array_map(Money::fromCents(...), array_intersect_key($entry['split'], self::AMOUNTS)), 'method' => $entry['method'], 'partial' => $entry['partial']];
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, Invoice> by id
     */
    private function invoicesById(array $ids): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach ($this->invoices->createQueryBuilder('i')->andWhere('i.id IN (:ids)')->setParameter('ids', $chunk)->getQuery()->getResult() as $invoice) {
                $found[(int) $invoice->getId()] = $invoice;
            }
        }

        return $found;
    }

    /**
     * The period's rows in date order (then invoice), as plain values holding no entity: a payment
     * is a row on the day it was taken, and an invoice dated in the period with no payment records
     * (imported) is one row by its date when paid, or an "unpaid" entry when nothing was paid at all.
     * The two sources are each read in chunks, in order, and merged.
     *
     * @param list<int|null> $picked
     *
     * @return \Generator<int, array{invoiceId: int, date: \DateTimeImmutable, split: array<string, int>, typeId: ?int, method: string, partial: bool, included: bool, unpaid: bool}>
     */
    private function entries(ReportPeriod $period, array $picked): \Generator
    {
        $payments = $this->paymentEntries($period, $picked);
        $imported = $this->importedEntries($period, $picked);
        while ($payments->valid() || $imported->valid()) {
            // Same date and invoice: the payment first.
            $takePayment = !$imported->valid() || ($payments->valid() && [$payments->current()['date'], $payments->current()['invoiceId']] <= [$imported->current()['date'], $imported->current()['invoiceId']]);
            $source = $takePayment ? $payments : $imported;
            yield $source->current();
            $source->next();
        }
    }

    /** @param list<int|null> $picked */
    private function paymentEntries(ReportPeriod $period, array $picked): \Generator
    {
        $cursor = null;
        while (true) {
            $query = $this->entityManager->getRepository(InvoicePayment::class)->createQueryBuilder('p')
                ->join('p.invoice', 'i')->addSelect('i')
                ->leftJoin('p.paymentType', 't')->addSelect('t')
                ->andWhere('p.paidAt >= :from')->setParameter('from', $period->startUtc(), Types::DATETIME_IMMUTABLE)
                ->andWhere('p.paidAt <= :to')->setParameter('to', $period->endUtc(), Types::DATETIME_IMMUTABLE)
                ->andWhere('i.status != :cancelled')->setParameter('cancelled', InvoiceStatus::Cancelled)
                ->orderBy('p.paidAt', 'ASC')->addOrderBy('i.id', 'ASC')->addOrderBy('p.id', 'ASC')
                ->setMaxResults(self::CHUNK);
            if ($cursor !== null) {
                $query->andWhere('p.paidAt > :at OR (p.paidAt = :at AND (i.id > :invoice OR (i.id = :invoice AND p.id > :payment)))')
                    ->setParameter('at', $cursor['at'], Types::DATETIME_IMMUTABLE)->setParameter('invoice', $cursor['invoice'])->setParameter('payment', $cursor['payment']);
            }
            /** @var list<InvoicePayment> $taken */
            $taken = $query->getQuery()->getResult();
            if ($taken === []) {
                return;
            }
            $paymentCount = $this->paymentCounts($taken);
            $taxShares = $this->taxShares($taken);
            $entries = [];
            foreach ($taken as $payment) {
                $invoice = $payment->getInvoice();
                $invoiceSplit = RevenueBreakdown::ofInvoice($invoice);
                $cents = Money::toCents($payment->getAmount());
                // #917: the invoice's own split stands in for a payment only while the payment IS the invoice total; an
                // issued invoice edited down below what was paid must still report the money actually taken.
                $whole = $invoice->isPaid() && ($paymentCount[$invoice->getId()] ?? 0) === 1 && $cents === $invoiceSplit['total'];
                $taxes = $whole ? $invoiceSplit['taxes'] : ($taxShares[$payment->getId()] ?? 0);
                $total = $whole ? $invoiceSplit['total'] : $cents;
                $typeId = $payment->getPaymentType()?->getId();
                // An entry with no method is a written-off small balance (QA #2).
                $entries[] = [
                    'invoiceId' => (int) $invoice->getId(),
                    'date' => $payment->getPaidAt(),
                    'split' => ['subtotal' => $total - $taxes, 'taxes' => $taxes, 'total' => $total],
                    'typeId' => $typeId,
                    'method' => $payment->getPaymentType()?->getName() ?? 'Written off',
                    'partial' => !$invoice->isPaid(),
                    'included' => $picked === [] || \in_array($typeId, $picked, true),
                    'unpaid' => false,
                ];
                $cursor = ['at' => $payment->getPaidAt(), 'invoice' => (int) $invoice->getId(), 'payment' => (int) $payment->getId()];
            }
            $last = count($taken) < self::CHUNK;
            $this->entityManager->clear();
            yield from $entries;
            if ($last) {
                return;
            }
        }
    }

    /** @param list<int|null> $picked */
    private function importedEntries(ReportPeriod $period, array $picked): \Generator
    {
        $cursor = null;
        while (true) {
            $query = $this->invoices->createQueryBuilder('i')
                ->addSelect('t')->leftJoin('i.paymentType', 't')
                ->andWhere('i.lastModified >= :from AND i.lastModified <= :to')
                ->setParameter('from', $period->startUtc(), Types::DATETIME_IMMUTABLE)->setParameter('to', $period->endUtc(), Types::DATETIME_IMMUTABLE)
                ->andWhere('i.status != :cancelled')->setParameter('cancelled', InvoiceStatus::Cancelled)
                ->andWhere('NOT EXISTS (SELECT 1 FROM '.InvoicePayment::class.' x WHERE x.invoice = i)')
                ->orderBy('i.lastModified', 'ASC')->addOrderBy('i.id', 'ASC')
                ->setMaxResults(self::CHUNK);
            if ($cursor !== null) {
                $query->andWhere('i.lastModified > :at OR (i.lastModified = :at AND i.id > :invoice)')
                    ->setParameter('at', $cursor['at'], Types::DATETIME_IMMUTABLE)->setParameter('invoice', $cursor['invoice']);
            }
            /** @var list<Invoice> $dated */
            $dated = $query->getQuery()->getResult();
            if ($dated === []) {
                return;
            }
            $entries = [];
            foreach ($dated as $invoice) {
                $cursor = ['at' => $invoice->getDocumentDate(), 'invoice' => (int) $invoice->getId()];
                $type = $invoice->getPaymentType();
                $entries[] = [
                    'invoiceId' => (int) $invoice->getId(),
                    'date' => $invoice->getDocumentDate(),
                    'split' => $invoice->isPaid() ? RevenueBreakdown::ofInvoice($invoice) : ['subtotal' => 0, 'taxes' => 0, 'total' => 0],
                    'typeId' => $type?->getId(),
                    'method' => (string) $type?->getName(),
                    'partial' => false,
                    'included' => $picked === [] || \in_array($type?->getId(), $picked, true),
                    'unpaid' => !$invoice->isPaid(),
                ];
            }
            $last = count($dated) < self::CHUNK;
            $this->entityManager->clear();
            yield from $entries;
            if ($last) {
                return;
            }
        }
    }

    /**
     * Task 872: each payment's share of its invoice's tax, as a running rounding over ALL the invoice's
     * payments in the order they were taken (the way ServiceReport shares a repair order's tax over its
     * rows): the shares of a fully paid invoice add up to the invoice's tax to the cent, where rounding
     * each payment's share on its own drifted by a cent.
     *
     * @param list<InvoicePayment> $payments
     *
     * @return array<int, int> payment id => cents of the invoice's tax
     */
    private function taxShares(array $payments): array
    {
        $invoices = [];
        foreach ($payments as $payment) {
            $invoices[(int) $payment->getInvoice()->getId()] = $payment->getInvoice();
        }
        $shares = [];
        foreach (array_chunk(array_keys($invoices), 500) as $chunk) {
            /** @var list<InvoicePayment> $all */
            $all = $this->entityManager->getRepository(InvoicePayment::class)->createQueryBuilder('p')
                ->andWhere('IDENTITY(p.invoice) IN (:ids)')->setParameter('ids', $chunk)
                ->orderBy('p.paidAt', 'ASC')->addOrderBy('p.id', 'ASC')
                ->getQuery()->getResult();
            $running = [];
            $shared = [];
            foreach ($all as $payment) {
                $invoiceId = (int) $payment->getInvoice()->getId();
                $split = RevenueBreakdown::ofInvoice($invoices[$invoiceId]);
                $running[$invoiceId] = ($running[$invoiceId] ?? 0) + Money::toCents($payment->getAmount());
                $upTo = $split['total'] > 0 ? (int) round($split['taxes'] * min($running[$invoiceId], $split['total']) / $split['total']) : 0;
                $shares[(int) $payment->getId()] = $upTo - ($shared[$invoiceId] ?? 0);
                $shared[$invoiceId] = $upTo;
            }
        }

        return $shares;
    }

    /**
     * How many payment records each of these payments' invoices has, all days counted.
     *
     * @param list<InvoicePayment> $payments
     *
     * @return array<int, int> invoice id => count
     */
    private function paymentCounts(array $payments): array
    {
        $ids = array_values(array_unique(array_map(static fn (InvoicePayment $payment): int => (int) $payment->getInvoice()->getId(), $payments)));
        $counts = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $result = $this->entityManager->getRepository(InvoicePayment::class)->createQueryBuilder('p')
                ->select('IDENTITY(p.invoice) AS invoice', 'COUNT(p.id) AS payments')
                ->andWhere('IDENTITY(p.invoice) IN (:ids)')->setParameter('ids', $chunk)
                ->groupBy('p.invoice')
                ->getQuery()->getArrayResult();
            foreach ($result as $row) {
                $counts[(int) $row['invoice']] = (int) $row['payments'];
            }
        }

        return $counts;
    }

    /**
     * The Payment method cell: the method's name, or with several, each with what it paid
     * ("Debit 100.00 + Credit Card 218.60").
     *
     * @param list<array{type: ?PaymentType, cents: int}> $methods
     */
    public static function methodLabel(array $methods): string
    {
        if (count($methods) === 1) {
            return (string) $methods[0]['type']?->getName();
        }

        // An entry with no method is a written-off small balance (QA #2).
        return implode(' + ', array_map(static fn (array $method): string => trim(sprintf('%s %s', $method['type']?->getName() ?? 'Written off', Money::fromCents($method['cents']))), $methods));
    }

    /** When the newest payment was taken, or a paid invoice is dated (for the default period: never an empty page). */
    public function latestPayment(): ?\DateTimeImmutable
    {
        $latestInvoice = $this->invoices->createQueryBuilder('i')
            ->select('MAX(i.lastModified)')
            ->andWhere('i.status = :paid')->setParameter('paid', InvoiceStatus::Paid)
            ->getQuery()->getSingleScalarResult();
        $latestPayment = $this->entityManager->getRepository(InvoicePayment::class)->createQueryBuilder('p')
            ->select('MAX(p.paidAt)')
            ->getQuery()->getSingleScalarResult();
        $latest = max((string) $latestInvoice, (string) $latestPayment);

        return $latest !== '' ? new \DateTimeImmutable($latest, new \DateTimeZone('UTC')) : null;
    }
}
