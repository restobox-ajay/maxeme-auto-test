<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * THE one duration helper: a per-context maximum length of time, so adding it to a start can never
 * carry a date out of range. Deliberately NOT one global cap: a reminder works in months and a
 * warranty or payment term runs longer still, so each context names its own maximum here.
 */
final class MaxInterval
{
    /** An appointment is half an hour to a day (AppointmentData, RepairOrderAppointmentData). */
    public const APPOINTMENT_MIN_SECONDS = 1800;
    public const APPOINTMENT_MAX_SECONDS = 86400;

    private function __construct(
        private readonly int $minSeconds,
        private readonly int $maxSeconds,
    ) {
    }

    public static function appointment(): self
    {
        return new self(self::APPOINTMENT_MIN_SECONDS, self::APPOINTMENT_MAX_SECONDS);
    }

    public function allows(int $seconds): bool
    {
        return $seconds >= $this->minSeconds && $seconds <= $this->maxSeconds;
    }

    /** Whether a duration in hours, as posted ("1.5"), is allowed; false for anything that is not a number. */
    public function allowsHours(string $hours): bool
    {
        return preg_match('/^\d+(\.\d+)?$/', trim($hours)) === 1 && $this->allows((int) round((float) $hours * 3600));
    }

    /** @throws \DomainException when the length is outside the maximum */
    public function assertAllows(int $seconds, string $what): void
    {
        if (!$this->allows($seconds)) {
            throw new \DomainException(sprintf('The %s (%d seconds) is outside the allowed length.', $what, $seconds));
        }
    }
}
