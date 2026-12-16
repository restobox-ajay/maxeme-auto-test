<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Dto\IssuedInvoiceForm;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;

/** Task 858: saving an issued invoice's edit page must not rewrite what it was issued with. */
final class IssuedInvoiceEditTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    /** The page posts what its form holds; a service line's quantity is a hidden field. */
    private function post(Invoice $invoice, string $quantity): array
    {
        $lines = [];
        foreach ($invoice->getServiceLines() as $n => $line) {
            $lines[$n] = ['id' => (string) $line->getId(), 'quantity' => $quantity];
        }
        $request = new Request([], ['status' => 'unpaid', 'date' => '2026-12-01T10:00', 'lines' => $lines]);

        return self::getContainer()->get(RepairOrderInvoicing::class)->update($invoice, IssuedInvoiceForm::fromRequest($request));
    }

    public function testASaveWithTheHiddenQuantityOfOneKeepsAMultiQuantityService(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brake pads', '4', '284.99']]));
        self::assertSame('1139.96', $invoice->getTotalPrice());

        self::assertSame([], $this->post($invoice, '1'), 'the page used to post a hidden quantity of 1');

        $line = $invoice->getTopServiceLines()[0];
        self::assertSame(4.0, (float) $line->getQuantity(), 'the stored quantity is kept');
        self::assertSame('1139.96', $invoice->getTotalPrice(), 'the total is what it was issued for');
    }

    public function testASaveWithNoQuantityAtAllAlsoKeepsIt(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brake pads', '4', '284.99']]));
        $request = new Request([], ['status' => 'unpaid', 'date' => '2026-12-01T10:00', 'lines' => [['id' => (string) $invoice->getTopServiceLines()[0]->getId()]]]);

        self::assertSame([], self::getContainer()->get(RepairOrderInvoicing::class)->update($invoice, IssuedInvoiceForm::fromRequest($request)));
        self::assertSame(4.0, (float) $invoice->getTopServiceLines()[0]->getQuantity());
    }
}
