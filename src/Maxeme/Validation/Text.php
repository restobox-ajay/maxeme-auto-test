<?php

declare(strict_types=1);

namespace App\Maxeme\Validation;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;

/**
 * THE normalizer for typed text, by TextTier: one place that decides what a name, a note or an email
 * may contain, so no screen patches it on its own.
 *
 * Removed outright: NUL and the other control characters, bidi overrides / isolates / marks, zero-width
 * characters, the BOM and soft hyphen (none has a place in a name, and each can make a look-alike:
 * a "GST" that is not GST). Odd spaces (NBSP, line / paragraph separator, em space ...) become a plain
 * space. A single-line tier also folds tabs and line breaks to a space and collapses runs of spaces;
 * a Note / Long keeps tab, LF and CR (CRLF becomes LF). Refused, not repaired: bytes that are not
 * valid UTF-8, a non-text value (an array posted where text is expected), and text over the tier's cap.
 */
final class Text
{
    /** C0 controls and DEL; tab, LF and CR are handled by the tier. */
    private const CONTROL = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}]/u';
    /** Soft hyphen, Arabic letter mark, Mongolian vowel separator, zero-width and bidi marks (U+200B-200F, U+202A-202E, U+2060-206F), BOM, interlinear annotation. */
    private const INVISIBLE = '/[\x{00AD}\x{061C}\x{180E}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}]/u';
    /** Spaces that are not an ASCII space, and the Unicode line / paragraph separators. */
    private const ODD_SPACE = '/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u';

    /**
     * @return array{0: ?string, 1: ?string} the cleaned text (null when blank), and why it is refused (null when it is fine)
     */
    public static function clean(mixed $raw, TextTier $tier): array
    {
        if ($raw === null) {
            return [null, null];
        }
        if (!is_scalar($raw)) {
            return [null, 'must be text.'];
        }
        $text = (string) $raw;
        if (!mb_check_encoding($text, 'UTF-8')) {
            return [null, 'contains characters that are not valid text.'];
        }

        $text = (string) preg_replace([self::CONTROL, self::INVISIBLE], '', $text);
        $text = (string) preg_replace(self::ODD_SPACE, ' ', $text);
        if ($tier->singleLine()) {
            $text = (string) preg_replace('/\s+/u', ' ', $text);
        } else {
            $text = str_replace("\r\n", "\n", $text);
        }
        $text = trim($text);
        if ($text === '') {
            return [null, null];
        }
        if (mb_strlen($text) > $tier->max()) {
            return [$text, sprintf('must be at most %d characters.', $tier->max())];
        }
        if ($tier === TextTier::Email && ($problem = self::emailProblem($text)) !== null) {
            return [$text, $problem];
        }

        return [$text, null];
    }

    /** The cleaned text, or null when blank, refused or not text (for a caller that has nowhere to report why). */
    public static function normalize(mixed $raw, TextTier $tier): ?string
    {
        [$text, $problem] = self::clean($raw, $tier);

        return $problem === null ? $text : null;
    }

    /** "Name must be at most 120 characters." (the field's label in front of clean()'s reason), or null when the text is fine. */
    public static function problem(mixed $raw, TextTier $tier, string $label): ?string
    {
        [, $problem] = self::clean($raw, $tier);

        return $problem === null ? null : ucfirst($label) . ' ' . $problem;
    }

    /**
     * Why $address is not an address the mailer could send to, or null when it is. The mailer builds
     * Symfony\Component\Mime\Address, which runs the RFC 5322 check (egulias), so this asks it:
     * the stricter rule "a..b@x.com" has to pass the same gate on the settings screen as at send time.
     */
    public static function emailProblem(string $address): ?string
    {
        try {
            new Address($address);
        } catch (MimeException) {
            return 'is not a valid email address.';
        }

        return null;
    }

    /** Text compared for "is this the same name?": no case, width or composition differences, no odd spaces. */
    public static function fold(?string $text): string
    {
        $text = (string) preg_replace([self::CONTROL, self::INVISIBLE], '', (string) $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace(self::ODD_SPACE, ' ', $text)));
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }

        return mb_strtolower($text);
    }
}
