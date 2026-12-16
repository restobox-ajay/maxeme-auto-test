<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\InvoicePayment;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Repository\InvoiceRepository;
use App\Maxeme\Service\InvoicePayments;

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

    /**
     * @param list<PaymentType> $methods the ticked ones; none = every method
     * @param list<PaymentType> $allMethods every method, for the per-method totals
     *
     * @return array{rows: list<array{invoice: Invoice, date: \DateTimeImmutable, amounts: array<string, string>, method: string, partial: bool}>, totals: array<string, string>, byMethod: list<array{method: PaymentType, count: int, total: string}>, noMethod: array{count: int, total: string}, unpaid: list<Invoice>}
     */
    public function run(ReportPeriod $period, array $methods, array $allMethods): array
    {
        $picked = array_map(static fn (PaymentType $method): ?int => $method->getId(), $methods);
        $rows = [];
        $totals = array_fill_keys(array_keys(self::AMOUNTS), 0);
        $byMethod = [];
        // QA 666: entries with no method (small balances written off, QA #2) are counted apart, so the
        // per-method line plus "Written off" adds up to the table's count and its Overall.
        $noMethod = ['count' => 0, 'cents' => 0];
        $add = static function (Invoice $invoice, \DateTimeImmutable $date, array $split, ?PaymentType $type, string $method, bool $partial) use (&$rows, &$totals, &$byMethod, &$noMethod, $picked): void {
            $methodId = $type?->getId();
            if ($picked !== [] && !\in_array($methodId, $picked, true)) {
                if ($methodId !== null) {
                    $byMethod[$methodId] ??= ['count' => 0, 'cents' => 0];
                    ++$byMethod[$methodId]['count'];
                    $byMethod[$methodId]['cents'] += $split['total'];
                }

                return;
            }
            if ($methodId !== null) {
                $byMethod[$methodId] ??= ['count' => 0, 'cents' => 0];
                ++$byMethod[$methodId]['count'];
                $byMethod[$methodId]['cents'] += $split['total'];
            } else {
                ++$noMethod['count'];
                $noMethod['cents'] += $split['total'];
            }
            foreach ($totals as $key => $sum) {
                $totals[$key] = $sum + $split[$key];
            }
            $rows[] = ['invoice' => $invoice, 'date' => $date, 'amounts' => array_map(Money::fromCents(...), array_intersect_key($split, self::AMOUNTS)), 'method' => $method, 'partial' => $partial];
        };

        // Every payment taken in the period, on the day it was taken.
        /** @var list<InvoicePayment> $taken */
        $taken = $this->entityManager->getRepository(InvoicePayment::class)->createQueryBuilder('p')
            ->join('p.invoice', 'i')->addSelect('i')
            ->leftJoin('p.paymentType', 't')->addSelect('t')
            ->andWhere('p.paidAt >= :from')->setParameter('from', $period->startUtc())
            ->andWhere('p.paidAt <= :to')->setParameter('to', $period->endUtc())
            ->andWhere('i.status != :cancelled')->setParameter('cancelled', InvoiceStatus::Cancelled)
            ->orderBy('p.paidAt', 'ASC')->addOrderBy('p.id', 'ASC')
            ->getQuery()->getResult();
        $paymentCount = $this->paymentCounts($taken);
        $taxShares = $this->taxShares($taken);
        foreach ($taken as $payment) {
            $invoice = $payment->getInvoice();
            $invoiceSplit = RevenueBreakdown::ofInvoice($invoice);
            $cents = Money::toCents($payment->getAmount());
            $whole = $invoice->isPaid() && ($paymentCount[$invoice->getId()] ?? 0) === 1;
            $taxes = $whole ? $invoiceSplit['taxes'] : ($taxShares[$payment->getId()] ?? 0);
            $total = $whole ? $invoiceSplit['total'] : $cents;
            // An entry with no method is a written-off small balance (QA #2).
            $add($invoice, $payment->getPaidAt(), ['subtotal' => $total - $taxes, 'taxes' => $taxes, 'total' => $total], $payment->getPaymentType(),
                $payment->getPaymentType()?->getName() ?? 'Written off', !$invoice->isPaid());
        }

        // Invoices dated in the period: paid with no payment records (imported): listed once, by
        // their date; with nothing paid at all: apart, as not paid yet.
        $unpaid = [];
        $dated = array_values(array_filter($this->invoices->datedBetween($period->startUtc(), $period->endUtc()), static fn (Invoice $invoice): bool => $invoice->getStatus() !== InvoiceStatus::Cancelled));
        $recorded = $this->payments->methodsByInvoice($dated);
        foreach ($dated as $invoice) {
            if (isset($recorded[$invoice->getId()])) {
                continue;
            }
            if (!$invoice->isPaid()) {
                $unpaid[] = $invoice;
                continue;
            }
            $add($invoice, $invoice->getDocumentDate(), RevenueBreakdown::ofInvoice($invoice), $invoice->getPaymentType(), (string) $invoice->getPaymentType()?->getName(), false);
        }

        usort($rows, static fn (array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['invoice']->getId() <=> $b['invoice']->getId());
        usort($unpaid, static fn (Invoice $a, Invoice $b): int => $a->getDocumentDate() <=> $b->getDocumentDate() ?: $a->getId() <=> $b->getId());

        $perMethod = [];
        foreach ($allMethods as $method) {
            if (isset($byMethod[$method->getId()])) {
                $perMethod[] = ['method' => $method, 'count' => $byMethod[$method->getId()]['count'], 'total' => Money::fromCents($byMethod[$method->getId()]['cents'])];
            }
        }

        return [
            'rows' => $rows,
            'totals' => array_map(Money::fromCents(...), $totals),
            'byMethod' => $perMethod,
            'noMethod' => ['count' => $noMethod['count'], 'total' => Money::fromCents($noMethod['cents'])],
            // Nothing paid yet: only shown when no method is picked (they have none yet).
            'unpaid' => $picked === [] ? $unpaid : [],
        ];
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
