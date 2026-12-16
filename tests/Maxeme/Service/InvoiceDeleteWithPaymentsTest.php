<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Entity\Invoice;
use App\Maxeme\Service\InvoicePayments;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Tests\DoctrineIntegrationTestCase;

/** Task 868: an invoice with ANY payment cannot be deleted until its payments are removed. */
final class InvoiceDeleteWithPaymentsTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    public function testAPartPaidInvoiceIsNotDeletedAndKeepsItsPayments(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $this->pay($invoice, '250.00');
        $id = $invoice->getId();

        try {
            self::getContainer()->get(RepairOrderInvoicing::class)->delete($invoice);
            self::fail('a part-paid invoice must not be deleted');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Remove its payments first', $exception->getMessage());
        }

        $this->em->clear();
        self::assertNotNull($this->em->find(Invoice::class, $id));
        $invoice = $this->em->find(Invoice::class, $id);
        self::assertSame(25000, self::getContainer()->get(InvoicePayments::class)->paidCents($invoice));
    }

    public function testOnceItsPaymentsAreRemovedItCanBeDeleted(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $this->pay($invoice, '250.00');
        $payments = self::getContainer()->get(InvoicePayments::class);
        $payments->delete($payments->of($invoice)[0]);
        $id = $invoice->getId();

        self::getContainer()->get(RepairOrderInvoicing::class)->delete($invoice);

        self::assertNull($this->em->find(Invoice::class, $id));
    }
}
