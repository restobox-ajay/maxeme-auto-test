<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

/**
 * The length tiers every free-text field is held to (see Text::clean()). A field names the tier it
 * belongs to instead of picking its own number, so "a name" means the same thing on every screen.
 * The caps count characters, not bytes, and sit at or under the widest column that stores them.
 */
enum TextTier: string
{
    /** A name or title on one line: a person, a service, a payment type, a tax. */
    case Name = 'name';
    /** A short label or reference on one line (a code, a subject line, a fee label). */
    case Short = 'short';
    /** A note or remark: a few lines. */
    case Note = 'note';
    /** A long free-text body (an email template, a long comment); the size of a TEXT column. */
    case Long = 'long';
    /** One email address (RFC 5321's 254). */
    case Email = 'email';

    public function max(): int
    {
        return match ($this) {
            self::Name => 120,
            self::Short => 255,
            self::Note => 2000,
            self::Long => 65535,
            self::Email => 254,
        };
    }

    /** One line: line breaks and tabs are folded to a space. */
    public function singleLine(): bool
    {
        return match ($this) {
            self::Name, self::Short, self::Email => true,
            self::Note, self::Long => false,
        };
    }
}
