<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

/**
 * Why a document whose total would go below $0.00 is refused (mockup 8b30420), worded after what
 * took it there: a discount, or (QA #12) negative lines with no discount at all, which used to get
 * the discount message although there was none.
 */
final class BelowZero
{
    public static function message(bool $hasDiscount): string
    {
        return $hasDiscount
            ? "A discount can't be more than the subtotal plus fees: it would take the total below zero."
            : "The total can't go below \$0.00. A negative line (a refund or prepayment) needs at least as much charged beside it.";
    }
}
