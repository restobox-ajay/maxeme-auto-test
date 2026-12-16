<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Dto\IssuedInvoiceForm;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Service\InvoicePayments;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;

/** Task 860: a reduction below what was paid is allowed, but the admin is warned (no extra guard). */
final class InvoiceReductionBelowPaymentsTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    public function testADiscountBelowTheAmountPaidIsAcceptedAndWarnedAbout(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $this->pay($invoice, '600.00');
        $payments = self::getContainer()->get(InvoicePayments::class);
        self::assertNull($payments->overpaymentWarning($invoice), 'nothing to warn about before the reduction');

        $request = new Request([], [
            'status' => 'unpaid', 'date' => '2026-12-01T10:00',
            'lines' => [['id' => (string) $invoice->getTopServiceLines()[0]->getId()]],
            'charges' => [['kind' => 'discount', 'label' => 'Goodwill', 'amount' => '700.00']],
        ]);
        $errors = self::getContainer()->get(RepairOrderInvoicing::class)->update($invoice, IssuedInvoiceForm::fromRequest($request));
        $payments->sync($invoice, true);

        self::assertSame([], $errors, 'the edit is not refused');
        self::assertSame('300.00', $invoice->getTotalPrice());
        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
        $warning = $payments->overpaymentWarning($invoice);
        self::assertNotNull($warning, 'the admin is told the payments now exceed the total');
        self::assertStringContainsString('$300.00', $warning);
        self::assertSame(30000, $payments->overpaymentCents($invoice));
    }
}
