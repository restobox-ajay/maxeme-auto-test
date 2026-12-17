<?php

declare(strict_types=1);

namespace App\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateImmutableType;
use Doctrine\DBAL\Types\Exception\InvalidFormat;

/**
 * `date_immutable` that a stored value it cannot read does not turn into a crash, the same as
 * TolerantDateTimeImmutableType does for datetimes (#903). A lot saved with the date "-0001-11-30" made every page
 * that listed lots answer 500 (#918); a date column had no such protection.
 *
 * The fallback is 9999-12-31, never null (a non-nullable property would only move the crash), and the value is
 * reported through error_log so the row can be found and fixed.
 */
final class TolerantDateImmutableType extends DateImmutableType
{
    public const CLAMPED = '9999-12-31';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?\DateTimeImmutable
    {
        try {
            return parent::convertToPHPValue($value, $platform);
        } catch (InvalidFormat) {
            $text = is_scalar($value) ? (string) $value : get_debug_type($value);
            error_log(sprintf('[doctrine] unreadable date "%s" clamped to %s; find and fix the row.', mb_substr($text, 0, 60), self::CLAMPED));

            return new \DateTimeImmutable(self::CLAMPED, new \DateTimeZone(date_default_timezone_get()));
        }
    }
}
