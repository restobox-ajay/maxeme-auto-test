<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Maintenance\MaintenanceGate;
use PHPUnit\Framework\TestCase;

/** The gate public/index.php runs before the autoloader: it must stay dependency-free and self-expiring. */
final class MaintenanceGateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gate-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/var', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testItIsDependencyFree(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Maintenance/MaintenanceGate.php');

        self::assertDoesNotMatchRegularExpression('/^use\s/m', $source, 'public/index.php requires this file directly, before any autoloader exists');
        self::assertStringNotContainsString('ValidationResult', $source);
    }

    public function testNoFlagMeansNoBlock(): void
    {
        self::assertNull((new MaintenanceGate($this->dir))->blockingState('203.0.113.9'));
    }

    public function testTheFlagBlocksUntilItExpiresAndAllowedIpsPass(): void
    {
        $gate = new MaintenanceGate($this->dir);
        $gate->enable('Updating', 5, ['198.51.100.1'], 1_000);

        self::assertSame('Updating', $gate->blockingState('203.0.113.9', 1_100)['message'] ?? null);
        self::assertNull($gate->blockingState('198.51.100.1', 1_100), 'an allowed IP gets through');
        self::assertNull($gate->blockingState('203.0.113.9', 1_000 + 301), 'it expires by itself, so a crashed updater cannot leave the site down');

        $gate->disable();
        self::assertNull($gate->blockingState('203.0.113.9', 1_100));
    }

    public function testTheScriptsFlagFormatIsUnderstood(): void
    {
        file_put_contents($this->dir . '/var/maintenance.json', json_encode(['message' => 'Rolling back', 'since' => time(), 'expires' => time() + 1800, 'allow_ips' => []]));
        $gate = new MaintenanceGate($this->dir);
        $state = $gate->blockingState(null);

        self::assertSame('Rolling back', $state['message'] ?? null);
        $response = $gate->response($state, false);
        self::assertSame(503, $response['status']);
        self::assertStringContainsString('Rolling back', $response['body']);
        self::assertSame(503, $gate->response($state, true)['status']);
    }
}
