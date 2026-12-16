<?php

declare(strict_types=1);

namespace App\Maxeme\Service;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\InvoicePayment;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Enum\InvoiceStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * An invoice's payments (mockup 345c037): one or more, none above the balance due. The invoice follows
 * them: Paid once they cover its total, else Unpaid (a Cancelled one stays Cancelled), keeping the last
 * method, the total paid and, as its invoice date, when the last one was made; its repair order follows
 * the invoice (Invoiced / back, RepairOrderInvoicing::followInvoices).
 */
final class InvoicePayments
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RepairOrderInvoicing $invoicing,
    ) {
    }

    /** @return list<InvoicePayment> oldest first */
    public function of(Invoice $invoice): array
    {
        return $this->entityManager->getRepository(InvoicePayment::class)->findBy(['invoice' => $invoice], ['paidAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * What each invoice was paid with: per payment method, the amount paid with it, in the order the
     * methods were first used (one query for all of them). An invoice with no payment records (paid
     * before payments were recorded one by one) is left out; callers fall back to its own method.
     *
     * @param iterable<Invoice> $invoices
     *
     * @return array<int, list<array{type: ?PaymentType, cents: int}>> invoice id => methods
     */
    public function methodsByInvoice(iterable $invoices): array
    {
        $ids = [];
        foreach ($invoices as $invoice) {
            if ($invoice->getId() !== null) {
                $ids[] = $invoice->getId();
            }
        }
        if ($ids === []) {
            return [];
        }

        $methods = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $payments = $this->entityManager->getRepository(InvoicePayment::class)->createQueryBuilder('p')
                ->addSelect('t')->leftJoin('p.paymentType', 't')
                ->andWhere('IDENTITY(p.invoice) IN (:ids)')->setParameter('ids', $chunk)
                ->orderBy('p.paidAt', 'ASC')->addOrderBy('p.id', 'ASC')
                ->getQuery()->getResult();
            foreach ($payments as $payment) {
                $invoiceId = (int) $payment->getInvoice()->getId();
                $key = $payment->getPaymentType()?->getId() ?? 0;
                $methods[$invoiceId][$key] ??= ['type' => $payment->getPaymentType(), 'cents' => 0];
                $methods[$invoiceId][$key]['cents'] += Money::toCents($payment->getAmount());
            }
        }

        return array_map(array_values(...), $methods);
    }

    public function paidCents(Invoice $invoice): int
    {
        return array_sum(array_map(static fn (InvoicePayment $payment): int => Money::toCents($payment->getAmount()), $this->of($invoice)));
    }

    /**
     * What a printed invoice says about its payment (both prints, PrintedDocuments and the older invoice
     * print): paid (the method and amount, each method when split, any change), or what was paid so far
     * and is still due, as the Payments page counts them; cancelled says nothing.
     *
     * @return array{paid: bool, cancelled: bool, type: ?string, amount: string, change: string, paidSoFar: string, balance: string, methods: list<array{type: string, amount: string}>}
     */
    public function summary(Invoice $invoice): array
    {
        $methods = $this->methodsByInvoice([$invoice])[$invoice->getId()] ?? [];

        return [
            'paid' => $invoice->isPaid(),
            'cancelled' => $invoice->getStatus() === InvoiceStatus::Cancelled,
            'type' => $invoice->getPaymentType()?->getName(),
            'amount' => $this->paidAmount($invoice),
            'change' => $invoice->getChangeAmount(),
            'paidSoFar' => Money::fromCents($this->paidCents($invoice)),
            'balance' => Money::fromCents($this->balanceCents($invoice)),
            'methods' => array_map(static fn (array $method): array => ['type' => (string) $method['type']?->getName(), 'amount' => Money::fromCents($method['cents'])], $methods),
        ];
    }

    /**
     * The amount printed next to "Payment method" on a paid invoice: the amount handed over (it can
     * include change), or, when none was stored (older imported invoices), what its payments took,
     * else its total, since a paid invoice was paid in full.
     */
    public function paidAmount(Invoice $invoice): string
    {
        if ($invoice->getPaymentAmount() !== null && $invoice->getPaymentAmount() !== '') {
            return $invoice->getPaymentAmount();
        }
        $cents = $this->paidCents($invoice);

        return $cents > 0 ? Money::fromCents($cents) : Money::fromCents(Money::toCents($invoice->getTotalPrice()));
    }

    public function balanceCents(Invoice $invoice): int
    {
        return max(0, Money::toCents($invoice->getTotalPrice()) - $this->paidCents($invoice));
    }

    /** What was paid above the invoice's total, in cents (0 when not overpaid): possible only after the total was lowered. */
    public function overpaymentCents(Invoice $invoice): int
    {
        return max(0, $this->paidCents($invoice) - max(0, Money::toCents($invoice->getTotalPrice())));
    }

    /**
     * Task 860: lowering an invoice below what was already paid is allowed (the admin has a reason), but
     * never silently: the warning to show, or null when the payments do not exceed the total.
     */
    public function overpaymentWarning(Invoice $invoice): ?string
    {
        $over = $this->overpaymentCents($invoice);

        return $over > 0
            ? sprintf('Warning: the payments recorded ($%s) are $%s more than this invoice now totals ($%s), so it counts as Paid. Refund or adjust the payments if that is not intended.', Money::fromCents($this->paidCents($invoice)), Money::fromCents($over), Money::fromCents(Money::toCents($invoice->getTotalPrice())))
            : null;
    }

    /**
     * @param ?InvoicePayment $editing the payment being changed (its own amount is room too)
     *
     * @throws \DomainException
     */
    public function save(Invoice $invoice, ?InvoicePayment $editing, ?PaymentType $type, string $amount, \DateTimeImmutable $paidAt, ?string $note): InvoicePayment
    {
        if ($invoice->getStatus() === InvoiceStatus::Cancelled) {
            throw new \DomainException('A cancelled invoice takes no payments.');
        }
        $cents = Money::toCents($amount);
        if ($cents <= 0) {
            throw new \DomainException('Enter an amount above 0.');
        }
        if ($type === null) {
            throw new \DomainException('Choose a payment method.');
        }
        // QA #11: the form lists active methods only, so a switched-off one is refused unless the
        // payment being changed already had it.
        if (!$type->isActive() && $editing?->getPaymentType() !== $type) {
            throw new \DomainException(sprintf('%s is switched off. Choose another payment method.', $type->getName()));
        }
        $room = $this->balanceCents($invoice) + ($editing !== null ? Money::toCents($editing->getAmount()) : 0);
        if ($cents > $room) {
            throw new \DomainException(sprintf('That is more than the balance due ($%s).', Money::fromCents($room)));
        }
        if ($editing !== null) {
            $editing->change($type, Money::fromCents($cents), $paidAt, $note);
            $payment = $editing;
        } else {
            $payment = new InvoicePayment($invoice, $type, Money::fromCents($cents), $paidAt, $note);
            $this->entityManager->persist($payment);
        }
        $this->entityManager->flush();
        $this->sync($invoice);

        return $payment;
    }

    /**
     * Mark Paid: one payment of the whole balance, by $type, now. A $0 invoice (warranty, VOID,
     * no-charge) has nothing to pay, so it is closed as Paid without a payment (QA #1).
     */
    public function markPaid(Invoice $invoice, ?PaymentType $type): ?InvoicePayment
    {
        if ($this->isNoCharge($invoice)) {
            $this->sync($invoice);

            return null;
        }
        $balance = $this->balanceCents($invoice);
        if ($balance <= 0) {
            throw new \DomainException('Nothing is due on this invoice.');
        }

        return $this->save($invoice, null, $type, Money::fromCents($balance), new \DateTimeImmutable(), null);
    }

    /** The largest balance that Write off may close (QA #2: a customer paid $331.00 of $331.02). */
    public const WRITE_OFF_LIMIT_CENTS = 100;
    public const WRITE_OFF_NOTE = 'Small balance written off';

    /** Whether the balance due is small enough to write off (more than $0, at most $1.00). */
    public function canWriteOff(Invoice $invoice): bool
    {
        $balance = $this->balanceCents($invoice);

        return $invoice->getStatus() !== InvoiceStatus::Cancelled && $balance > 0 && $balance <= self::WRITE_OFF_LIMIT_CENTS;
    }

    /**
     * Write off: closes a small balance (at most $1.00) with an entry that has no payment method, so
     * the invoice is Paid while the methods' totals still show only the money actually taken.
     *
     * @throws \DomainException
     */
    public function writeOff(Invoice $invoice): InvoicePayment
    {
        if (!$this->canWriteOff($invoice)) {
            throw new \DomainException(sprintf('Only a balance of $%s or less can be written off.', Money::fromCents(self::WRITE_OFF_LIMIT_CENTS)));
        }
        $payment = new InvoicePayment($invoice, null, Money::fromCents($this->balanceCents($invoice)), new \DateTimeImmutable(), self::WRITE_OFF_NOTE);
        $this->entityManager->persist($payment);
        $this->entityManager->flush();
        $this->sync($invoice);

        return $payment;
    }

    /** A $0 (or less) invoice that is not cancelled: Paid as soon as it is issued, with no payment. */
    public function isNoCharge(Invoice $invoice): bool
    {
        return $invoice->getStatus() !== InvoiceStatus::Cancelled && Money::toCents($invoice->getTotalPrice()) <= 0;
    }

    public function delete(InvoicePayment $payment): void
    {
        $invoice = $payment->getInvoice();
        $this->entityManager->remove($payment);
        $this->entityManager->flush();
        $this->sync($invoice);
    }

    /**
     * The invoice follows its payments (and its repair order follows the invoice). $promoteOnly (an
     * issued-invoice edit, whose total can only go down): it may become Paid, never Unpaid, so an old
     * invoice paid in the old system for less than its total is not reopened by an unrelated edit.
     */
    public function sync(Invoice $invoice, bool $promoteOnly = false): void
    {
        $payments = $this->of($invoice);
        $paid = array_sum(array_map(static fn (InvoicePayment $payment): int => Money::toCents($payment->getAmount()), $payments));
        $last = $payments !== [] ? $payments[count($payments) - 1] : null;
        if ($invoice->getStatus() !== InvoiceStatus::Cancelled) {
            $total = Money::toCents($invoice->getTotalPrice());
            // Paid once the payments cover the total; a zero-total invoice (warranty, VOID, no-charge)
            // has nothing to pay, so it is Paid as it is (QA #1: it used to stay Issued for ever).
            $status = ($payments !== [] && $paid >= $total) || $total <= 0 ? InvoiceStatus::Paid : InvoiceStatus::Unpaid;
            if ($invoice->getStatus() !== $status && !($promoteOnly && $status === InvoiceStatus::Unpaid && $invoice->isPaid())) {
                $invoice->setStatus($status);
            }
        }
        if (!$promoteOnly || $payments !== []) {
            $invoice->setPaymentAmount($payments !== [] ? Money::fromCents($paid) : null);
            $invoice->setPaymentType($last?->getPaymentType());
        }
        if ($last !== null && !$promoteOnly) {
            $invoice->setLastModified($last->getPaidAt());
        }
        $this->entityManager->flush();
        if ($invoice->getRepairOrder() !== null) {
            $this->invoicing->followInvoices($invoice->getRepairOrder());
        }
    }
}
