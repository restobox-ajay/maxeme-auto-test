<?php

declare(strict_types=1);

namespace App\Tests\Asset;

use PHPUnit\Framework\TestCase;

/**
 * #876: after deploy, dev still listed /uploads/ (the deploy skips public/uploads/, so its blank
 * index.html never arrived). public/.htaccess turns directory listings off for every folder, for
 * LiteSpeed (the dev server) and Apache's mod_autoindex alike.
 */
final class HtaccessDisablesDirectoryListingTest extends TestCase
{
    public function testListingsAreOffForLiteSpeedAndApache(): void
    {
        $htaccess = (string) file_get_contents(__DIR__ . '/../../public/.htaccess');
        foreach (['LiteSpeed', 'mod_autoindex.c'] as $module) {
            self::assertMatchesRegularExpression(
                '#<IfModule ' . preg_quote($module, '#') . '>\s*Options\s+-Indexes\s*</IfModule>#',
                $htaccess,
                "$module must turn directory listings off",
            );
        }
        self::assertDoesNotMatchRegularExpression('#Options\s+[^\n]*\+Indexes#', $htaccess, 'nothing may turn listings back on');
    }
}
