<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

use App\Maxeme\Validation\Param;
use Symfony\Component\HttpFoundation\Request;

/**
 * A report's From and To (shop dates, whole days, both included), as its filter posts them
 * (?from=2026-10-01&to=2026-10-03). The preset dropdown only fills those two in the browser; the
 * report reads nothing else. Today when a date is blank or not a date (a page may default From
 * further back).
 */
final class ReportPeriod
{
    private const FORMAT = 'Y-m-d';

    /**
     * @param ?string $notice QA 667: what was changed from the dates asked for (swapped, or not a date),
     *                        shown above the report so nobody reads another period's totals unawares
     */
    private function __construct(
        public readonly \DateTimeImmutable $from,
        public readonly \DateTimeImmutable $to,
        public readonly ?string $notice = null,
    ) {
    }

    /** @param string $defaultFrom when From is blank, e.g. '-29 days' (Today otherwise) */
    public static function fromRequest(Request $request, \DateTimeZone $timezone, string $defaultFrom = 'today'): self
    {
        $today = new \DateTimeImmutable('today', $timezone);
        // Param::string(): `from[]=x` is ignored (the default period), not a 400 (#826).
        $fromText = trim(Param::string($request->query, 'from'));
        $toText = trim(Param::string($request->query, 'to'));
        $from = self::date($fromText, $timezone);
        $to = self::date($toText, $timezone);
        $notices = [];
        if ($fromText !== '' && $from === null) {
            $notices[] = sprintf('From "%s" is not a date, so the default start is used.', mb_substr($fromText, 0, 20));
        }
        if ($toText !== '' && $to === null) {
            $notices[] = sprintf('To "%s" is not a date, so today is used.', mb_substr($toText, 0, 20));
        }
        $from ??= $today->modify($defaultFrom);
        $to ??= $today;
        if ($to < $from) {
            $notices[] = sprintf('From was after To, so they were swapped: showing %s to %s.', $to->format(self::FORMAT), $from->format(self::FORMAT));
            [$from, $to] = [$to, $from];
        }

        return new self($from, $to, $notices !== [] ? implode(' ', $notices) : null);
    }

    /**
     * A report's default period (mockup 8b30420): $defaultFrom to today unless the filter says
     * otherwise; when nothing is that recent, the month of the newest record ($latestUtc), so the page
     * never opens empty.
     */
    public static function withFallback(Request $request, \DateTimeZone $timezone, string $defaultFrom, ?\DateTimeImmutable $latestUtc): self
    {
        $period = self::fromRequest($request, $timezone, $defaultFrom);
        if ($latestUtc === null || Param::string($request->query, 'from') !== '' || Param::string($request->query, 'to') !== '') {
            return $period;
        }
        $latest = $latestUtc->setTimezone($timezone)->setTime(0, 0);
        if ($latest >= $period->from) {
            return $period;
        }

        return new self($latest->modify('first day of this month'), $latest, $period->notice);
    }

    /** The first instant of From, in UTC. */
    public function startUtc(): \DateTimeImmutable
    {
        return $this->from->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** The last instant of To, in UTC. */
    public function endUtc(): \DateTimeImmutable
    {
        return $this->to->setTime(23, 59, 59)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** @return array{from: string, to: string} the query that shows this period again (and exports it) */
    public function toQuery(): array
    {
        return ['from' => $this->from->format(self::FORMAT), 'to' => $this->to->format(self::FORMAT)];
    }

    /** "2026-10-01_2026-10-03", for an export's filename. */
    public function slug(): string
    {
        return $this->from->format(self::FORMAT) . '_' . $this->to->format(self::FORMAT);
    }

    private static function date(string $value, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, trim($value), $timezone);

        return $date !== false && $date->format(self::FORMAT) === trim($value) ? $date : null;
    }
}
