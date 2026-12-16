<?php

declare(strict_types=1);

namespace App\Maxeme\Controller;

use App\Maxeme\Accounting\PaymentReport;
use App\Maxeme\Accounting\ReportPeriod;
use App\Maxeme\Accounting\ServiceReport;
use App\Maxeme\Audit\ActivityRecorder;
use App\Maxeme\Document\DocumentNumbers;
use App\Maxeme\Listing\CsvExport;
use App\Maxeme\Repository\PaymentTypeRepository;
use App\Maxeme\Security\Attribute\RequiresPermission;
use App\Maxeme\Security\Permission;
use App\Service\AppSettings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Accounting › Payment Report and Service Report. Each is a GET form (from, to as yyyy-mm-dd; the
 * preset dropdown only fills them in) so a report can be bookmarked, and each exports the same
 * table as CSV, every row of it.
 */
final class ReportController extends AbstractMaxemeController
{
    public function __construct(
        private readonly AppSettings $appSettings,
        private readonly DocumentNumbers $numbers,
    ) {
    }

    #[Route('/admin/accounting/summary-report', name: 'maxeme_report_summary', methods: ['GET'])]
    #[RequiresPermission(Permission::ACCOUNTING_VIEW)]
    public function payment(Request $request, PaymentReport $report, PaymentTypeRepository $paymentTypes): Response
    {
        $period = ReportPeriod::withFallback($request, $this->appSettings->timezone(), self::DEFAULT_FROM, $report->latestPayment());
        $all = $paymentTypes->findAllOrdered();
        $picked = self::pickedMethods($request, $all);
        $latest = $report->latestPayment()?->setTimezone($this->appSettings->timezone());

        // QA 882: the database is read in chunks and only this page's rows are kept.
        $result = $report->run($period, $picked, $all, self::pageOffset($request), self::PER_PAGE);
        $pager = self::pager($result['count'], $result['rows'], $request);
        if ($pager['page'] !== max(1, $request->query->getInt('page', 1))) {
            $result = $report->run($period, $picked, $all, ($pager['page'] - 1) * self::PER_PAGE, self::PER_PAGE);
            $pager = self::pager($result['count'], $result['rows'], $request);
        }

        return $this->render('maxeme/report/payment.html.twig', [
            'period' => $period,
            'picked' => $picked,
            'methods' => $all,
            'result' => $result,
            'pager' => $pager,
            'amounts' => PaymentReport::AMOUNTS,
            'latestDay' => $latest?->format('Y-m-d'),
        ]);
    }

    /** Rows a report shows per page (QA #43: a year at real volume was a multi-megabyte page). */
    private const PER_PAGE = 100;

    /**
     * One page of a report's rows (?page=); the totals and the CSV export keep using all of them.
     *
     * @template T
     *
     * @param list<T> $rows
     *
     * @return array{rows: list<T>, page: int, pages: int, total: int, from: int, to: int}
     */
    public static function paged(array $rows, Request $request): array
    {
        $total = count($rows);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        // Param::int(): a non-numeric ?page= is page 1 (getInt() answered it with a 400, #822).
        $page = min($pages, max(1, \App\Maxeme\Validation\Param::int($request->query, 'page', 1)));
        $slice = array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        return [
            'rows' => $slice,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'from' => $total === 0 ? 0 : ($page - 1) * self::PER_PAGE + 1,
            'to' => ($page - 1) * self::PER_PAGE + count($slice),
        ];
    }

    private static function pageOffset(Request $request): int
    {
        return (max(1, $request->query->getInt('page', 1)) - 1) * self::PER_PAGE;
    }

    /**
     * The pager of a report whose database query already returned just one page of rows.
     *
     * @template T
     *
     * @param list<T> $pageRows the rows of the requested page
     *
     * @return array{rows: list<T>, page: int, pages: int, total: int, from: int, to: int}
     */
    public static function pager(int $total, array $pageRows, Request $request): array
    {
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($pages, max(1, $request->query->getInt('page', 1)));

        return [
            'rows' => $pageRows,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'from' => $total === 0 ? 0 : ($page - 1) * self::PER_PAGE + 1,
            'to' => ($page - 1) * self::PER_PAGE + count($pageRows),
        ];
    }

    /** Reports open on the last 30 days (or the newest record's month, ReportPeriod::withFallback). */
    private const DEFAULT_FROM = '-29 days';

