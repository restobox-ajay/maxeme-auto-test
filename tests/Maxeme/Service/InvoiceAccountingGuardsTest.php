<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Service;

use App\Maxeme\Accounting\Money;
use App\Maxeme\Accounting\PaymentReport;
use App\Maxeme\Accounting\ReportPeriod;
use App\Maxeme\Controller\InvoicePaymentController;
use App\Maxeme\Dto\DocumentChargeData;
use App\Maxeme\Dto\IssuedInvoiceForm;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Service\InvoicePayments;
use App\Maxeme\Service\RepairOrderInvoicing;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Task 872: cancelling with payments, the report's tax shares, a negative fee typed in, an impossible paid-at date. */
final class InvoiceAccountingGuardsTest extends DoctrineIntegrationTestCase
{
    use InvoicingFixtures;

    private function post(\App\Maxeme\Entity\Invoice $invoice, array $fields): array
    {
        $fields += ['status' => 'unpaid', 'date' => '2026-12-01T10:00', 'lines' => [['id' => (string) $invoice->getTopServiceLines()[0]->getId()]]];

        return self::getContainer()->get(RepairOrderInvoicing::class)->update($invoice, IssuedInvoiceForm::fromRequest(new Request([], $fields)));
    }

    public function testAnInvoiceWithPaymentsCannotBeCancelled(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $this->pay($invoice, '250.00');

        $errors = $this->post($invoice, ['status' => 'cancelled']);

        self::assertArrayHasKey('status', $errors);
        self::assertStringContainsString('cannot be cancelled', $errors['status']);
        self::assertSame(InvoiceStatus::Unpaid, $invoice->getStatus());
    }

    public function testAnInvoiceWithoutPaymentsStillCancels(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));

        self::assertSame([], $this->post($invoice, ['status' => 'cancelled']));
        self::assertSame(InvoiceStatus::Cancelled, $invoice->getStatus());
    }

    public function testTheReportsTaxSharesOfSplitPaymentsAddUpToTheInvoiceTax(): void
    {
        // 10.01 + GST 5% (0.50) + PST 7% (0.70) = 11.21, tax 1.20; paid 0.02 + 0.22 + 10.97.
        $repairOrder = new RepairOrder(5, 7);
        $job = (new RepairOrderJob($repairOrder))->setName('Part')->setQuantity('1')->setPrice('10.01');
        $repairOrder->replaceJobs([$job]);
        $repairOrder->setTotals('10.01', '0.00', '0.50', '0.70', '11.21');
        $this->em->persist($repairOrder);
        $this->em->flush();
        $invoice = $this->issue($repairOrder);
        self::assertSame(['11.21', '1.20'], [$invoice->getTotalPrice(), $invoice->getSalesTax()]);
        foreach (['0.02', '0.22', '10.97'] as $n => $amount) {
            $this->pay($invoice, $amount, sprintf('-%d minutes', 10 - $n));
        }

        $report = self::getContainer()->get(PaymentReport::class);
        $period = ReportPeriod::fromRequest(new Request(), new \DateTimeZone('UTC'), '-2 days');
        $result = $report->run($period, [], []);

        $shares = array_map(static fn (array $row): int => Money::toCents($row['amounts']['taxes']), $result['rows']);
        self::assertCount(3, $shares);
        self::assertSame(120, array_sum($shares), 'the shares are the invoice tax, to the cent');
        self::assertSame('1.20', $result['totals']['taxes']);
    }

    public function testANegativeFeeOrDiscountIsRefusedNotFlippedToPositive(): void
    {
        $charges = DocumentChargeData::listFromRequest([['kind' => 'fee', 'label' => 'Shop supplies', 'amount' => '-50.00']]);
        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($charges[0]);

        self::assertSame('-50.00', $charges[0]->amount, 'the sign is kept as typed');
        self::assertGreaterThan(0, count($violations), 'and the amount is refused');

        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $errors = $this->post($invoice, ['charges' => [['kind' => 'discount', 'label' => 'Goodwill', 'amount' => '-50.00']]]);
        self::assertArrayHasKey('charges.0.amount', $errors);
        self::assertSame('1000.00', $invoice->getTotalPrice());
    }

    public function testImpossibleCalendarDatesAreNotRealDates(): void
    {
        foreach (['2026-02-30T10:00', '2026-13-01T10:00', '2026-04-31 09:00', '2026-12-08T25:00', '2026-12-08T10:61', 'next tuesday'] as $bad) {
            self::assertFalse(InvoicePaymentController::isRealDateTime($bad), $bad);
        }
        foreach (['2026-12-08T10:00', '2026-12-08 14:30:59', '2024-02-29T00:00', '2026-12-08'] as $good) {
            self::assertTrue(InvoicePaymentController::isRealDateTime($good), $good);
        }
    }

    public function testAPaymentDatedFebruary30ThIsRefusedNotRolledToMarch(): void
    {
        $invoice = $this->issue($this->repairOrder([['Brakes', '1', '1000.00']]));
        $paidAt = new \ReflectionMethod(InvoicePaymentController::class, 'paidAt');

        $this->expectException(\DomainException::class);
        $paidAt->invoke(self::getContainer()->get(InvoicePaymentController::class), $invoice, null, '2026-02-30T10:00');
    }
}
