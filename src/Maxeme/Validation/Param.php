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
