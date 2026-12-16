<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

/**
 * The money / quantity ceilings, by kind, in one place. Each is sized to the column that stores it
 * (a document total is DECIMAL(10,2): at most 99,999,999.99), and a smaller piece is held to a
 * smaller ceiling so that a few of them cannot add up to more than the total can hold.
 * Constraints use #[WithinTier(AmountTier::LinePrice)]; code that works out a sum uses exceeds().
 */
enum AmountTier: string
{
    /** One unit price on a service, line or charge (either sign: a discount is negative). */
    case LinePrice = 'line_price';
    /** A quantity of hours or units on a line. */
    case Quantity = 'quantity';
    /** A custom fee or discount on a document, or a labour / government fee price. */
    case Fee = 'fee';
    /** What one line comes to: quantity times unit price. */
    case LineTotal = 'line_total';
    /** The whole document's total (and subtotal): the DECIMAL(10,2) column. */
    case DocumentTotal = 'document_total';

    /** The largest absolute value, in whole cents (so no float is compared). */
    public function maxCents(): int
    {
        return match ($this) {
            self::LinePrice, self::Fee => 9_999_999,        // 99,999.99
            self::Quantity => 999_999,                       // 9,999.99
            self::LineTotal => 999_999_999,                     // 9,999,999.99
            self::DocumentTotal => 9_999_999_999,                   // 99,999,999.99
        };
    }

    /** "$99,999.99" / "9,999.99": the ceiling as a person reads it. */
    public function maxLabel(): string
    {
        $value = number_format($this->maxCents() / 100, 2);

        return $this === self::Quantity ? $value : '$' . $value;
    }

    public function message(): string
    {
        return match ($this) {
            self::LinePrice => sprintf('A price is at most %s (either way). Check the amount.', $this->maxLabel()),
            self::Quantity => sprintf('A quantity is at most %s. Check the amount.', $this->maxLabel()),
            self::Fee => sprintf('A fee or discount is at most %s. Check the amount.', $this->maxLabel()),
            self::LineTotal => sprintf('A line comes to at most %s. Check the quantity and price.', $this->maxLabel()),
            self::DocumentTotal => sprintf('A total is at most %s. Check the amounts.', $this->maxLabel()),
        };
    }

    /** The ceiling as a plain decimal string, for a Range constraint or an HTML max. */
    public function max(): string
    {
        return number_format($this->maxCents() / 100, 2, '.', '');
    }

    /** True when $amount (a number or numeric string, either sign) is beyond the ceiling. A non-number is not "beyond". */
    public function exceeds(string|int|float|null $amount): bool
    {
        if ($amount === null || $amount === '' || !is_numeric($amount)) {
            return false;
        }

        return abs((float) $amount) * 100 > $this->maxCents() + 0.5;
    }
}
