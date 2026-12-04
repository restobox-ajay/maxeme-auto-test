<?php

declare(strict_types=1);

namespace App\Tests\Service\Import;

use App\Service\Import\ImportQueueSpawner;
use PHPUnit\Framework\TestCase;

final class ImportQueueSpawnerTest extends TestCase
{
    public function testLaunchLineEndsWithTheServerExecSuffix(): void
    {
        $line = (new ImportQueueSpawner('/srv/my app', 'prod', false))->launchLine();

        self::assertStringEndsWith(' >/dev/null 2>&1 &', $line);
    }

    public function testLaunchLineHasTheExpectedShape(): void
    {
        $line = (new ImportQueueSpawner('/srv/my app', 'prod', false))->launchLine();

        self::assertMatchesRegularExpression(
            "/^'[^']+' '\\/srv\\/my app\\/bin\\/console' import:process --env='prod' --no-debug >\\/dev\\/null 2>&1 &$/",
            $line,
        );
    }

    public function testDebugOmitsNoDebugFlag(): void
    {
        $line = (new ImportQueueSpawner('/srv/my app', 'prod', true))->launchLine();

        self::assertStringNotContainsString('--no-debug', $line);
        self::assertStringContainsString("import:process --env='prod' >/dev/null 2>&1 &", $line);
    }

    public function testLaunchLineUsesNoForbiddenConstructs(): void
    {
        $line = (new ImportQueueSpawner('/srv/my app', 'prod', false))->launchLine();

        foreach (['nohup', 'setsid', 'bash -c', 'sh -c', 'APP_ENV=', ' env ', '/tmp', '--non-interactive'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $line, "launch line must not contain '$forbidden'");
        }
    }

    public function testProjectDirWithQuotesAndSubshellIsEscaped(): void
    {
        $projectDir = "/srv/it's \$(x)";
        $line = (new ImportQueueSpawner($projectDir, 'prod', false))->launchLine();

        self::assertStringContainsString(escapeshellarg($projectDir . '/bin/console') . ' import:process', $line);
        self::assertStringNotContainsString("'$projectDir/bin/console'", $line);
    }
}
