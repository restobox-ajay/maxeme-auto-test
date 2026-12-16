<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * The one password-length rule every form shares (reset, account setup, registration, company
 * users, password change, an admin setting someone's password). It used to be a literal 8 in each,
 * which is how the rule drifts: change it here and every entry point follows.
 *
 * app:create-admin keeps its own stricter minimum (12) for console-created admin accounts.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 8;

    /** Symfony's password hashers refuse more than this many bytes with an exception (a 500 if nothing checks first). */
    public const MAX_BYTES = 4096;

    /**
     * The one message for a password the rules refuse, or null when it is acceptable: too short, longer than
     * the hasher takes (#890: an unhandled 500), or nothing but whitespace (#890: eight spaces passed).
     * Callers keep their own "required" and "do not match" messages and ask this last.
     */
    public static function violation(string $password, string $subject = 'Password'): ?string
    {
        if (self::isTooShort($password)) {
            return self::tooShortMessage($subject);
        }
        if (strlen($password) > self::MAX_BYTES) {
            return sprintf('%s must be at most %d bytes long.', $subject, self::MAX_BYTES);
        }
        if (preg_match('/^[\s\p{Z}\p{C}]*$/u', $password) === 1 || trim($password) === '') {
            return sprintf('%s cannot be only spaces.', $subject);
        }

        return null;
    }

    public static function isTooShort(string $password): bool
    {
        return strlen($password) < self::MIN_LENGTH;
    }

    /** "Password must be at least 8 characters long." ($subject: "Password", "New password"…) */
    public static function tooShortMessage(string $subject = 'Password'): string
    {
        return sprintf('%s must be at least %d characters long.', $subject, self::MIN_LENGTH);
    }
}