    /**
     * The ticked payment methods (?method=1,3), in the methods' order; none (or all) = every method.
     *
     * @param list<\App\Maxeme\Entity\PaymentType> $all
     *
     * @return list<\App\Maxeme\Entity\PaymentType>
     */
    private static function pickedMethods(Request $request, array $all): array
    {
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query->get('method', ''))));
        $picked = array_values(array_filter($all, static fn ($method): bool => in_array($method->getId(), $ids, true)));

        return count($picked) === count($all) ? [] : $picked;
    }

    #[Route('/admin/accounting/summary-report.csv', name: 'maxeme_report_summary_export', methods: ['GET'])]
    #[RequiresPermission(Permission::ACCOUNTING_VIEW)]
    public function paymentExport(Request $request, PaymentReport $report, PaymentTypeRepository $paymentTypes, ActivityRecorder $activity): Response
    {
        $period = ReportPeriod::withFallback($request, $this->appSettings->timezone(), self::DEFAULT_FROM, $report->latestPayment());
        $all = $paymentTypes->findAllOrdered();
        $picked = self::pickedMethods($request, $all);
        $filename = sprintf('payment-report-%s.csv', $period->slug());
        $view = sprintf('%s to %s%s', $period->from->format('Y-m-d'), $period->to->format('Y-m-d'), $picked !== [] ? ', ' . implode(', ', array_map(static fn ($method): string => $method->getName(), $picked)) : '');

        $numbers = $this->numbers;
        $timezone = $this->appSettings->timezone();

        // QA 882: streamed from the database in chunks, so any period (all time) downloads in flat memory.
        return CsvExport::response($filename, ['Invoice #', 'Date', 'Time', 'Payment method', ...array_values(PaymentReport::AMOUNTS), 'Remark'], (static function () use ($report, $period, $picked, $numbers, $timezone, $activity, $filename, $view): \Generator {
            $count = 0;
            $totals = array_fill_keys(array_keys(PaymentReport::AMOUNTS), 0);
            try {
                foreach ($report->stream($period, $picked) as $row) {
                    $date = $row['date']->setTimezone($timezone);
                    foreach ($totals as $key => $sum) {
                        $totals[$key] = $sum + $row['cents'][$key];
                    }
                    ++$count;
                    yield [$numbers->number($row['invoice']), $date->format('m/d/Y'), $date->format('h:i:s A'), $row['method'], ...array_values($row['amounts']), $row['invoice']->getAdminNote()];
                }
                if ($count > 0) {
                    yield ['Overall', '', '', '', ...array_values(array_map(\App\Maxeme\Accounting\Money::fromCents(...), $totals)), ''];
                }
            } finally {
                $activity->exported('accounting', 'Invoice', $filename, $count, $view);
            }
        })());
    }

    #[Route('/admin/accounting/service-report', name: 'maxeme_report_service', methods: ['GET'])]
    #[RequiresPermission(Permission::ACCOUNTING_VIEW)]
    public function service(Request $request, ServiceReport $report): Response
    {
        $period = ReportPeriod::withFallback($request, $this->appSettings->timezone(), self::DEFAULT_FROM, $report->latestFinished());

        // QA 882: the database is read in chunks and only this page's rows are kept.
        $result = $report->run($period, self::pageOffset($request), self::PER_PAGE);
        $pager = self::pager($result['count'], $result['rows'], $request);
        if ($pager['page'] !== max(1, $request->query->getInt('page', 1))) {
            $result = $report->run($period, ($pager['page'] - 1) * self::PER_PAGE, self::PER_PAGE);
            $pager = self::pager($result['count'], $result['rows'], $request);
        }

        return $this->render('maxeme/report/service.html.twig', [
            'period' => $period,
            'result' => $result,
            'pager' => $pager,
            'amounts' => ServiceReport::AMOUNTS,
        ]);
    }

    #[Route('/admin/accounting/service-report.csv', name: 'maxeme_report_service_export', methods: ['GET'])]
    #[RequiresPermission(Permission::ACCOUNTING_VIEW)]
    public function serviceExport(Request $request, ServiceReport $report, ActivityRecorder $activity): Response
    {
        $period = ReportPeriod::withFallback($request, $this->appSettings->timezone(), self::DEFAULT_FROM, $report->latestFinished());
        $filename = sprintf('service-report-%s.csv', $period->slug());
        $view = sprintf('%s to %s', $period->from->format('Y-m-d'), $period->to->format('Y-m-d'));

        $numbers = $this->numbers;
        $timezone = $this->appSettings->timezone();

        // QA 882: streamed from the database in chunks, so any period (all time) downloads in flat memory.
        return CsvExport::response($filename, ['Repair Order Date', 'Repair Order #', 'Service Name', 'Customer', ...array_values(ServiceReport::AMOUNTS)], (static function () use ($report, $period, $numbers, $timezone, $activity, $filename, $view): \Generator {
            $count = 0;
            $totals = array_fill_keys(array_keys(ServiceReport::AMOUNTS), 0);
            try {
                foreach ($report->stream($period) as $row) {
                    $repairOrder = $row['repairOrder'];
                    foreach ($totals as $key => $sum) {
                        $totals[$key] = $sum + $row['cents'][$key];
                    }
                    ++$count;
                    yield [$repairOrder->getCreatedOn()->setTimezone($timezone)->format('m/d/Y'), $numbers->repairOrderNumber($repairOrder), $row['name'], $repairOrder->getClient()?->getFullName(), ...array_values(array_map(\App\Maxeme\Accounting\Money::fromCents(...), $row['cents']))];
                }
                yield ['Overall', '', '', '', ...array_values(array_map(\App\Maxeme\Accounting\Money::fromCents(...), $totals))];
            } finally {
                $activity->exported('accounting', 'RepairOrder', $filename, $count, $view);
            }
        })());
    }
}
