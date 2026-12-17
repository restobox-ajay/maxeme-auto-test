<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Schedule;

use App\Maxeme\Schedule\ScheduleSettings;
use App\Tests\Maxeme\Concurrency\ConcurrencyTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** #930: an impossible day or time on the calendar JSON feeds and the list view is treated as unreadable (clean answer), never a 500. */
final class ImpossibleDatesTest extends ConcurrencyTestCase
{
    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function days(): iterable
    {
        yield 'real' => ['2027-12-31', '2027-12-31'];
        yield 'leap day' => ['2028-02-29', '2028-02-29'];
        yield 'day 32' => ['2027-12-32', null];
        yield 'month 13' => ['2027-13-45', null];
        yield 'not a leap year' => ['2027-02-29', null];
        yield 'april 31' => ['2027-04-31', null];
        yield 'text' => ['abc', null];
        yield 'five digit year' => ['99999-01-01', null];
        yield 'unpadded' => ['2027-1-1', null];
        yield 'with time' => ['2027-01-01 00:00', null];
    }

    #[DataProvider('days')]
    public function testRealDateKeepsARealDayAndRejectsEverythingElse(string $text, ?string $expected): void
    {
        self::assertSame($expected, ScheduleSettings::realDate($text));
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function times(): iterable
    {
        yield 'real' => ['2027-03-14 09:15', true];
        yield 'iso' => ['2027-03-14T09:15:30', true];
        yield 'end of day' => ['2027-03-14 23:59', true];
        yield 'hour 25' => ['2027-03-14 25:00', false];
        yield 'minute 61' => ['2027-03-14 10:61', false];
        yield 'second 61' => ['2027-03-14 10:10:61', false];
        yield 'day 32' => ['2027-12-32 09:00', false];
        yield 'bare time' => ['10:61', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('times')]
    public function testRealDateTime(string $text, bool $real): void
    {
        self::assertSame($real, ScheduleSettings::realDateTime($text) !== null);
    }

    /** @return iterable<string, array{0: string}> */
    public static function badUrls(): iterable
    {
        yield 'slots day 32' => ['/admin/appointments/slots?date=2027-12-32'];
        yield 'slots month 13' => ['/admin/appointments/slots?date=2027-13-45'];
        yield 'slots text' => ['/admin/appointments/slots?date=abc'];
        yield 'slot hour 25' => ['/admin/appointments/slot?at=2027-03-14%2025:00'];
        yield 'slot minute 61' => ['/admin/appointments/slot?at=2027-03-14%2010:61'];
        yield 'slot bare' => ['/admin/appointments/slot?at=10:61'];
        yield 'slot text' => ['/admin/appointments/slot?at=abc'];
        yield 'list day' => ['/admin/appointments?view=list&day=2027-13-45'];
        yield 'list day 32' => ['/admin/appointments?view=list&day=2027-12-32'];
        yield 'feed' => ['/admin/appointments/feed?start=2027-12-32&end=2027-13-45'];
        yield 'days' => ['/admin/appointments/days?start=2027-02-30&end=2027-03-01'];
    }

    #[DataProvider('badUrls')]
    public function testImpossibleDatesAnswerCleanlyNotWith500(string $url): void
    {
        $this->browser->request('GET', $url);

        self::assertLessThan(500, $this->browser->getResponse()->getStatusCode(), $url);
    }

    /** Defence in depth beneath the controller (and beneath any front gate): the calendar itself never throws on an impossible day or time. */
    public function testTheCalendarTreatsImpossibleInputAsUnreadable(): void
    {
        $calendar = self::getContainer()->get(\App\Maxeme\Schedule\ScheduleCalendar::class);

        self::assertSame([], $calendar->slotAppointments('2027-03-14 25:00'));
        self::assertSame([], $calendar->slotAppointments('2027-03-14 10:61'));
        self::assertSame([], $calendar->slotAppointments('2027-12-32 09:00'));
        self::assertSame([], $calendar->slotAppointments('10:61'));
        self::assertIsArray($calendar->slotAppointments('2027-03-14 09:00'));
        self::assertNotEmpty($calendar->slotCounts('2027-12-32'), 'falls back to today like date=abc');
        self::assertIsArray($calendar->dayCounts('2027-13-45', '2027-12-32'));
        self::assertIsArray($calendar->events('2027-13-45', '2027-12-32'));
    }
}
