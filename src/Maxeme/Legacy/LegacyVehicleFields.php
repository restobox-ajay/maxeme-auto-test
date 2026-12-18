<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy;

/**
 * Legacy vehicle values are imported exactly as the shop typed them (owner decision, #607):
 * the importer never corrects, blanks, splits or reinterprets a value. VIN, plate, make, model and
 * mileage are text columns and keep their text; old values the new form rules would refuse are
 * still saveable later, because an edit only validates the fields the user changed
 * (RecordWriter::validateEdit). The only change made is repairing broken character encoding
 * (LegacyText::repair), so the text reads as it was typed.
 *
 * Year is an integer column: a whole number is kept as it is (0, 20, 216 and 1664 included); text
 * that is not a number cannot be stored there, so it goes, verbatim, to a vehicle note.
 */
final class LegacyVehicleFields
{
    private const TEXT = ['manufacturer', 'model', 'vin', 'license_plate', 'mileage'];

    /**
     * @param array<string, mixed> $row a legacy vehicle row (manufacturer, model, year, vin, license_plate, mileage, active, …)
     *
     * @return array{0: array<string, mixed>, 1: list<string>} the row to import, and note lines for values the columns cannot hold
     */
    public static function clean(array $row): array
    {
        $notes = [];
        foreach (self::TEXT as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = LegacyText::repair((string) $row[$key]);
            }
        }

        if (array_key_exists('year', $row) && $row['year'] !== null && !is_int($row['year'])) {
            $text = trim((string) $row['year']);
            if ($text === '') {
                $row['year'] = null;
            } elseif (preg_match('/^-?\d+$/', $text) === 1) {
                $row['year'] = (int) $text;
            } else {
                $row['year'] = null;
                $notes[] = sprintf('Year as typed in the old app: %s', $text);
            }
        }

        return [$row, $notes];
    }
}
