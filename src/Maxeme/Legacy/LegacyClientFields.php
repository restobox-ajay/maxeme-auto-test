<?php

declare(strict_types=1);

namespace App\Maxeme\Legacy;

use App\Maxeme\Validation\Text;

/**
 * Legacy client values are imported exactly as the shop typed them (owner decision, #607): a phone
 * such as "6046188961(太太)" stays that phone (phones are free text, QA #19); nothing is split off,
 * blanked or moved. The only change made is repairing broken character encoding (LegacyText::repair).
 *
 * The one exception is email, which is strict because the app sends to it: an address that is not a
 * valid email is not put in the email field, and the text as typed is kept, verbatim, in a client note.
 */
final class LegacyClientFields
{
    private const PHONES = ['phone_1', 'phone_2', 'phone_3', 'phone_4'];

    /**
     * @param array<string, mixed> $row a legacy client row (email, phone_1 … phone_4, …)
     *
     * @return array{0: array<string, mixed>, 1: list<string>} the row to import, and client-note lines
     */
    public static function clean(array $row): array
    {
        $notes = [];
        foreach (self::PHONES as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null) {
                $row[$key] = LegacyText::repair((string) $row[$key]);
            }
        }

        if (array_key_exists('email', $row) && $row['email'] !== null) {
            $typed = LegacyText::repair((string) $row['email']);
            $email = trim($typed);
            if ($email === '') {
                $row['email'] = null;
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false || Text::emailProblem($email) !== null) {
                $row['email'] = null;
                $notes[] = sprintf('Email as typed in the old app (not a valid address): %s', $typed);
            } else {
                $row['email'] = $email;
            }
        }

        return [$row, $notes];
    }
}
