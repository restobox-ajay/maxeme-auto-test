<?php

declare(strict_types=1);

namespace App\Tests\Maxeme\Controller;

use App\Maxeme\Controller\ExportLogController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #850: POST /admin/exports/logged validated entity / filename with `$` and no D modifier, so a
 * trailing newline passed into the Activity Log.
 */
final class ExportLogRecordTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function forged(): iterable
    {
        yield 'entity with trailing newline' => ["TaxClass\n", 'tax-classes-2026-01-01.csv'];
        yield 'filename with trailing newline' => ['TaxClass', "tax-classes-2026-01-01.csv\n"];
        yield 'both' => ["TaxClass\n", "x.csv\n"];
        yield 'entity with a line break inside' => ["Tax\nClass", 'x.csv'];
        yield 'filename with path' => ['TaxClass', '../x.csv'];
        yield 'empty entity' => ['', 'x.csv'];
        yield 'filename not csv' => ['TaxClass', 'x.csv.php'];
    }

    #[DataProvider('forged')]
    public function testAForgedRecordIsRefused(string $entity, string $filename): void
    {
        self::assertFalse(ExportLogController::isWellFormed($entity, $filename));
    }

    public function testARealExportIsAccepted(): void
    {
        self::assertTrue(ExportLogController::isWellFormed('TaxClass', 'tax-classes-2026-12-16.csv'));
    }
}
