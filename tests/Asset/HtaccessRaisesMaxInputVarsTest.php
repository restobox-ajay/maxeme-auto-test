<?php

declare(strict_types=1);

namespace App\Tests\Asset;

use PHPUnit\Framework\TestCase;

/**
 * #808: public/.htaccess raises max_input_vars to 5000 (a big repair order exceeds PHP's default
 * 1,000 and PHP drops the rest), and only inside an <IfModule> that a PHP-FPM server skips: a bare
 * php_value there is an HTTP 500 for every request.
 */
final class HtaccessRaisesMaxInputVarsTest extends TestCase
{
    private static function htaccess(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../public/.htaccess');
    }

    public function testLiteSpeedAndModPhpGet5000(): void
    {
        foreach (['LiteSpeed', 'mod_php.c'] as $module) {
            self::assertMatchesRegularExpression(
                '#<IfModule ' . preg_quote($module, '#') . '>\s*php_value max_input_vars 5000\s*</IfModule>#',
                self::htaccess(),
                "$module must raise max_input_vars to 5000",
            );
        }
    }

    public function testNoPhpValueOutsideAnIfModule(): void
    {
        $depth = 0;
        foreach (preg_split('/\R/', self::htaccess()) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '<IfModule')) {
                ++$depth;
            } elseif (str_starts_with($line, '</IfModule')) {
                --$depth;
            } elseif (preg_match('/^php_(value|flag)\b/i', $line) === 1) {
                self::assertGreaterThan(0, $depth, "\"$line\" outside an <IfModule> would 500 every request on PHP-FPM");
            }
        }
    }
}
