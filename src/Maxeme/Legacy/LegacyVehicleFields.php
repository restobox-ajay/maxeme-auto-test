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
 *  - a year outside 1900 … next year → blank, the old one in the note
 *  - "SOLD" typed into the make or model ("CR-V - SOLD", "ACURA (SOLD)") → taken out, and the
 *    vehicle is inactive (sold), so it no longer prints on invoices or blocks its VIN
 */
final class LegacyVehicleFields
{
    private const BLANK = ['', 'N/A', 'NA', 'N.A.', 'NONE', 'NIL', '-', '--', '0', 'UNKNOWN', 'TBA', 'TBD'];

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
        if (in_array(strtoupper($plate), self::BLANK, true)) {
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
        if (in_array($vin, array_merge(self::BLANK, ['IMPORT', 'IMPORTED']), true)) {
            $row['vin'] = null;
        } else {
            $vin = strtr($vin, ['O' => '0', 'Q' => '0', 'I' => '1']);
            if (preg_match('/^[A-HJ-NPR-Z0-9]{11,17}$/', $vin)) {
                $row['vin'] = $vin;
                if ($vin !== strtoupper($original)) {
                    $notes[] = sprintf('Old VIN as typed: %s', $original);
                }
            } else {
                $row['vin'] = null;
                $notes[] = sprintf('Old VIN (not a valid VIN): %s', $original);
            }
        }

        // Mileage.
        $mileage = $text('mileage');
        if (in_array(strtoupper($mileage), self::BLANK, true)) {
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
        $year = (int) ($row['year'] ?? 0);
        if ($year !== 0 && ($year < 1900 || $year > (int) date('Y') + 1)) {
            $row['year'] = null;
            $notes[] = sprintf('Old year: %d', $year);
        }

        return [$row, $notes];
    }
}
