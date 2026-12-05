<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

/**
 * A person's name as shown and printed (QA #41): a Chinese name is family name first with no space
 * (last 陳 + first 志明 → "陳志明"), as Chinese customers and staff expect; any other name is
 * "First Last". Old data mostly keeps the whole Chinese name in the first name ("石先生"), which
 * shows as it is.
 */
final class PersonName
{
    public static function join(?string $first, ?string $last): string
    {
        $first = trim((string) $first);
        $last = trim((string) $last);
        if ($first !== '' && $last !== '' && preg_match('/\p{Han}/u', $first . $last) === 1) {
            return $last . $first;
        }

        return trim($first . ' ' . $last);
    }
}
