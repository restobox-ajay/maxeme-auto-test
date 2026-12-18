<?php

declare(strict_types=1);

namespace App\Tests\Validation;

use App\Controller\Admin\CreditMemoController;
use App\Controller\Admin\InvoiceController;
use App\Controller\Admin\OrderController as AdminOrderController;
use App\Controller\Customer\OrderController as CustomerOrderController;
use App\Maxeme\Accounting\ReportPeriod;
use App\Maxeme\Audit\ActivityLogFilter;
use App\Maxeme\Audit\HistorySentence;
use App\Maxeme\Dto\AppointmentData;
use App\Maxeme\Legacy\LegacyTableCopier;
use App\Service\Document\SellSideLineReconciler;
use App\Twig\CalendarDateExtension;
use App\Validation\Constraint\ValidNewsPostRequest;
use App\Validation\Constraint\ValidNewsPostRequestValidator;
use InventoryDepthBundle\Import\DimensionalImportProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

/**
 * #930 sweep: every site that parses date text from somebody (a form, a query string, an import)
 * must answer an impossible date the way it answers any unreadable one: never a rolled-over day,
 * never an exception. docs/qa/DATE_PARSING_SWEEP.md lists the sites.
 */
final class DateParseSitesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function impossible(): iterable
    {
        yield 'Dec 32' => ['2027-12-32'];
        yield 'Feb 30' => ['2027-02-30'];
    }

    /** @param class-string $class */
    private static function bare(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    private static function call(object $object, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($object, $method))->invoke($object, ...$args);
    }

    #[DataProvider('impossible')]
    public function testCalendarDateTwigFilterShowsTheTextAsTypedNotTheNextDay(string $text): void
    {
        self::assertSame($text, (new CalendarDateExtension())->format($text));
        self::assertSame('December 31, 2027', (new CalendarDateExtension())->format('2027-12-31'));
    }

    #[DataProvider('impossible')]
    public function testCustomerExpectedDeliveryIsShownAsTypedWhenImpossible(string $text): void
    {
        $controller = self::bare(CustomerOrderController::class);
        self::assertSame($text, self::call($controller, 'normalizeExpectedDeliveryDate', $text));
        self::assertSame('Dec 31, 2027', self::call($controller, 'normalizeExpectedDeliveryDate', '2027-12-31'));
        self::assertSame('next week sometime', self::call($controller, 'normalizeExpectedDeliveryDate', 'next week sometime'));
    }

    #[DataProvider('impossible')]
    public function testInvoiceCalendarDateIsNullWhenImpossible(string $text): void
    {
        $controller = self::bare(InvoiceController::class);
        self::assertNull(self::call($controller, 'calendarDate', $text));
        self::assertSame('2027-12-31', self::call($controller, 'calendarDate', '12/31/2027'));
    }

    #[DataProvider('impossible')]
    public function testInvoiceReceivedAtRefusesImpossibleDates(string $text): void
    {
        $controller = self::bare(InvoiceController::class);
        $this->expectException(\DomainException::class);
        self::call($controller, 'receivedAt', new Request([], ['received_at' => $text]));
    }

    #[DataProvider('impossible')]
    public function testCreditMemoPostedDateRefusesImpossibleDates(string $text): void
    {
        $controller = self::bare(CreditMemoController::class);
        $this->expectException(\DomainException::class);
        self::call($controller, 'postedDate', new Request([], ['refunded_at' => $text]), 'refunded_at');
    }

    #[DataProvider('impossible')]
    public function testListFilterDatesAreNoFilterWhenImpossible(string $text): void
    {
        $controller = self::bare(InvoiceController::class);
        self::assertNull(self::call($controller, 'parseDateFilter', $text));
        self::assertNull(self::call($controller, 'calendarDateFilter', $text));
        self::assertSame('2027-12-31', self::call($controller, 'calendarDateFilter', '2027-12-31'));
        self::assertSame('2027-12-31', self::call($controller, 'calendarDateFilter', '12/31/2027'));
        self::assertSame('2027-12-31', self::call($controller, 'calendarDateFilter', '31/12/2027'));
    }

    #[DataProvider('impossible')]
    public function testRestockEtaIsNullWhenImpossible(string $text): void
    {
        foreach ([self::bare(AdminOrderController::class), self::bare(SellSideLineReconciler::class)] as $site) {
            $key = 'restock_eta';
            self::assertNull(self::call($site, 'lineRestockEta', [$key => $text]), $site::class);
            self::assertSame('2027-12-31', self::call($site, 'lineRestockEta', [$key => '2027-12-31'])?->format('Y-m-d'), $site::class);
        }
    }

    #[DataProvider('impossible')]
    public function testReportPeriodFallsBackWithANoticeWhenImpossible(string $text): void
    {
        $zone = new \DateTimeZone('UTC');
        $period = ReportPeriod::fromRequest(new Request(['from' => $text, 'to' => $text]), $zone);
        self::assertNotNull($period->notice);
        self::assertSame((new \DateTimeImmutable('today', $zone))->format('Y-m-d'), $period->to->format('Y-m-d'));
    }

    #[DataProvider('impossible')]
    public function testActivityLogFilterIgnoresImpossibleDates(string $text): void
    {
        $filter = ActivityLogFilter::fromRequest(new Request(['from' => $text, 'to' => $text]));
        self::assertNull($filter->from);
        self::assertNull($filter->to);
        self::assertSame('2027-12-31', ActivityLogFilter::fromRequest(new Request(['from' => '2027-12-31']))->from?->format('Y-m-d'));
    }

    public function testHistorySentenceDoesNotRollAStoredStampOver(): void
    {
        $history = self::bare(HistorySentence::class);
        (new \ReflectionProperty(HistorySentence::class, 'timezone'))->setValue($history, 'UTC');
        self::assertNull($history->when('2027-02-30 10:00:00'));
        self::assertNull($history->when('2027-12-32 10:00:00'));
        self::assertNull($history->when('2027-01-05 25:00:00'));
        self::assertSame('01/05/2027 10:30 AM', $history->when('2027-01-05 10:30:00'));
    }

    /** @return iterable<string, array{?string, ?string, bool}> */
    public static function appointmentTimes(): iterable
    {
        yield 'real, inside the limit' => ['2027-01-05 10:00:00', '2027-01-05 11:00:00', false];
        yield 'real, over a day' => ['2027-01-05 10:00:00', '2027-01-07 10:00:00', true];
        // Rolled over, Dec 32 10:00 is Jan 1 10:00 and 25:00 is the next day at 01:00: a duration was
        // judged (and a violation worded about it) on text that is no time at all. Now no interval is
        // judged; the format constraint on the field is what refuses the text.
        yield 'start Dec 32' => ['2027-12-32 10:00:00', '2028-01-03 10:00:00', false];
        yield 'end hour 25' => ['2027-01-05 10:00:00', '2027-01-07 25:00:00', false];
    }

    #[DataProvider('appointmentTimes')]
    public function testAppointmentDurationIsOnlyJudgedOnRealTimes(?string $start, ?string $end, bool $violates): void
    {
        $data = new AppointmentData();
        $data->type = 'repair';
        $data->vehicleId = '1';
        $data->start = $start;
        $data->end = $end;

        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->method('atPath')->willReturnSelf();
        $builder->expects($violates ? self::once() : self::never())->method('addViolation');
        $context = $this->createStub(ExecutionContextInterface::class);
        $context->method('buildViolation')->willReturn($builder);

        $data->validateRules($context);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function newsDates(): iterable
    {
        yield 'real' => ['2027-12-31', true];
        yield 'Dec 32' => ['2027-12-32', false];
        yield 'Feb 30' => ['2027-02-30', false];
        yield 'garbage' => ['abc', false];
    }

    #[DataProvider('newsDates')]
    public function testNewsPostPublishedDate(string $text, bool $ok): void
    {
        $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
        $builder->method('atPath')->willReturnSelf();
        $builder->expects($ok ? self::never() : self::once())->method('addViolation');
        $context = $this->createStub(ExecutionContextInterface::class);
        $context->method('buildViolation')->willReturn($builder);

        $validator = new ValidNewsPostRequestValidator();
        $validator->initialize($context);
        $validator->validate(new \ArrayObject(['title' => 't', 'content' => 'c', 'published_at' => $text]), new ValidNewsPostRequest());
    }

    #[DataProvider('impossible')]
    public function testLegacyCopyNeverStopsOnAnImpossibleStamp(string $text): void
    {
        $copier = self::bare(LegacyTableCopier::class);
        (new \ReflectionProperty(LegacyTableCopier::class, 'legacyZone'))->setValue($copier, new \DateTimeZone('UTC'));

        self::assertSame(['at' => '2027-12-31 10:00:00'], self::call($copier, 'convert', ['at' => '2027-12-31 10:00:00'], ['at']));
        // Years of history are imported in one go: one bad legacy row must not stop the copy.
        self::assertIsArray(self::call($copier, 'convert', ['at' => $text . ' 10:00:00'], ['at']));
    }

    public function testLegacyZeroDateIsNoDateNotYearMinusOne(): void
    {
        $copier = self::bare(LegacyTableCopier::class);
        (new \ReflectionProperty(LegacyTableCopier::class, 'legacyZone'))->setValue($copier, new \DateTimeZone('UTC'));

        self::assertSame(['at' => null], self::call($copier, 'convert', ['at' => '0000-00-00 00:00:00'], ['at']));
        self::assertSame(['at' => null], self::call($copier, 'convert', ['at' => '0000-00-00'], ['at']));
    }

    #[DataProvider('impossible')]
    public function testDimensionalImportTreatsAnImpossibleExpiryAsUnknown(string $text): void
    {
        $provider = self::bare(DimensionalImportProvider::class);
        self::assertNull(self::call($provider, 'rowExpiry', $text));
        self::assertSame('2027-12-31', self::call($provider, 'rowExpiry', '2027-12-31')?->format('Y-m-d'));
        self::assertNotSame(substr($text, 0, 7), self::call($provider, 'expiry', $text)->format('Y-m'));
    }
}
