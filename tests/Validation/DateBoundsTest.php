<?php

declare(strict_types=1);

namespace App\Tests\Validation;

use App\Validation\DateBounds;
use App\Validation\MaxInterval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateBoundsTest extends TestCase
{
    private const TODAY = '2026-12-16 12:00:00';

    private function tight(): DateBounds
    {
        return DateBounds::tight(new \DateTimeImmutable(self::TODAY, new \DateTimeZone('UTC')));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function tightCases(): iterable
    {
        yield 'first instant of 2000' => ['2000-01-01 00:00:00', true];
        yield 'last second of 1999' => ['1999-12-31 23:59:59', false];
        yield 'now' => ['2026-12-16T12:00', true];
        yield 'today + 7 years, last second' => ['2033-12-16 23:59:59', true];
        yield 'today + 7 years + 1 day' => ['2033-12-17 00:00:00', false];
        yield 'the live bug start' => ['9999-12-31 23:00:00', false];
        yield 'year 10000' => ['10000-01-01 05:00:00', false];
        yield 'date only, inside' => ['2027-01-01', true];
        yield 'not a date at all' => ['next tuesday', false];
    }

    #[DataProvider('tightCases')]
    public function testTightRange(string $value, bool $expected): void
    {
        self::assertSame($expected, $this->tight()->containsString($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function looseCases(): iterable
    {
        yield '2019 report filter' => ['2019-01-01', true];
        yield '1970 founder birthday' => ['1970-05-05', true];
        yield 'first day of 1900' => ['1900-01-01 00:00:00', true];
        yield 'last of 1899' => ['1899-12-31 23:59:59', false];
        yield 'last second of 9999' => ['9999-12-31 23:59:59', true];
        yield 'year 10000' => ['10000-01-01', false];
        yield 'six digit year' => ['100000-01-01', false];
    }

    #[DataProvider('looseCases')]
    public function testLooseRange(string $value, bool $expected): void
    {
        self::assertSame($expected, DateBounds::loose()->containsString($value));
    }

    public function testLooseIsWiderThanTight(): void
    {
        self::assertTrue(DateBounds::loose()->containsString('2019-06-01'));
        self::assertTrue(DateBounds::tight(new \DateTimeImmutable('2026-12-16'))->containsString('2019-06-01'));
        self::assertFalse(DateBounds::tight(new \DateTimeImmutable('2026-12-16'))->containsString('1999-06-01'));
        self::assertTrue(DateBounds::loose()->containsString('1999-06-01'));
    }

    public function testLooksLikeDate(): void
    {
        self::assertTrue(DateBounds::looksLikeDate('10000-01-01 05:00:00'));
        self::assertTrue(DateBounds::looksLikeDate('2026-09-24T15:00'));
        self::assertFalse(DateBounds::looksLikeDate('2026-9-24'));
        self::assertFalse(DateBounds::looksLikeDate('12345'));
        self::assertFalse(DateBounds::looksLikeDate('2026-09-24 and more'));
    }

    public function testAssertWithinRejectsADerivedEndInYear10000(): void
    {
        $start = new \DateTimeImmutable('9999-12-31 23:00:00', new \DateTimeZone('UTC'));
        $end = $start->add(new \DateInterval('PT7200S'));
        self::assertSame('10000', $end->format('Y'));

        $this->expectException(\DomainException::class);
        DateBounds::loose()->assertWithin($end, 'appointment end');
    }

    public function testAssertWithinAcceptsANormalEnd(): void
    {
        $this->tight()->assertWithin(new \DateTimeImmutable('2026-12-20 11:00:00'), 'appointment end');
        $this->expectNotToPerformAssertions();
    }

    public function testAppointmentIntervalIsHalfAnHourToADay(): void
    {
        $interval = MaxInterval::appointment();
        self::assertFalse($interval->allows(1799));
        self::assertTrue($interval->allows(1800));
        self::assertTrue($interval->allows(86400));
        self::assertFalse($interval->allows(86401));
        self::assertTrue($interval->allowsHours('1.5'));
        self::assertFalse($interval->allowsHours('25'));
        self::assertFalse($interval->allowsHours('abc'));
    }
}
