<?php

declare(strict_types=1);

namespace App\Maxeme\Schedule;

use App\Service\AppSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The appointment calendar's working day (`maxeme.schedule`) in the shop's timezone (core's
 * `timezone` setting), and the conversions between shop-local calendar times and the UTC times
 * the database stores.
 */
final class ScheduleSettings
{
    public readonly string $dayStart;
    public readonly string $dayEnd;
    public readonly int $slotMinutes;
    public readonly int $busySlotCount;
    public readonly float $defaultDurationHours;

    /** @param array{day_start: string, day_end: string, slot_minutes: int, busy_slot_count: int, default_duration_hours: int|float} $schedule */
    public function __construct(
        #[Autowire(param: 'maxeme.schedule')]
        array $schedule,
        private readonly AppSettings $appSettings,
    ) {
        $this->dayStart = $schedule['day_start'];
        $this->dayEnd = $schedule['day_end'];
        $this->slotMinutes = (int) $schedule['slot_minutes'];
        $this->busySlotCount = (int) $schedule['busy_slot_count'];
        $this->defaultDurationHours = (float) $schedule['default_duration_hours'];
    }

    public function timezone(): \DateTimeZone
    {
        return $this->appSettings->timezone();
    }

    /**
     * #930: $text as a real calendar day, or null. createFromFormat() accepts overflow ("2027-12-32" becomes
     * 2028-01-01), so the parsed date is formatted back and must equal the text: only a real day with a
     * four-digit year passes.
     */
    public static function realDate(string $text): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $date !== false && $date->format('Y-m-d') === $text ? $text : null;
    }

    /** #930: "2027-03-14 09:15" (or with a "T", or seconds) as "Y-m-d H:i:s" when it is a real day and a real time (00:00-23:59:59), else null. */
    public static function realDateTime(string $text): ?string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', trim($text), $m) !== 1 || self::realDate($m[1]) === null) {
            return null;
        }
        $second = (int) ($m[4] ?? 0);

        return (int) $m[2] <= 23 && (int) $m[3] <= 59 && $second <= 59 ? sprintf('%s %02d:%02d:%02d', $m[1], $m[2], $m[3], $second) : null;
    }

    /** A calendar time ("2026-10-02 09:00:00" or ISO 8601, shop time unless it carries an offset) in UTC. */
    public function toUtc(string $localTime): \DateTimeImmutable
    {
        try {
            $time = new \DateTimeImmutable($localTime, $this->timezone());
        } catch (\Exception) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a date and time.', $localTime));
        }

        return $time->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The shop's wall-clock time now, without an offset ("2026-11-22T23:15:00"): the calendars run in
     * timeZone 'UTC' on shop times, so this is their "now" (today's date, the today button).
     */
    public function nowWallClock(): string
    {
        return $this->toLocal(new \DateTimeImmutable())->format('Y-m-d\TH:i:s');
    }

    /** A stored (UTC) time as shop time. */
    public function toLocal(\DateTimeImmutable $time): \DateTimeImmutable
    {
        return $time->setTimezone($this->timezone());
    }

    /** Midnight at the start of $date (Y-m-d, shop time), in UTC. */
    public function dayStartsAt(string $date): \DateTimeImmutable
    {
        if (self::realDate($date) === null) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a date.', $date));
        }

        return $this->toUtc($date . ' 00:00:00');
    }
}
