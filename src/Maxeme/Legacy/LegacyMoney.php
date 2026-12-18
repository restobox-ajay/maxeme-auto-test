<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy;

use App\Maxeme\Validation\FormattedInput;

/**
 * Legacy prices were free-text strings: blank, "1,250.00", "$80", "-11607.14" (#632). Read them the way
 * the forms do (FormattedInput::money: the dollar sign, spaces and thousands commas go) so they land
 * in the decimal columns as numbers. A blank price on a billed line is 0.00; text that is not an
 * amount is copied as it was, so an import of years of history never stops on one bad row.
 */
final class LegacyMoney
{
    public static function amount(mixed $value, bool $blankIsZero): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $blankIsZero ? '0.00' : null;
        }

        return is_string($value) ? FormattedInput::money($value) : $value;
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @param list<string> $billed columns where blank is 0.00
     * @param list<string> $optional columns where blank stays null
     *
     * @return \Generator<array<string, mixed>>
     */
    public static function rows(iterable $rows, array $billed, array $optional = []): \Generator
    {
        foreach ($rows as $row) {
            foreach ($billed as $column) {
                $row[$column] = self::amount($row[$column] ?? null, true);
            }
            foreach ($optional as $column) {
                $row[$column] = self::amount($row[$column] ?? null, false);
            }

            yield $row;
        }
    }
}
