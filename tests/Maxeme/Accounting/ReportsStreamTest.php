<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Accounting;

use App\Entity\AuditLog;
use App\Maxeme\Accounting\PaymentReport;
use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Controller\ReportController;
use App\Maxeme\Repository\PaymentTypeRepository;
use Symfony\Component\HttpFoundation\Response;
use App\Maxeme\Accounting\ReportPeriod;
use App\Maxeme\Accounting\ServiceReport;
use App\Maxeme\Entity\Client;
use App\Maxeme\Entity\Invoice;
use App\Maxeme\Entity\InvoicePayment;
use App\Maxeme\Entity\PaymentType;
use App\Maxeme\Entity\RepairOrder;
use App\Maxeme\Entity\RepairOrderJob;
use App\Maxeme\Enum\InvoiceStatus;
use App\Maxeme\Enum\RepairOrderStatus;
use App\Tests\DoctrineIntegrationTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * QA 882: the Payment and Service reports page in the database query and stream, so a long period
 * (all time) neither runs out of memory nor loads every row: correctness at a few thousand rows, and
 * memory that does not grow with the period.
 */
final class ReportsStreamTest extends DoctrineIntegrationTestCase
{
    private const PAYMENTS = 2400;
    private const REPAIR_ORDERS = 700;

    private ReportPeriod $period;
    private int $expectedCents = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $client = (new Client())->setFirstName('Dan')->setLastName('Kovac');
        $credit = (new PaymentType())->setName('Credit Card');
        $cash = (new PaymentType())->setName('Cash');
        array_map($this->em->persist(...), [$client, $credit, $cash]);
        $this->em->flush();

        $base = new \DateTimeImmutable('2024-01-01 12:00:00', new \DateTimeZone('UTC'));
        for ($n = 0; $n < self::PAYMENTS; ++$n) {
            // Every invoice takes two payments (a deposit and the rest), on different days.
            if ($n % 2 === 0) {
                $invoice = Invoice::forClient($client, null, 5, 7);
                $invoice->setLastModified($base->modify(sprintf('+%d hours', $n)));
                $this->em->persist($invoice);
            }
            $cents = 1000 + $n;
            $this->expectedCents += $cents;
            $this->em->persist(new InvoicePayment($invoice, $n % 3 === 0 ? $cash : $credit, sprintf('%d.%02d', intdiv($cents, 100), $cents % 100), $base->modify(sprintf('+%d hours', $n))));
            if ($n % 200 === 199) {
                $this->em->flush();
                $this->em->clear();
                $client = $this->em->getRepository(Client::class)->findOneBy([]);
                $credit = $this->em->getRepository(PaymentType::class)->findOneBy(['name' => 'Credit Card']);
                $cash = $this->em->getRepository(PaymentType::class)->findOneBy(['name' => 'Cash']);
                $invoice = null;
            }
        }
        for ($n = 0; $n < self::REPAIR_ORDERS; ++$n) {
            $repairOrder = new RepairOrder(5, 7);
            $repairOrder->setCustomer($client, null);
            $repairOrder->setStatus(RepairOrderStatus::Completed);
            $job = (new RepairOrderJob($repairOrder))->setName('Job '.$n);
            $this->em->persist($repairOrder);
            $this->em->persist($job);
            if ($n % 100 === 99) {
                $this->em->flush();
                $this->em->clear();
                $client = $this->em->getRepository(Client::class)->findOneBy([]);
            }
        }
        $this->em->flush();
        $this->em->clear();

        $this->period = ReportPeriod::fromRequest(Request::create('/', 'GET', ['from' => '2000-01-01', 'to' => '2099-12-31']), new \DateTimeZone('UTC'));
    }

    public function testPaymentReportReturnsOnlyTheRequestedPageButTotalsCoverEverything(): void
    {
        $report = self::getContainer()->get(PaymentReport::class);
        $all = $this->em->getRepository(PaymentType::class)->findAll();

        $result = $report->run($this->period, [], $all, 200, 100);

        self::assertSame(self::PAYMENTS, $result['count']);
        self::assertCount(100, $result['rows'], 'one page, not every row');
        self::assertSame(sprintf('%d.%02d', intdiv($this->expectedCents, 100), $this->expectedCents % 100), $result['totals']['total'], 'the totals cover every payment');
        $dates = array_map(static fn (array $row): int => $row['date']->getTimestamp(), $result['rows']);
        $sorted = $dates;
        sort($sorted);
        self::assertSame($sorted, $dates, 'in date order');
        self::assertSame(array_sum(array_column($result['byMethod'], 'count')), self::PAYMENTS);
    }

    public function testPaymentCsvStreamsEveryRowInFlatMemory(): void
    {
        $report = self::getContainer()->get(PaymentReport::class);
        gc_collect_cycles();
        $before = memory_get_usage();
        $peak = 0;
        $rows = 0;
        $sum = 0;
        foreach ($report->stream($this->period, []) as $row) {
            ++$rows;
            $sum += (int) round(((float) $row['amounts']['total']) * 100);
            $peak = max($peak, memory_get_usage() - $before);
        }

        self::assertSame(self::PAYMENTS, $rows);
        self::assertSame($this->expectedCents, $sum);
        self::assertLessThan(25 * 1024 * 1024, $peak, sprintf('memory grew by %.1f MB while streaming %d rows', $peak / 1048576, $rows));
    }

    public function testServiceReportPagesAndStreams(): void
    {
        $report = self::getContainer()->get(ServiceReport::class);

        $page = $report->run($this->period, 650, 100);
        self::assertSame(self::REPAIR_ORDERS, $page['count']);
        self::assertCount(50, $page['rows'], 'the last, short page');

        gc_collect_cycles();
        $before = memory_get_usage();
        $peak = 0;
        $rows = 0;
        foreach ($report->stream($this->period) as $row) {
            ++$rows;
            $peak = max($peak, memory_get_usage() - $before);
        }
        self::assertSame(self::REPAIR_ORDERS, $rows);
        self::assertLessThan(25 * 1024 * 1024, $peak, sprintf('memory grew by %.1f MB', $peak / 1048576));
    }

    public function testBothCsvExportsStreamTheWholePeriodWithAnOverallLine(): void
    {
        $controller = self::getContainer()->get(ReportController::class);
        $request = Request::create('/', 'GET', ['from' => '2000-01-01', 'to' => '2099-12-31']);
        $activity = self::getContainer()->get(ActivityRecorder::class);

        $payments = $this->body($controller->paymentExport($request, self::getContainer()->get(PaymentReport::class), self::getContainer()->get(PaymentTypeRepository::class), $activity));
        $lines = array_values(array_filter(explode("\n", $payments)));
        self::assertCount(1 + self::PAYMENTS + 1, $lines, 'header, every payment, Overall');
        self::assertStringStartsWith('Overall,', $lines[array_key_last($lines)]);

        $services = $this->body($controller->serviceExport($request, self::getContainer()->get(ServiceReport::class), $activity));
        $lines = array_values(array_filter(explode("\n", $services)));
        self::assertCount(1 + self::REPAIR_ORDERS + 1, $lines);
        self::assertStringStartsWith('Overall,', $lines[array_key_last($lines)]);

        self::assertSame(2, $this->em->getRepository(AuditLog::class)->count(['action' => 'exported']), 'both downloads are in the activity log, with their row counts');
    }

    private function body(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }
}
