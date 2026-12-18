<?php

declare(strict_types=1);

namespace App\Tests\Validation;

use App\Validation\StrictDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** #930: no parse of text may roll an impossible date over or throw. */
final class StrictDateTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function impossibleDates(): iterable
    {
        yield 'Dec 32' => ['2027-12-32'];
        yield 'Feb 30' => ['2027-02-30'];
        yield 'Feb 29 in a common year' => ['2027-02-29'];
        yield 'Feb 29 in 1900, not a leap year' => ['1900-02-29'];
        yield 'Apr 31' => ['2027-04-31'];
        yield 'month 13' => ['2027-13-01'];
        yield 'month 0' => ['2027-00-10'];
        yield 'day 0' => ['2027-05-00'];
        yield 'letters' => ['abc'];
        yield 'empty' => [''];
        yield 'trailing junk' => ['2027-12-31 junk'];
        yield 'trailing time' => ['2027-12-31 10:00'];
        yield 'five-digit year' => ['10000-01-01'];
        yield 'unpadded' => ['2027-1-5'];
        yield 'leading junk' => [' x2027-12-31'];
    }

    #[DataProvider('impossibleDates')]
    public function testDateRefusesWhatCreateFromFormatWouldRoll(string $text): void
    {
        self::assertNull(StrictDate::date($text));
        self::assertFalse(StrictDate::isDate($text));
    }

    /** @return iterable<string, array{string}> */
    public static function realDates(): iterable
    {
        yield 'ordinary' => ['2027-12-31'];
        yield 'leap day 2028' => ['2028-02-29'];
        yield 'leap day 2000 (divisible by 400)' => ['2000-02-29'];
        yield 'first day of range' => ['1900-01-01'];
        yield 'last day of range' => ['9999-12-31'];
        yield 'year 1' => ['0001-01-01'];
    }

    #[DataProvider('realDates')]
    public function testDateAcceptsRealOnes(string $text): void
    {
        $date = StrictDate::date($text);
        self::assertNotNull($date);
        self::assertSame($text, $date->format('Y-m-d'));
        self::assertSame('00:00:00', $date->format('H:i:s'), 'date() reads midnight, never "now"');
    }

    public function testDateKeepsTheZone(): void
    {
        $date = StrictDate::date('2027-06-01', new \DateTimeZone('America/Vancouver'));
        self::assertSame('America/Vancouver', $date?->getTimezone()->getName());
    }

    /** @return iterable<string, array{string}> */
    public static function impossibleTimes(): iterable
    {
        yield 'hour 25' => ['2027-01-05 25:00:00'];
        yield 'hour 24' => ['2027-01-05 24:00:00'];
        yield 'minute 60' => ['2027-01-05 10:60:00'];
        yield 'second 60' => ['2027-01-05 10:00:60'];
        yield 'Dec 32 with a time' => ['2027-12-32 10:00:00'];
        yield 'missing seconds' => ['2027-01-05 10:00'];
        yield 'T separator' => ['2027-01-05T10:00:00'];
        yield 'trailing junk' => ['2027-01-05 10:00:00x'];
        yield 'five-digit year' => ['10000-01-05 10:00:00'];
    }

    #[DataProvider('impossibleTimes')]
    public function testDateTimeRefusesImpossibleTimes(string $text): void
    {
        self::assertNull(StrictDate::dateTime($text));
    }

    public function testDateTimeAcceptsRealOnes(): void
    {
        self::assertSame('2028-02-29 23:59:59', StrictDate::dateTime('2028-02-29 23:59:59')?->format('Y-m-d H:i:s'));
        self::assertSame('2027-01-05 00:00:00', StrictDate::dateTime('2027-01-05 00:00:00')?->format('Y-m-d H:i:s'));
    }

    public function testDaylightSavingDoesNotMatter(): void
    {
        // 02:30 on the spring-forward day does not exist in Vancouver; the text is still a real wall-clock
        // reading to PHP (it shifts, and reports no warning), so the parser does not turn it into a null.
        $zone = new \DateTimeZone('America/Vancouver');
        self::assertNotNull(StrictDate::dateTime('2027-03-14 01:30:00', $zone));
        self::assertNotNull(StrictDate::dateTime('2027-11-07 01:30:00', $zone));
    }

    public function testParseWithACustomFormatRoundTrips(): void
    {
        self::assertNotNull(StrictDate::parse('12/31/2027', 'm/d/Y|'));
        self::assertNull(StrictDate::parse('02/30/2027', 'm/d/Y|'));
        self::assertNull(StrictDate::parse('13/01/2027', 'm/d/Y|'));
        self::assertNull(StrictDate::parse('1/5/2027', 'm/d/Y|'), 'a format that prints two digits is read as two digits');
        self::assertNotNull(StrictDate::parse('1/5/2027', 'n/j/Y|'));
    }

    public function testRoundTripCanBeSwitchedOffButOverflowStillRefused(): void
    {
        self::assertNotNull(StrictDate::parse('01/05/2027 10:30 AM', 'm/d/Y h:i a', null, false));
        self::assertNull(StrictDate::parse('01/05/2027 10:30 AM', 'm/d/Y h:i a'), 'the printed form is lower case');
        self::assertNull(StrictDate::parse('02/30/2027 10:30 am', 'm/d/Y h:i a', null, false));
        self::assertNull(StrictDate::parse('01/05/2027 13:30 am', 'm/d/Y h:i a', null, false));
    }

    public function testParseDoesNotLeaveALastErrorsFalsePositiveBehind(): void
    {
        self::assertNull(StrictDate::date('2027-12-32'));
        self::assertNotNull(StrictDate::date('2027-12-31'), 'a bad parse must not poison the next call');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function looseCases(): iterable
    {
        yield 'iso' => ['2027-12-31', '2027-12-31'];
        yield 'us slash' => ['12/31/2027', '2027-12-31'];
        yield 'unpadded us' => ['1/5/2027', '2027-01-05'];
        yield 'iso with time' => ['2027-12-31 10:30', '2027-12-31'];
        yield 'iso T' => ['2027-12-31T10:30:15', '2027-12-31'];
        yield 'free text' => ['Jan 5 2027', '2027-01-05'];
        yield 'padded by spaces' => ['  2027-12-31 ', '2027-12-31'];
        yield 'Dec 32' => ['2027-12-32', null];
        yield 'Feb 30' => ['2027-02-30', null];
        yield 'Feb 30 slash' => ['02/30/2027', null];
        yield 'Feb 30 free text' => ['February 30 2027', null];
        yield 'hour 25' => ['2027-01-05 25:00', null];
        yield 'garbage' => ['abc', null];
        yield 'empty' => ['', null];
        yield 'five-digit year' => ['10000-01-01', null];
        yield 'six-digit year slash' => ['01/05/100000', null];
        yield 'year before 1900' => ['1899-12-31', null];
        yield 'zero date' => ['0000-00-00', null];
    }

    #[DataProvider('looseCases')]
    public function testParseLoose(string $text, ?string $day): void
    {
        self::assertSame($day, StrictDate::parseLoose($text)?->format('Y-m-d'));
    }

    public function testParseLooseWithoutFreeTextOnlyTakesTheListedFormats(): void
    {
        self::assertNull(StrictDate::parseLoose('Jan 5 2027', ['!Y-m-d'], null, false));
        self::assertNotNull(StrictDate::parseLoose('2027-01-05', ['!Y-m-d'], null, false));
        self::assertNull(StrictDate::parseLoose('2027-02-30', ['!Y-m-d'], null, false));
    }

    public function testParseLooseRelativeWordsKeepWorking(): void
    {
        self::assertNotNull(StrictDate::parseLoose('tomorrow'));
        self::assertNotNull(StrictDate::parseLoose('today'));
    }
}
