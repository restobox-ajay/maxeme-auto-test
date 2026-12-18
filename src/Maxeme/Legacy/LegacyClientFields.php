<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy;

use App\Maxeme\Validation\Text;

/**
 * #607: legacy client values the new rules refuse, made valid on import without losing anything.
 *
 *  - a phone placeholder ("N/A", "-", …) → blank
 *  - a phone with a note ("6046188961(太太)") → the number as digits (a leading + kept) in the phone
 *    field, the note text in a client note ("Phone 1 note: (太太)"); there is no phone-label field
 *  - an email the rules refuse → blank, the original in a client note
 */
final class LegacyClientFields
{
    private const PHONES = ['phone_1', 'phone_2', 'phone_3'];

    /**
     * @param array<string, mixed> $row a legacy client row (email, phone_1 … phone_3, …)
     *
     * @return array{0: array<string, mixed>, 1: list<string>} the row to import, and the client-note lines for what was set aside
     */
    public static function clean(array $row): array
    {
        $notes = [];

        foreach (self::PHONES as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }
            [$row[$key], $note] = self::phone((string) LegacyText::repair((string) ($row[$key] ?? '')));
            if ($note !== null) {
                $notes[] = sprintf('%s note: %s', ucfirst(str_replace('_', ' ', $key)), $note);
            }
        }

        if (array_key_exists('email', $row)) {
            $email = trim((string) LegacyText::repair((string) ($row['email'] ?? '')));
            if ($email === '' || LegacyVehicleFields::isPlaceholder($email)) {
                $row['email'] = null;
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false || Text::emailProblem($email) !== null) {
                $row['email'] = null;
                $notes[] = sprintf('Email as typed there (not a valid address): %s', $email);
            } else {
                $row['email'] = $email;
            }
        }

        return [$row, $notes];
    }

    /** @return array{0: ?string, 1: ?string} the phone to store, and the note text split off it */
    public static function phone(string $value): array
    {
        $text = trim($value);
        if ($text === '' || LegacyVehicleFields::isPlaceholder($text)) {
            return [null, null];
        }
        // A number (7+ digits, with the usual separators) then anything: "6046188961(太太)", "604-618-8961 (FRANK)".
        if (preg_match('/^(\+?[\d\s().-]*\d)\s*(.*)$/su', $text, $match) === 1) {
            $digits = (string) preg_replace('/\D/', '', $match[1]);
            if (strlen($digits) >= 7) {
                $note = trim($match[2]);

                return [($match[1][0] === '+' ? '+' : '') . $digits, $note !== '' ? $note : null];
            }
        }

        return [$text, null]; // not a recognisable number: kept as typed (phones take free text)
    }
}
