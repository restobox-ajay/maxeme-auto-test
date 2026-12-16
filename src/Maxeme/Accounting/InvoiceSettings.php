<?php

declare(strict_types=1);

namespace App\Maxeme\Accounting;

use App\Maxeme\Entity\TaxRate;
use App\Maxeme\Repository\TaxRateRepository;

/**
 * The invoice tax rates, in percent, from Config › Settings › Tax Rates: each tax is either charged
 * at its rate or not at all.
 */
final class InvoiceSettings
{
    public function __construct(
        private readonly TaxRateRepository $taxRates,
    ) {
    }

    public function gstRate(): int
    {
        return $this->taxRates->rateOf(TaxRate::GST);
    }

    public function pstRate(): int
    {
        return $this->taxRates->rateOf(TaxRate::PST);
    }

    /**
     * The GST rate an invoice is saved with. A posted 0 is the builder's GST switched off: 0. Otherwise a
     * saved invoice keeps the rate it has ($stored, then its repair order's $fromRepairOrder when it
     * was switched off and is switched back on), so a later change to Settings never re-taxes it; only
     * a new invoice ($stored null), or one with no rate of its own anywhere to go back to, takes the
     * current Settings rate.
     */
    public function gst(int $posted, ?int $stored = null, ?int $fromRepairOrder = null): int
    {
        return self::keep($posted, $stored, $fromRepairOrder, $this->gstRate());
    }

    /** The PST twin of gst(). */
    public function pst(int $posted, ?int $stored = null, ?int $fromRepairOrder = null): int
    {
        return self::keep($posted, $stored, $fromRepairOrder, $this->pstRate());
    }

    private static function keep(int $posted, ?int $stored, ?int $fromRepairOrder, int $current): int
    {
        if ($posted === 0) {
            return 0;
        }
        if ($stored === null) {
            return $current;
        }

        return match (true) {
            $stored > 0 => $stored,
            $fromRepairOrder !== null && $fromRepairOrder > 0 => $fromRepairOrder,
            default => $current,
        };
    }
}
