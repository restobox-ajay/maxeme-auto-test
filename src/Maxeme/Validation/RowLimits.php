<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

/**
 * How many repeated rows one save accepts, and the check that PHP did not quietly drop part of the
 * form. A form with more rows is refused loudly, never half saved.
 *
 * PHP stops reading a request's fields at max_input_vars (1000 unless the server says otherwise) and
 * discards the rest with only a warning in the log: a save of 150 services then "succeeded" with 139 of
 * them, and the missing fields (the GST / PST rates, posted last) made a false "enter the GST rate"
 * error. truncated() sees that from the request itself, so nothing else has to guess.
 */
final class RowLimits
{
    /** Services on one repair order. */
    public const SERVICES = 60;
    /** Lines inside one service. */
    public const LINES_PER_SERVICE = 20;
    /** Custom fees and discounts on one repair order. */
    public const CHARGES = 30;
    /** Appointments on one repair order. */
    public const APPOINTMENTS = 20;

    /** How many fields a posted (nested) array holds, counted as PHP counts them against max_input_vars. */
    public static function fieldCount(array $posted): int
    {
        $count = 0;
        array_walk_recursive($posted, static function () use (&$count): void {
            ++$count;
        });

        return $count;
    }

    /**
     * Whether the request has as many fields as the server reads at most, so what arrived is probably
     * only the front of what was sent. $limit is max_input_vars unless a caller (a test) names one.
     */
    public static function truncated(array $posted, ?int $limit = null): bool
    {
        $limit ??= (int) ini_get('max_input_vars');

        return $limit > 0 && self::fieldCount($posted) >= $limit;
    }

    /** The refusal for a form with too many fields, or null. */
    public static function truncationMessage(array $posted, ?int $limit = null): ?string
    {
        if (!self::truncated($posted, $limit)) {
            return null;
        }

        return sprintf(
            'This page sent more fields than the server reads (%d), so part of it would have been lost. Nothing was saved. Remove some services or lines and save again.',
            $limit ?? (int) ini_get('max_input_vars'),
        );
    }

    /** "A repair order has at most 60 services (75 sent). Nothing was saved.", or null when $count fits. */
    public static function overflowMessage(string $what, int $count, int $max): ?string
    {
        return $count > $max
            ? sprintf('A repair order has at most %d %s (%d were sent). Nothing was saved. Remove some and save again.', $max, $what, $count)
            : null;
    }
}
