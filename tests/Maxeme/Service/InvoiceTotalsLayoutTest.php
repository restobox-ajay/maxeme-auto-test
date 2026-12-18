<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Document\DocumentKind;
use App\Maxeme\Dto\InvoiceData;
use App\Maxeme\Entity\Appointment;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Entity\Vehicle;
use App\Maxeme\Service\InvoiceService;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

/**
 * #612: as in the old app, the totals read lines, Discount, Subtotal (AFTER the discount), GST, PST, Total.
 * One partial (maxeme/document/_totals.html.twig) draws them for the invoice page, its PDF, the quote and
 * the repair-order documents. The amounts do not change; only the order and meaning of Subtotal.
 */
final class InvoiceTotalsLayoutTest extends DoctrineIntegrationTestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        parent::setUp();
        $this->twig = self::getContainer()->get('twig');
    }

    public function testThePartialListsItemsThenDiscountThenSubtotalAfterItThenTaxes(): void
    {
        $html = $this->twig->render('maxeme/document/_totals.html.twig', self::vars(items: '100.00', discount: '-10.00', subtotal: '90.00', gst: '4.50', pst: '6.30', total: '100.80'));

        self::assertSame(['Items:', 'Discount:', 'Subtotal:', 'GST:', 'PST:', 'Total:'], array_slice(self::labels($html), 0, 6), 'then the balance due');
        self::assertMatchesRegularExpression('#Subtotal:</td><td class="r"><strong>\$?90\.00#', $html);
        self::assertStringNotContainsString('<strong>100.00</strong>', $html, 'the items are not the Subtotal');
    }

    public function testFeesSitBetweenTheDiscountAndTheSubtotal(): void
    {
        $html = $this->twig->render('maxeme/document/_totals.html.twig', self::vars(items: '100.00', discount: '-10.00', charges: [['label' => 'Shop fee', 'amount' => '5.00']], subtotal: '95.00'));

        self::assertSame(['Items:', 'Discount:', 'Shop fee:', 'Subtotal:', 'GST:', 'PST:', 'Total:'], self::labels($html));
    }

    public function testWithoutADiscountOrFeeThereIsOneSubtotalOfTheLines(): void
    {
        $html = $this->twig->render('maxeme/document/_totals.html.twig', self::vars(items: '100.00', discount: '0.00', subtotal: '100.00'));

        self::assertSame(['Subtotal:', 'GST:', 'PST:', 'Total:'], self::labels($html));
    }

    public function testAnIssuedInvoicePageShowsTheSubtotalAfterItsDiscount(): void
    {
        $invoice = $this->invoiceWithDiscount();
        $html = $this->twig->render('maxeme/invoice/_invoice_document.html.twig', ['invoice' => $invoice, 'kind' => DocumentKind::Invoice]);

        self::assertSame('90.00', $invoice->getSubtotal(), 'the stored totals did not change');
        self::assertSame('100.80', $invoice->getTotalPrice());
        self::assertSame(['Items:', 'Discount:', 'Subtotal:', 'GST:', 'PST:', 'Total:'], array_slice(self::labels($html), 0, 6), 'then the balance due');
        self::assertMatchesRegularExpression('#Subtotal:</td><td class="r"><strong>\$?90\.00#', $html);
        self::assertMatchesRegularExpression('#Items:</td><td class="r">\$?100\.00#', $html);
    }

    public function testTheQuoteOfAnInvoiceUsesTheSameLayout(): void
    {
        $html = $this->twig->render('maxeme/invoice/_invoice_document.html.twig', ['invoice' => $this->invoiceWithDiscount(), 'kind' => DocumentKind::Quote]);

        self::assertSame(['Items:', 'Discount:', 'Subtotal:', 'GST:', 'PST:', 'Total:'], self::labels($html));
    }

    public function testNoTotalsDocumentDrawsItsOwnSubtotalRow(): void
    {
        foreach (['maxeme/invoice/_invoice_document.html.twig', 'maxeme/document/_sales_document.html.twig'] as $name) {
            $source = $this->twig->getLoader()->getSourceContext($name)->getCode();
            self::assertStringContainsString("maxeme/document/_totals.html.twig", $source, $name);
            self::assertStringNotContainsString('Subtotal:', $source, $name . ' must use the shared totals partial');
        }
    }

    /** @return list<string> the row labels of the totals table, in order */
    private static function labels(string $html): array
    {
        preg_match_all('#<tr[^>]*><td>([^<:]+:)#', $html, $matches);

        return $matches[1];
    }

    /** @param list<array{label: string, amount: string}> $charges @return array<string, mixed> */
    private static function vars(string $items, string $discount, string $subtotal, array $charges = [], string $gst = '0.00', string $pst = '0.00', string $total = '0.00'): array
    {
        return ['items' => $items, 'discount' => $discount, 'charges' => $charges, 'subtotal' => $subtotal, 'gstRate' => 5, 'gst' => $gst, 'pstRate' => 7, 'pst' => $pst, 'total' => $total, 'totalLabel' => 'Total', 'payment' => null];
    }

    private function invoiceWithDiscount(): Invoice
    {
        $client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $vehicle = (new Vehicle($client))->setYear(2016)->setManufacturer('Honda')->setModel('Civic')->setMileage('100000');
        array_map($this->em->persist(...), [$client, $vehicle, new TaxRate(TaxRate::GST, 'GST', 5), new TaxRate(TaxRate::PST, 'PST', 7)]);
        $appointment = new Appointment($client, $vehicle, new \DateTimeImmutable('2026-10-02 16:00:00'), new \DateTimeImmutable('2026-10-02 18:00:00'));
        $this->em->persist($appointment);
        $this->em->flush();
        $service = self::getContainer()->get(InvoiceService::class);
        $invoice = $service->forAppointment($appointment);
        $service->save($invoice, InvoiceData::fromRequest(new Request(request: ['vehicle_mileage' => '150000', 'gst' => '5', 'pst' => '7', 'discount_amount' => '-10.00', 'items' => [['type' => 'Services', 'name' => 'Work', 'quantity' => '1', 'price' => '100.00']]])));

        return $invoice;
    }
}
