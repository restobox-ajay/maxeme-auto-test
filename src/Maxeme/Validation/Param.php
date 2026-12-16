<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Scalar-parameter guard: a request value read where text or a number is expected, with an array (`status[]=x`,
 * `page[]=1`) treated as absent instead of throwing. InputBag::get() answers an array with a 400 BadRequest
 * (an HTML error page to a script that calls response.json()), and a (string) cast of one is a PHP warning.
 *
 * Use string() / int() to read, isMalformed() to tell "not sent" from "sent as something that is not a scalar"
 * and answer that with the screen's own 422.
 */
final class Param
{
    /** The scalar value as a trimmed-free string, or $default when absent or not a scalar. */
    public static function string(InputBag|Request $from, string $name, string $default = ''): string
    {
        $bag = $from instanceof Request ? $from->request : $from;
        $value = $bag->all()[$name] ?? null;

        return is_scalar($value) ? (string) $value : $default;
    }

    /** A whole number, or $default when absent, blank, not a number or not a scalar. */
    public static function int(InputBag $bag, string $name, int $default = 0): int
    {
        $value = $bag->all()[$name] ?? null;
        if (!is_scalar($value)) {
            return $default;
        }
        $int = filter_var(trim((string) $value), \FILTER_VALIDATE_INT);

        return $int === false ? $default : $int;
    }

    /** The largest per-page count a list or log viewer serves, whatever ?limit= asks for (#822). */
    public const MAX_LIMIT = 500;

    /** ?limit=: a whole number from 1 to $max, else $default; 0, negative, huge and arrays all fall back or clamp (#822). */
    public static function limit(InputBag $bag, int $default = 100, int $max = self::MAX_LIMIT): int
    {
        $value = self::int($bag, 'limit', $default);

        return min($max, max(1, $value));
    }

    /** ?page= as a whole number of at least 1 and small enough that (page - 1) * limit cannot overflow an int. */
    public static function page(InputBag $bag, string $name = 'page'): int
    {
        return min(1_000_000_000, max(1, self::int($bag, $name, 1)));
    }

    /** $page clamped to [1, the last page of $total rows at $limit per page]. */
    public static function clampPage(int $page, int $total, int $limit): int
    {
        return max(1, min($page, (int) ceil($total / max(1, $limit))));
    }

    /** True when $name was sent but as an array (or other non-scalar): the caller's cue for a 422. */
    public static function isMalformed(InputBag $bag, string ...$names): bool
    {
        $all = $bag->all();
        foreach ($names as $name) {
            if (isset($all[$name]) && !is_scalar($all[$name])) {
                return true;
            }
        }

        return false;
    }
}
