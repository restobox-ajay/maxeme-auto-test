<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * ADR-017 (docs/maxeme/DECISIONS.md), an ORG OWNER DECISION: this repository runs no GitHub Actions
 * or other hosted CI, because the org does not have the minutes. Nobody (Claude, Ajay or anyone else)
 * may add a workflow back. Regression gates run locally with `php bin/regression-gate`.
 * Do not delete or weaken this test.
 */
final class NoCiWorkflowsTest extends TestCase
{
    public function testNoGithubWorkflowsExist(): void
    {
        $root = \dirname(__DIR__, 2);
        $found = [];
        foreach (['/.github/workflows', '/.github/actions'] as $dir) {
            if (is_dir($root . $dir)) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    $found[] = substr((string) $file, \strlen($root));
                }
            }
        }

        self::assertSame([], $found, 'ADR-017 (org owner decision): no GitHub Actions / CI in this repository. Remove these files.');
    }
}
