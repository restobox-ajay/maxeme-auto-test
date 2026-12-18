<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

/**
 * Dollar amounts as the decimal strings the database holds ("12.50"), calculated in whole cents so
 * there is no float rounding. Rounding is half up, as the legacy JS roundToTwo() did.
 */
final class Money
{
    public static function toCents(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        return (int) round((float) $amount * 100);
    }

    public static function fromCents(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** An amount with more decimals (core's prices keep 6) to the cent, or null. */
    public static function rounded(?string $amount): ?string
    {
        return $amount !== null ? self::fromCents(self::toCents($amount)) : null;
    }

    /** A line's total: $quantity (may be fractional, e.g. 1.5 hours) times $unitPrice, rounded to the cent. */
    public static function times(string|int|float|null $quantity, string|int|float|null $unitPrice): int
    {
        return (int) round((float) $quantity * self::toCents($unitPrice));
    }

    /** $rate percent of $cents, rounded to the cent. */
    public static function percentOf(int $cents, int $rate): int
    {
        return (int) round($cents * $rate / 100);
    }

    /**
     * What a tax is charged on: the taxable lines plus the document-level fees and discounts. A
     * discount only reduces a base that exists (a GST-only invoice never gets negative PST), but a
     * base that is negative because of negative (refund / prepayment) lines stays negative, so the
     * tax on it is negative too (#632).
     */
    public static function taxBase(int $linesCents, int $chargesCents): int
    {
        $base = $linesCents + $chargesCents;

        return $linesCents < 0 ? $base : max(0, $base);
    }
}
