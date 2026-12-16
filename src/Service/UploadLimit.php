<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * QA 874: one place that knows how big an upload may be, so every upload form states the same
 * limit it enforces and every refusal says "too big" the same way. The limit is the app's own cap
 * (when it has one) clamped to what PHP will actually accept (upload_max_filesize and post_max_size):
 * a file above those never reaches the app as a file at all.
 */
final class UploadLimit
{
    /** @var array<string, string> php.ini values to use instead of the real ones (tests: upload_max_filesize and post_max_size cannot be changed at run time) */
    private static array $iniOverrides = [];

    /** @internal for tests */
    public static function overrideIni(array $values): void
    {
        self::$iniOverrides = $values;
    }

    private static function ini(string $key): string|false
    {
        return self::$iniOverrides[$key] ?? ini_get($key);
    }

    /** A php.ini size ("2M", "512K", "1G", "8388608") in bytes; 0 for unlimited / unparsable. */
    public static function iniBytes(string|false $value): int
    {
        $text = strtolower(trim((string) $value));
        if ($text === '' || !preg_match('/^(-?\d+(?:\.\d+)?)\s*([kmg]?)b?$/', $text, $match)) {
            return 0;
        }
        $bytes = (float) $match[1] * match ($match[2]) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        return $bytes > 0 ? (int) $bytes : 0;
    }

    /** The largest single file accepted: $appCap bytes (or none), clamped to PHP's upload_max_filesize and post_max_size. */
    public static function maxBytes(?int $appCap = null): int
    {
        $limits = array_filter([
            $appCap,
            self::iniBytes(self::ini('upload_max_filesize')),
            self::iniBytes(self::ini('post_max_size')),
        ], static fn (?int $bytes): bool => $bytes !== null && $bytes > 0);

        return $limits === [] ? PHP_INT_MAX : min($limits);
    }

    /** "5 MB", "512 KB", "1.5 MB". */
    public static function label(int $bytes): string
    {
        if ($bytes >= 1024 ** 3) {
            return rtrim(rtrim(number_format($bytes / 1024 ** 3, 1, '.', ''), '0'), '.').' GB';
        }
        if ($bytes >= 1024 ** 2) {
            return rtrim(rtrim(number_format($bytes / 1024 ** 2, 1, '.', ''), '0'), '.').' MB';
        }

        return max(1, (int) round($bytes / 1024)).' KB';
    }

    public static function maxLabel(?int $appCap = null): string
    {
        return self::label(self::maxBytes($appCap));
    }

    /** PHP refused the file for its size (upload_max_filesize, or the form's MAX_FILE_SIZE). */
    public static function exceededPhpLimit(UploadedFile $file): bool
    {
        return in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    }

    /** The whole request body was above post_max_size, so PHP dropped every field and file. */
    public static function requestExceedsPostMax(int $contentLength): bool
    {
        $max = self::iniBytes(self::ini('post_max_size'));

        return $max > 0 && $contentLength > $max;
    }

    public static function tooBigMessage(string $what, ?int $appCap = null): string
    {
        return sprintf('%s is too big. The largest file you can upload is %s.', $what, self::maxLabel($appCap));
    }
}
