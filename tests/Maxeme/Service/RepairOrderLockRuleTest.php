<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Maxeme\Service\InvoicePayments;
use App\Tests\DoctrineIntegrationTestCase;

/**
 * Task 812: a repair order locks (Invoiced) only when its live invoices add up to its total AND every
 * one of them has a $0.00 balance.
 */
final class RepairOrderLockRuleTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    /** @return array{0: RepairOrder, 1: Invoice, 2: Invoice} an 800.00 main invoice and a 200.00 small one */
    private function splitOrder(): array
    {
        $repairOrder = $this->repairOrder([['Main', '1', '800.00'], ['Small', '1', '200.00']]);

        return [$repairOrder, $this->issue($repairOrder, ['S|Main' => 1.0]), $this->issue($repairOrder, ['S|Small' => 1.0])];
    }

    public function testPayingOnlyTheSmallInvoiceDoesNotLockTheOrder(): void
    {
        [$repairOrder, , $small] = $this->splitOrder();
        $this->pay($small, '200.00');

        self::assertSame(InvoiceStatus::Paid, $small->getStatus());
        self::assertSame(RepairOrderStatus::Completed, $repairOrder->getStatus(), 'the main invoice still owes');
    }

    public function testItLocksOnceEveryInvoiceIsPaidAndUnlocksWhenOneIsUnpaid(): void
    {
        [$repairOrder, $main, $small] = $this->splitOrder();
        $this->pay($small, '200.00');
        $this->pay($main, '800.00');
        self::assertSame(RepairOrderStatus::Invoiced, $repairOrder->getStatus());

        $payments = self::getContainer()->get(InvoicePayments::class);
        $payments->delete($payments->of($main)[0]);
        self::assertSame(RepairOrderStatus::Completed, $repairOrder->getStatus(), 'an invoice that owes again unlocks it');
    }

    public function testEverythingInvoicedButOneStillOwingIsNotLocked(): void
    {
        [$repairOrder, $main, $small] = $this->splitOrder();
        $this->pay($main, '500.00');
        $this->pay($small, '200.00');

        self::assertSame(RepairOrderStatus::Completed, $repairOrder->getStatus());
    }

    public function testAllInvoicesPaidButPartOfTheOrderNotInvoicedIsNotLocked(): void
    {
        $repairOrder = $this->repairOrder([['Main', '1', '800.00'], ['Small', '1', '200.00']]);
        $main = $this->issue($repairOrder, ['S|Main' => 1.0]);
        $this->pay($main, '800.00');

        self::assertSame(InvoiceStatus::Paid, $main->getStatus());
        self::assertSame(RepairOrderStatus::Completed, $repairOrder->getStatus());
    }

    public function testAWriteOffCountsAsPaid(): void
    {
        $repairOrder = $this->repairOrder([['Main', '1', '800.50']]);
        $invoice = $this->issue($repairOrder);
        $this->pay($invoice, '799.80');
        self::getContainer()->get(InvoicePayments::class)->writeOff($invoice);

        self::assertSame(RepairOrderStatus::Invoiced, $repairOrder->getStatus());
    }

    public function testACancelledInvoiceDoesNotCountButTheLiveOnesMustCoverTheOrder(): void
    {
        $repairOrder = $this->repairOrder([['Main', '1', '800.00']]);
        $cancelled = $this->issue($repairOrder);
        $cancelled->setStatus(InvoiceStatus::Cancelled);
        $this->em->flush();
        $live = $this->issue($repairOrder);
        $this->pay($live, '800.00');

        self::assertSame(RepairOrderStatus::Invoiced, $repairOrder->getStatus());
    }

    public function testAZeroDollarOrderLocksAsSoonAsItsInvoiceIsIssuedPaid(): void
    {
        $repairOrder = $this->repairOrder([['Goodwill', '1', '0.00']]);
        $invoice = $this->issue($repairOrder);
        self::getContainer()->get(InvoicePayments::class)->markPaid($invoice, null);

        self::assertSame(InvoiceStatus::Paid, $invoice->getStatus());
        self::assertSame(RepairOrderStatus::Invoiced, $repairOrder->getStatus());
    }
}
