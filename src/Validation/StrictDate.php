<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * THE strict date/time parser (#930 sweep). PHP's createFromFormat() accepts text that is not a
 * date: "2027-12-32" becomes January 1st, "2027-02-30" becomes March 2nd, "2027-01-05 25:00"
 * becomes the next day at 01:00, and the warning that says so is only visible in getLastErrors().
 * `new DateTimeImmutable($text)` is no better: some impossible dates throw (a 500 when nobody
 * catches it) and others roll over without a sound ("2027-02-30"), and "10000-01-01" is read as
 * the year 2000 at 10:00.
 *
 * Every parse of text that somebody typed, posted, imported or stored goes through here. A null
 * answer means "not a real date in that shape": the caller treats it the way it already treats
 * unreadable input (a validation message, a 422, a default, the filter ignored), never as an
 * exception and never as the date next door.
 *
 * DateBounds answers "is this date in range"; this class answers "is this a date at all". They are
 * independent: use both where the range matters.
 */
final class StrictDate
{
    /** Years outside this window are refused by parseLoose(): the database cannot store them back (see DateBounds). */
    private const MIN_YEAR = 1900;
    private const MAX_YEAR = 9999;

    /** The shapes a person plausibly types into a date box (US month first; anything else goes through PHP's own reading, as it always did). */
    public const LOOSE_FORMATS = ['!Y-m-d', '!m/d/Y', '!Y-m-d H:i', '!Y-m-d H:i:s', '!Y-m-d\TH:i', '!Y-m-d\TH:i:s'];

    /**
     * The date in exactly that format, or null: createFromFormat() must succeed, report no warning
     * and no error (an overflow is a warning), and formatting the result back must give the input
     * (which refuses "2027-1-5" for "Y-m-d", trailing junk and a five-digit year).
     *
     * Pass a "!" or "|" in the format when the time of day must be midnight rather than "now".
     * $roundTrip = false skips the formatting comparison for formats that read more than they
     * print (a 12-hour clock with "AM" or "am", a single-digit month); overflow is still refused.
     */
    public static function parse(string $value, string $format, ?\DateTimeZone $timezone = null, bool $roundTrip = true): ?\DateTimeImmutable
    {
        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat($format, $value, $timezone);
        if ($parsed === false || !self::clean() || ($roundTrip && $parsed->format(str_replace(['!', '|'], '', $format)) !== $value)) {
            return null;
        }

        return $parsed;
    }

    /** A calendar date "Y-m-d" at midnight in the zone (default: PHP's), or null. */
    public static function date(string $value, ?\DateTimeZone $timezone = null): ?\DateTimeImmutable
    {
        return self::parse(trim($value), '!Y-m-d', $timezone);
    }

    /** A "Y-m-d H:i:s" moment in the zone, or null. */
    public static function dateTime(string $value, ?\DateTimeZone $timezone = null): ?\DateTimeImmutable
    {
        return self::parse(trim($value), '!Y-m-d H:i:s', $timezone);
    }

    /**
     * For free-text boxes that have always taken more than one shape: the first of $formats that
     * parses without warning (no round-trip comparison, so "1/5/2027" is fine for "n/j/Y"), then,
     * unless $freeText is false, PHP's own reading ("Jan 5 2027", "tomorrow") provided date_parse()
     * finds nothing wrong with it. A rollover, an impossible time, a run of five digits or a year
     * outside 1900..9999 is null in every case.
     *
     * @param list<string> $formats
     */
    public static function parseLoose(string $value, array $formats = self::LOOSE_FORMATS, ?\DateTimeZone $timezone = null, bool $freeText = true): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '' || preg_match('/\d{5,}/', $value) === 1) {
            return null;
        }

        foreach ($formats as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value, $timezone);
            if ($parsed !== false && self::clean()) {
                return self::inYearRange($parsed);
            }
        }
        if (!$freeText) {
            return null;
        }

        $report = date_parse($value);
        if ($report['error_count'] > 0 || $report['warning_count'] > 0) {
            return null;
        }
        try {
            return self::inYearRange(new \DateTimeImmutable($value, $timezone));
        } catch (\Exception) {
            return null;
        }
    }

    /** Whether the text is a real "Y-m-d" calendar date (no object needed). */
    public static function isDate(string $value): bool
    {
        return self::date($value) !== null;
    }

    private static function clean(): bool
    {
        $errors = \DateTimeImmutable::getLastErrors();

        return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
    }

    private static function inYearRange(\DateTimeImmutable $date): ?\DateTimeImmutable
    {
        $year = (int) $date->format('Y');

        return $year >= self::MIN_YEAR && $year <= self::MAX_YEAR ? $date : null;
    }
}
