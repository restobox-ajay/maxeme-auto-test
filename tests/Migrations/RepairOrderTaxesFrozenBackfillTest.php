<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Version20261216090000 freezes what each repair order service and line is taxed by. Rows that already
 * exist take what their Tax Class says today (a missing or unknown class is taxed both, as LineTax
 * does), so no stored total changes. Replayed against a real database for the reason InvoiceBackfillTest
 * gives: the behaviour is in the SQL, and the migrations are never run by the SchemaTool-built suites.
 */
#[Group('migrations')]
final class RepairOrderTaxesFrozenBackfillTest extends TestCase
{
    private const PREVIOUS_VERSION = 'DoctrineMigrations\Version20261205120000';
    private const VERSION_UNDER_TEST = 'DoctrineMigrations\Version20261216090000';

    private static ?string $databaseFile = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$databaseFile !== null) {
            foreach ([self::$databaseFile, self::$databaseFile . '-wal', self::$databaseFile . '-shm'] as $path) {
                @unlink($path);
            }
            self::$databaseFile = null;
        }
    }

    public function testServicesTakeTheirCatalogueServicesClass(): void
    {
        $rows = $this->replay()->query('SELECT name, charges_gst, charges_pst FROM maxeme_repair_order_job ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);

        self::assertSame([
            ['both', 1, 1],
            ['gst only', 1, 0],
            ['exempt', 0, 0],
            ['service without a class', 1, 1],
            ['service deleted from the catalogue', 1, 1],
        ], array_map(static fn (array $r): array => [$r['name'], (int) $r['charges_gst'], (int) $r['charges_pst']], $rows));
    }

    public function testLinesTakeTheirItemsClassAndSubletAndDiscountLinesTheirServices(): void
    {
        $rows = $this->replay()->query('SELECT item_name, charges_gst, charges_pst FROM maxeme_repair_order_job_line ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);

        self::assertSame([
            ['exempt labour', 0, 0],
            ['gst only fee', 1, 0],
            ['part coded G', 1, 0],
            ['part coded E', 0, 0],
            ['part with no code', 1, 1],
            ['part with an unknown code', 1, 1],
            ['sublet under an exempt service', 0, 0],
            ['discount under a gst only service', 1, 0],
            ['part deleted from the catalogue', 1, 1],
        ], array_map(static fn (array $r): array => [$r['item_name'], (int) $r['charges_gst'], (int) $r['charges_pst']], $rows));
    }

    public function testANewRowWrittenWithoutTheFlagsIsTaxedBoth(): void
    {
        $pdo = $this->replay();
        $pdo->exec("INSERT INTO maxeme_repair_order_job (repair_order_id, name, price) VALUES (1, 'legacy conversion', '10.00')");

        $row = $pdo->query('SELECT charges_gst, charges_pst FROM maxeme_repair_order_job ORDER BY id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
        self::assertSame([1, 1], [(int) $row['charges_gst'], (int) $row['charges_pst']]);
    }

    private function replay(): \PDO
    {
        static $pdo = null;
        if ($pdo !== null && self::$databaseFile !== null) {
            return $pdo;
        }

        $projectDir = \dirname(__DIR__, 2);
        self::$databaseFile = sys_get_temp_dir() . '/repair-order-taxes-' . getmypid() . '.sqlite';
        @unlink(self::$databaseFile);

        $this->migrate($projectDir, self::$databaseFile, self::PREVIOUS_VERSION);
        $pdo = new \PDO('sqlite:' . self::$databaseFile, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->seed($pdo);
        $pdo = null;
        $this->migrate($projectDir, self::$databaseFile, self::VERSION_UNDER_TEST);

        return $pdo = new \PDO('sqlite:' . self::$databaseFile, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    private function migrate(string $projectDir, string $databaseFile, string $version): void
    {
        $env = ['APP_ENV' => 'test', 'DATABASE_URL' => 'sqlite:///' . $databaseFile, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => getenv('HOME') ?: '/tmp'];
        $prefix = '';
        foreach ($env as $key => $value) {
            $prefix .= sprintf('%s=%s ', $key, escapeshellarg($value));
        }
        $output = [];
        $status = 0;
        exec(sprintf('cd %s && %sphp bin/console doctrine:migrations:migrate %s --no-interaction -q 2>&1', escapeshellarg($projectDir), $prefix, escapeshellarg($version)), $output, $status);
        self::assertSame(0, $status, sprintf("Migrating to %s failed:\n%s", $version, implode("\n", $output)));
    }

    /** Repair orders as they were before the flags: classes E (exempt), G (GST only) and S (both) come from the chain. */
    private function seed(\PDO $pdo): void
    {
        $class = static fn (string $code): string => sprintf("(SELECT id FROM maxeme_tax_class WHERE code = '%s')", $code);
        $now = '2026-01-01 00:00:00';

        $pdo->exec("INSERT INTO maxeme_service (id, name, last_updated, tax_class_id) VALUES (1, 'both', '$now', {$class('S')}), (2, 'gst only', '$now', {$class('G')}), (3, 'exempt', '$now', {$class('E')}), (4, 'no class', '$now', NULL)");
        $pdo->exec("INSERT INTO maxeme_labour (id, code, name, price, last_updated, tax_class_id) VALUES (1, 'L1', 'exempt labour', '40.00', '$now', {$class('E')})");
        $pdo->exec("INSERT INTO maxeme_govt_fee (id, code, name, price, last_updated, tax_class_id) VALUES (1, 'F1', 'gst only fee', '5.00', '$now', {$class('G')})");
        $pdo->exec("INSERT INTO product_core (id, sku, name, is_private, status, visible, featured, deleted, created_at, sales_tax_code) VALUES
            (1, 'P1', 'p1', 0, 'active', 1, 0, 0, '$now', 'G'), (2, 'P2', 'p2', 0, 'active', 1, 0, 0, '$now', 'E'),
            (3, 'P3', 'p3', 0, 'active', 1, 0, 0, '$now', NULL), (4, 'P4', 'p4', 0, 'active', 1, 0, 0, '$now', 'ZZ')");
        $pdo->exec("INSERT INTO maxeme_repair_order (id, status, created_on, last_updated) VALUES (1, 'estimate_being_built', '$now', '$now')");
        $pdo->exec("INSERT INTO maxeme_repair_order_job (id, repair_order_id, service_id, name, price) VALUES
            (1, 1, 1, 'both', '10.00'), (2, 1, 2, 'gst only', '10.00'), (3, 1, 3, 'exempt', '10.00'),
            (4, 1, 4, 'service without a class', '10.00'), (5, 1, NULL, 'service deleted from the catalogue', '10.00')");

        $line = $pdo->prepare('INSERT INTO maxeme_repair_order_job_line (job_id, repair_order_id, type, labour_id, product_id, govt_fee_id, quantity, unit_price, item_name) VALUES (?, 1, ?, ?, ?, ?, 1, 10, ?)');
        foreach ([
            [1, 'labour', 1, null, null, 'exempt labour'],
            [1, 'govt_fee', null, null, 1, 'gst only fee'],
            [1, 'part', null, 1, null, 'part coded G'],
            [1, 'part', null, 2, null, 'part coded E'],
            [1, 'part', null, 3, null, 'part with no code'],
            [1, 'part', null, 4, null, 'part with an unknown code'],
            [3, 'sublet', null, null, null, 'sublet under an exempt service'],
            [2, 'discount', null, null, null, 'discount under a gst only service'],
            [5, 'part', null, null, null, 'part deleted from the catalogue'],
        ] as $row) {
            $line->execute($row);
        }
    }
}
