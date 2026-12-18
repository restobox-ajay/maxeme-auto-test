<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy;

/**
 * QA #10 / #31 / #30: legacy vehicle values the new Add / Edit Vehicle rules refuse, made valid on
 * import so staff can still save the vehicle. Nothing is thrown away: a value that cannot be kept in
 * its field is written to a vehicle note ("Imported from the old app: …").
 *
 *  - licence plate "N/A", "NA", "NONE", "-" → blank; another plate the rule refuses → the note
 *  - VIN "N/A", "IMPORT", … → blank; " - JAPAN" and spaces dropped; the letters a VIN never has
 *    (O, I, Q) read as the digits they were meant to be (O/Q → 0, I → 1); still not a VIN → the note
 *  - mileage "84436 MILE", "219823 MILES", "103379 MI" → 84436, unit miles; "N/A" → blank; other
 *    text ("151NPR", "51.100") → the note
 *  - a year: 1900 … this year + 2 kept; a two-digit one (20, 98) → 2020 / 1998 by a pivot; else blank, the old one in the note
 *  - "SOLD" typed into the make or model ("CR-V - SOLD", "ACURA (SOLD)") → taken out, and the
 *    vehicle is inactive (sold), so it no longer prints on invoices or blocks its VIN
 */
final class LegacyVehicleFields
{
    private const BLANK = ['', 'N/A', 'NA', 'N.A.', 'NONE', 'NIL', '-', '--', '0', 'UNKNOWN', 'TBA', 'TBD', 'IMPORT', 'IMPORTED'];

    /** A placeholder the old app used for "nothing" (N/A, none, -, IMPORT, unknown …), whatever its case or spacing. */
    public static function isPlaceholder(string $value): bool
    {
        return in_array(strtoupper((string) preg_replace('/\s+/u', ' ', trim($value))), self::BLANK, true);
    }

    /**
     * @param array<string, mixed> $row a legacy vehicle row (manufacturer, model, year, vin, license_plate, mileage, active, …)
     *
     * @return array{0: array<string, mixed>, 1: list<string>} the row to import, and the note lines for what was set aside
     */
    public static function clean(array $row): array
    {
        $notes = [];
        $text = static fn (string $key): string => trim((string) LegacyText::repair($row[$key] ?? ''));

        // Make / model: "SOLD" out, the vehicle inactive.
        $sold = false;
        foreach (['manufacturer', 'model'] as $key) {
            $value = $text($key);
            $stripped = trim((string) preg_replace('/\s*[-–(\[]*\s*\bSOLD\b\s*[)\]]*\s*/iu', ' ', $value));
            if ($stripped !== $value) {
                $sold = true;
                $row[$key] = $stripped !== '' ? preg_replace('/\s{2,}/', ' ', $stripped) : null;
            }
        }
        if ($sold) {
            $row['active'] = 0;
            $notes[] = 'Marked "SOLD" there: inactive (sold).';
        }

        // Licence plate.
        $plate = $text('license_plate');
        if (self::isPlaceholder($plate)) {
            $row['license_plate'] = null;
        } elseif (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 \-]{0,9}$/', $plate)) {
            $row['license_plate'] = null;
            $notes[] = sprintf('Old licence plate: %s', $plate);
        } else {
            $row['license_plate'] = $plate;
        }

        // VIN.
        $original = $text('vin');
        $vin = strtoupper((string) preg_replace('/\s*-\s*[A-Z ]+$/iu', '', $original));
        $vin = str_replace([' ', '-'], '', $vin);
        if (self::isPlaceholder($vin)) {
            $row['vin'] = null;
        } else {
            // O / I / Q are never in a VIN: a 17-character one is read as the digits meant (O/Q → 0,
            // I → 1), but only when that makes it valid. Any other length is not guessed at.
            if (strlen($vin) === 17) {
                $vin = strtr($vin, ['O' => '0', 'Q' => '0', 'I' => '1']);
            }
            if (preg_match('/^[A-HJ-NPR-Z0-9]{11,17}$/', $vin)) {
                $row['vin'] = $vin;
                if ($vin !== str_replace([' ', '-'], '', strtoupper($original))) {
                    $notes[] = sprintf('Old VIN as typed: %s', $original);
                }
            } else {
                $row['vin'] = null;
                $notes[] = sprintf('Old VIN (not a valid VIN): %s', $original);
            }
        }

        // Mileage.
        $mileage = $text('mileage');
        if (self::isPlaceholder($mileage)) {
            $row['mileage'] = null;
        } elseif (preg_match('/^(\d{1,3}(?:,?\d{3}){0,2})\s*(MILES?|MIL|MI)?\.?$/iu', $mileage, $match)) {
            $row['mileage'] = str_replace(',', '', $match[1]);
            if (($match[2] ?? '') !== '') {
                $row['mileage_unit'] = 'miles';
            }
        } elseif (preg_match('/^(\d{1,3}(?:,?\d{3}){0,2})\s*(KMS?|KILOMETRES?|KILOMETERS?)\.?$/iu', $mileage, $match)) {
            $row['mileage'] = str_replace(',', '', $match[1]);
        } else {
            $row['mileage'] = null;
            $notes[] = sprintf('Old mileage: %s', $mileage);
        }

        // Year.
        if (($row['year'] ?? null) !== null && trim((string) $row['year']) !== '') {
            $original = trim((string) $row['year']);
            $year = self::year($original);
            $row['year'] = $year;
            if ($year === null) {
                $notes[] = sprintf('Old year: %s', $original);
            }
        } else {
            $row['year'] = null;
        }

        return [$row, $notes];
    }

    /**
     * A year the new rules keep: 1900 … this year + 2 as it is; a two-digit one (20, 98) in the century
     * that puts it no later than next year (<= this year's last two digits + 1 → 20xx, else 19xx).
     * Anything else (0, 216, 1664, text) is null.
     */
    public static function year(string $value, ?int $currentYear = null): ?int
    {
        $current = $currentYear ?? (int) date('Y');
        if (preg_match('/^\d{1,4}$/', trim($value)) !== 1) {
            return null;
        }
        $year = (int) $value;
        if ($year >= 1900 && $year <= $current + 2) {
            return $year;
        }
        if (strlen(trim($value)) === 2) {
            return $year <= $current % 100 + 1 ? 2000 + $year : 1900 + $year;
        }

        return null;
    }
}
