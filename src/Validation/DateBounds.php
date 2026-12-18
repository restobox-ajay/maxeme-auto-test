<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * THE one date-range helper (the #796/#818/#832 cluster). A date the database can store but Doctrine
 * cannot read back (year 10000 and beyond) turns every page that lists the row into an HTTP 500, so
 * a date is checked against a range at the front gate (App\EventSubscriber\InputGateSubscriber), in
 * the DTO constraint (ValidDateRange) and again where a derived date is persisted (RepairOrderWriter).
 *
 * One class, two configured ranges:
 *  - tight(): 2000-01-01 .. today + 7 years, for scheduling fields (the shop did not exist earlier,
 *    and nothing is booked further ahead);
 *  - loose(): 1900-01-01 .. 9999-12-31, the storable bound, the default for every other date so a
 *    report filter or a backdated invoice/payment date is never false-rejected.
 *
 * Works on the text as well as on DateTime objects: PHP's own parsing cannot be trusted to hold a
 * five-digit year, so a string is compared by its components, never by building a DateTime first.
 */
final class DateBounds
{
    /** A date or date-time as a form, query string or API posts it ("2026-09-24", "2026-09-24T15:00", "2026-09-24 15:00:00"). */
    private const SHAPE = '/^(\d{4,})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2}))?)?$/';

    private function __construct(
        private readonly string $minKey,
        private readonly string $maxKey,
        private readonly string $label,
    ) {
    }

    /** 2000-01-01 00:00:00 to today + 7 years, for scheduling fields. */
    public static function tight(?\DateTimeImmutable $today = null): self
    {
        $today ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return new self(self::key(2000, 1, 1, 0, 0, 0), self::key((int) $today->format('Y') + 7, (int) $today->format('n'), (int) $today->format('j'), 23, 59, 59), 'tight');
    }

    /** 1900-01-01 to 9999-12-31 23:59:59: anything the database can hold and Doctrine can read back. */
    public static function loose(): self
    {
        return new self(self::key(1900, 1, 1, 0, 0, 0), self::key(9999, 12, 31, 23, 59, 59), 'loose');
    }

    public function label(): string
    {
        return $this->label;
    }

    /**
     * A typed date for a column Doctrine has to read back (#918: a lot saved with year 0 became
     * "-0001-11-30" and every page that listed lots then answered 500). Only YYYY-MM-DD text
     * inside the loose range gets through.
     *
     * @throws \InvalidArgumentException for anything else
     */
    public static function parseStored(string $raw): \DateTimeImmutable
    {
        $raw = trim($raw);
        if (!self::looksLikeDate($raw) || !self::loose()->containsString($raw)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a date between 1900 and 9999.', $raw));
        }

        return new \DateTimeImmutable($raw);
    }

    /** Whether the text looks like a date or date-time at all (a five-digit year included). */
    public static function looksLikeDate(string $value): bool
    {
        return preg_match(self::SHAPE, trim($value)) === 1;
    }

    /**
     * Whether date-shaped text names a day and time that exist: no month 13, no Dec 32 or Feb 30, no
     * 25:00 or minute 61. The range check alone let "2027-12-32" through (it sorts inside the range),
     * and PHP then rolled it over or threw deeper down (#930).
     */
    public static function isRealDate(string $value): bool
    {
        if (preg_match(self::SHAPE, trim($value), $m) !== 1) {
            return false;
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        [$hour, $minute, $second] = [(int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0)];

        return $year >= 1 && checkdate($month, $day, $year) && $hour <= 23 && $minute <= 59 && $second <= 59;
    }

    /** Whether the text is a real date or date-time inside the range; false for text that is not one. */
    public function containsString(string $value): bool
    {
        $key = self::keyOf($value);

        return $key !== null && $key >= $this->minKey && $key <= $this->maxKey;
    }

    public function contains(\DateTimeInterface $date): bool
    {
        return $this->containsString($date->format('Y-m-d H:i:s'));
    }

    /**
     * The backstop for a date worked out in code (a start plus a duration), which no request gate
     * can see: imports, syncs and jobs reach it too.
     *
     * @throws \DomainException when the date is outside the range
     */
    public function assertWithin(\DateTimeInterface $date, string $what): void
    {
        if (!$this->contains($date)) {
            throw new \DomainException(sprintf('The %s (%s) is outside the allowed range of dates.', $what, $date->format('Y-m-d H:i:s')));
        }
    }

    public function message(): string
    {
        return sprintf('Enter a date between %s and %s.', self::shown($this->minKey), self::shown($this->maxKey));
    }

    /** #920: the key's year is zero-padded to six digits for sorting; show a plain YYYY-MM-DD. */
    private static function shown(string $key): string
    {
        $dash = (int) strpos($key, '-');

        return sprintf('%04d%s', (int) substr($key, 0, $dash), substr($key, $dash, 6));
    }

    /** A sortable "YYYYYY-MM-DD HH:MM:SS" key, the year zero-padded so a long year sorts after a short one. */
    private static function keyOf(string $value): ?string
    {
        if (!self::isRealDate($value) || preg_match(self::SHAPE, trim($value), $m) !== 1) {
            return null;
        }

        return self::key((int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
    }

    private static function key(int $year, int $month, int $day, int $hour, int $minute, int $second): string
    {
        return sprintf('%09d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }
}
