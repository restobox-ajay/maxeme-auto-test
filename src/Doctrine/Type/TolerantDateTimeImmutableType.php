<?php

declare(strict_types=1);

namespace App\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\Exception\InvalidFormat;

/**
 * `datetime_immutable` that a stored value it cannot read does not turn into a crash (#796's read
 * side). The built-in type throws on a value such as "10000-01-01 05:00:00", which aborts the WHOLE
 * request that hydrates the row, so one poisoned appointment took down the repair order list, edit
 * page, work order, client page and calendar for everyone, until someone fixed the row by hand.
 *
 * The write guard (InputGateSubscriber, RepairOrderWriter) keeps such a value from going in; this is
 * for the one that is already in, or that arrives through an import, a sync or a job that guard never
 * sees. A value that reads fine converts exactly as the built-in type does: only the failure path
 * differs.
 *
 * The fallback is the last storable moment, 9999-12-31 23:59:59, and never null: a non-nullable
 * property (RepairOrder::$createdOn) would TypeError at hydration and only move the crash. The value
 * is reported, never swallowed (error_log and an optional hook), so the row can be found and fixed.
 */
final class TolerantDateTimeImmutableType extends DateTimeImmutableType
{
    public const CLAMPED = '9999-12-31 23:59:59';

    /** @var (callable(string): void)|null */
    private static $onClamp = null;

    /** @param (callable(string): void)|null $hook told of every value that had to be clamped */
    public static function onClamp(?callable $hook): void
    {
        self::$onClamp = $hook;
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        try {
            return parent::convertToPHPValue($value, $platform);
        } catch (InvalidFormat) {
            $text = is_scalar($value) ? (string) $value : get_debug_type($value);
            error_log(sprintf('[doctrine] unreadable datetime "%s" clamped to %s; find and fix the row.', mb_substr($text, 0, 60), self::CLAMPED));
            if (self::$onClamp !== null) {
                (self::$onClamp)($text);
            }

            return new \DateTimeImmutable(self::CLAMPED, new \DateTimeZone(date_default_timezone_get()));
        }
    }
}
