<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\InvoicePayment;
use App\Maxeme\Listing\ListQuery;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Repository\PaymentTypeRepository;
use App\Maxeme\Schedule\ScheduleSettings;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Maxeme\Service\InvoicePayments;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Maxeme\Validation\InputRule;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An invoice's payments (mockup 345c037): the Payments page (total, paid, balance due, each payment),
 * Add / Edit payment, Delete, and Mark Paid (the whole balance, from the invoice's Payment menu). The
 * invoice follows them (InvoicePayments). A payment that makes the invoice Paid while its repair order
 * is still open returns to the invoice, which asks whether to complete and lock it (mockup 84d136d).
 */
final class InvoicePaymentController extends AbstractMaxemeController
{
    public function __construct(
        private readonly InvoicePayments $payments,
        private readonly PaymentTypeRepository $paymentTypes,
        private readonly DocumentNumbers $numbers,
        private readonly ScheduleSettings $schedule,
        private readonly RepairOrderInvoicing $invoicing,
    ) {
    }

    #[Route('/admin/invoices/{invoiceKey}/payments', name: 'maxeme_invoice_payments', methods: ['GET'])]
    #[RequiresPermission(Permission::ACCOUNTING_VIEW)]
    public function index(#[MapEntity(mapping: ['invoiceKey' => 'invoiceKey'])] Invoice $invoice, Request $request): Response
    {
        // When, Method and $ sort (mockup payments.html); otherwise as InvoicePayments lists them.
        $sort = ListQuery::fromRequest($request, ['default', 'paidAt', 'method', 'amount']);
        $payments = $this->payments->of($invoice);
        if ($sort->sort !== 'default') {
            $sign = $sort->dir === 'desc' ? -1 : 1;
            usort($payments, static fn (InvoicePayment $a, InvoicePayment $b): int => $sign * match ($sort->sort) {
                'method' => strcasecmp((string) $a->getPaymentType()?->getName(), (string) $b->getPaymentType()?->getName()),
                'amount' => Money::toCents($a->getAmount()) <=> Money::toCents($b->getAmount()),
                default => $a->getPaidAt() <=> $b->getPaidAt(),
            } ?: (int) $a->getId() <=> (int) $b->getId());
        }

        return $this->render('maxeme/invoice/payments.html.twig', [
            'invoice' => $invoice,
            'payments' => $payments,
            'paymentSort' => $sort,
            'paid' => Money::fromCents($this->payments->paidCents($invoice)),
            'balance' => Money::fromCents($this->payments->balanceCents($invoice)),
        ]);
    }

    #[Route('/admin/invoices/{invoiceKey}/payments/new', name: 'maxeme_invoice_payment_new', methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::ACCOUNTING_EDIT)]
    public function new(#[MapEntity(mapping: ['invoiceKey' => 'invoiceKey'])] Invoice $invoice, Request $request): Response
    {
        return $this->form($invoice, null, $request);
    }

    #[Route('/admin/invoice-payments/{id}/edit', name: 'maxeme_invoice_payment_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[RequiresPermission(Permission::ACCOUNTING_EDIT)]
    public function edit(#[MapEntity] InvoicePayment $payment, Request $request): Response
    {
        return $this->form($payment->getInvoice(), $payment, $request);
    }

    #[Route('/admin/invoice-payments/{id}/delete', name: 'maxeme_invoice_payment_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[RequiresPermission(Permission::ACCOUNTING_EDIT)]
    public function delete(#[MapEntity] InvoicePayment $payment): JsonResponse
    {
        $message = sprintf('Payment of $%s deleted from %s. The balance goes back up.', $payment->getAmount(), $this->numbers->number($payment->getInvoice()));
        $this->payments->delete($payment);

        return $this->json(['message' => $message]);
    }

    /** Payment › Mark Paid: one payment of the whole balance, by the chosen method. */
    #[Route('/admin/invoices/{invoiceKey}/mark-paid', name: 'maxeme_invoice_mark_paid', methods: ['POST'])]
    #[RequiresPermission(Permission::ACCOUNTING_EDIT)]
    public function markPaid(#[MapEntity(mapping: ['invoiceKey' => 'invoiceKey'])] Invoice $invoice, Request $request, EntityManagerInterface $entityManager): Response
    {
        $type = $entityManager->find(PaymentType::class, $request->request->getInt('payment_type_id'));
        try {
            $this->payments->markPaid($invoice, $type instanceof PaymentType ? $type : null);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('maxeme_invoice_show', ['invoiceKey' => $invoice->getInvoiceKey()]);
        }
        $this->addFlash('success', sprintf('%s marked paid.', $this->numbers->number($invoice)));

        return $this->afterPayment($invoice, true);
    }

    /** Payment › Write off: closes a balance of $1.00 or less (QA #2), recorded with no payment method. */
    #[Route('/admin/invoices/{invoiceKey}/write-off', name: 'maxeme_invoice_write_off', methods: ['POST'])]
    #[RequiresPermission(Permission::ACCOUNTING_EDIT)]
    public function writeOff(#[MapEntity(mapping: ['invoiceKey' => 'invoiceKey'])] Invoice $invoice): Response
    {
        $balance = Money::fromCents($this->payments->balanceCents($invoice));
        try {
            $this->payments->writeOff($invoice);
        } catch (\DomainException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('maxeme_invoice_show', ['invoiceKey' => $invoice->getInvoiceKey()]);
        }
        $this->addFlash('success', sprintf('$%s written off; %s is paid.', $balance, $this->numbers->number($invoice)));

        return $this->afterPayment($invoice, true);
    }

    private function form(Invoice $invoice, ?InvoicePayment $payment, Request $request): Response
    {
        $balance = $this->payments->balanceCents($invoice);
        $room = $balance + ($payment !== null ? Money::toCents($payment->getAmount()) : 0);
        $last = $this->payments->of($invoice);
        $last = $last !== [] ? $last[count($last) - 1] : null;
        $values = [
            'amount' => $payment !== null ? $payment->getAmount() : Money::fromCents($room),
            'payment_type_id' => (string) ($payment?->getPaymentType()?->getId() ?? $last?->getPaymentType()?->getId() ?? ''),
            'paid_at' => $this->schedule->toLocal($payment?->getPaidAt() ?? new \DateTimeImmutable())->format('Y-m-d\TH:i'),
            'note' => $payment?->getNote() ?? '',
        ];
        $error = null;
        if ($request->isMethod('POST')) {
            // QA 686: Back after Save re-shows the cached form; each form may be saved once.
            if (!$this->spendFormToken($request)) {
                $this->addFlash('error', 'That payment form was already saved. Check the payments below before adding another.');

                return $this->redirectToRoute('maxeme_invoice_payments', ['invoiceKey' => $invoice->getInvoiceKey()]);
            }
            $values = [
                'amount' => (string) \App\Maxeme\Validation\FormattedInput::money(str_replace(',', '', trim((string) $request->request->get('amount', '')))),
                'payment_type_id' => (string) $request->request->get('payment_type_id', ''),
                'paid_at' => trim((string) $request->request->get('paid_at', '')),
                'note' => trim((string) $request->request->get('note', '')),
            ];
            $type = $values['payment_type_id'] !== '' ? $this->paymentTypes->find((int) $values['payment_type_id']) : null;
            try {
                // The shared signed-money rule (a refund is negative; at most 8 digits before the point).
                if (preg_match(InputRule::SignedMoney->regex(), $values['amount']) !== 1) {
                    throw new \DomainException('Enter the amount as dollars and cents, e.g. 120.00.');
                }
                $paidAt = $this->paidAt($invoice, $payment, $values['paid_at']);
                $this->payments->save($invoice, $payment, $type, $values['amount'], $paidAt, mb_substr($values['note'], 0, 255));
                $this->addFlash('success', $payment !== null ? 'Payment saved.' : 'Payment added.');

                return $this->afterPayment($invoice, false);
            } catch (\DomainException $exception) {
                $error = $exception->getMessage();
            }
        }

        [, $latest] = $this->paidAtWindow($invoice);
        $response = $this->render('maxeme/invoice/payment_form.html.twig', [
            'invoice' => $invoice,
            'payment' => $payment,
            'values' => $values,
            'error' => $error,
            'formToken' => $this->issueFormToken($request),
            'paidAtMax' => $latest->format('Y-m-d\TH:i'),
            'paid' => Money::fromCents($this->payments->paidCents($invoice)),
            'balance' => Money::fromCents($balance),
            'types' => $this->paymentTypes->findActiveOrOwn($payment?->getPaymentType()),
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
        // Not kept in the browser's back/forward cache: Back shows the current balance, not a stale form.
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }

    private const FORM_TOKENS = 'maxeme_payment_form_tokens';

    private function issueFormToken(Request $request): string
    {
        $token = bin2hex(random_bytes(16));
        $session = $request->getSession();
        $tokens = (array) $session->get(self::FORM_TOKENS, []);
        $tokens[] = $token;
        $session->set(self::FORM_TOKENS, array_slice($tokens, -20));

        return $token;
    }

    /** Whether the posted form token was issued and not yet used; it is used up either way. */
    private function spendFormToken(Request $request): bool
    {
        $token = (string) $request->request->get('form_token', '');
        $session = $request->getSession();
        $tokens = (array) $session->get(self::FORM_TOKENS, []);
        $index = array_search($token, $tokens, true);
        if ($token === '' || $index === false) {
            return false;
        }
        unset($tokens[$index]);
        $session->set(self::FORM_TOKENS, array_values($tokens));

        return true;
    }

    /**
     * QA 665: when a payment can be dated, in shop time: from a year before the invoice was made
     * (a deposit taken ahead) to the end of today. A mistyped 2099 or 1900 would leave the money
     * out of every period report.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable} earliest, latest (shop time)
     */
    private function paidAtWindow(Invoice $invoice): array
    {
        $earliest = $this->schedule->toLocal($invoice->getCreatedOn())->modify('-1 year')->setTime(0, 0);
        $latest = $this->schedule->toLocal(new \DateTimeImmutable())->setTime(23, 59);

        return [$earliest, $latest];
    }

    /** "2026-12-08", "2026-12-08 14:30" or "2026-12-08T14:30[:59]" naming a day and time that exist. */
    public static function isRealDateTime(string $posted): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/', $posted, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) ($m[4] ?? 0) < 24 && (int) ($m[5] ?? 0) < 60 && (int) ($m[6] ?? 0) < 60;
    }

    /** The posted date and time (shop time) in UTC, now when blank; refused outside paidAtWindow(). */
    private function paidAt(Invoice $invoice, ?InvoicePayment $editing, string $posted): \DateTimeImmutable
    {
        if ($posted === '') {
            return new \DateTimeImmutable();
        }
        // Task 872: an impossible calendar date (2026-02-30, 2026-13-01, 25:00) is refused, not rolled forward.
        if (!self::isRealDateTime($posted)) {
            throw new \DomainException('Enter the payment date and time, e.g. 2026-12-08 14:30.');
        }
        try {
            $paidAt = $this->schedule->toUtc(str_replace('T', ' ', $posted) . (strlen($posted) === 16 ? ':00' : ''));
        } catch (\InvalidArgumentException) {
            throw new \DomainException('Enter the payment date and time, e.g. 2026-12-08 14:30.');
        }
        // An old payment whose date is left as it was can still be edited.
        if ($editing !== null && $this->schedule->toLocal($editing->getPaidAt())->format('Y-m-d H:i') === $this->schedule->toLocal($paidAt)->format('Y-m-d H:i')) {
            return $editing->getPaidAt();
        }
        [$earliest, $latest] = $this->paidAtWindow($invoice);
        $local = $this->schedule->toLocal($paidAt);
        if ($local > $latest) {
            throw new \DomainException('A payment cannot be dated in the future. Use today or an earlier date.');
        }
        if ($local < $earliest) {
            throw new \DomainException(sprintf('That date is too far back for this invoice. Use %s or later.', $earliest->format('Y-m-d')));
        }

        return $paidAt;
    }

    /** Paid while its repair order is still open: back to the invoice, which offers Complete and lock; else the payments (or the invoice). */
    private function afterPayment(Invoice $invoice, bool $toInvoice): Response
    {
        $repairOrder = $invoice->getRepairOrder();
        if ($repairOrder !== null && $this->invoicing->paidWhileOpen($repairOrder)) {
            return $this->redirectToRoute('maxeme_invoice_show', ['invoiceKey' => $invoice->getInvoiceKey(), 'offerClose' => 1]);
        }

        return $toInvoice
            ? $this->redirectToRoute('maxeme_invoice_show', ['invoiceKey' => $invoice->getInvoiceKey()])
            : $this->redirectToRoute('maxeme_invoice_payments', ['invoiceKey' => $invoice->getInvoiceKey()]);
    }
}
