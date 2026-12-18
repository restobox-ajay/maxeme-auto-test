<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

/**
 * Why a discount is refused (mockup 8b30420): it can't be more than the positive work it comes off.
 * A total that is negative only because of negative lines (a refund, a prepayment) is allowed (#632,
 * and #862: a negative invoice is not a bug), so this is only ever about a discount.
 */
final class BelowZero
{
    public static function message(): string
    {
        return "A discount can't be more than the subtotal plus fees: it would take the total below zero.";
    }
}
