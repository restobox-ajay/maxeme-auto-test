<?php

declare(strict_types=1);

namespace App\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * The ONE cron: bin/rbx-install.sh prints and installs exactly one crontab line, and an update leaves exactly one. The
 * installer's `cron_lines` and `setup_cron` are lifted out of the script and run in bash against a stand-in `crontab`, so this
 * needs no network and no release (tests/installer/e2e.sh runs the whole installer and is not part of verify-fast).
 */
final class InstallerCronTest extends TestCase
{
    private const DIR = '/home/example/app-root';
    private const PHP = '/usr/local/bin/ea-php84';

    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/installer-cron-' . bin2hex(random_bytes(4));
        mkdir($this->work . '/bin', 0777, true);
        // Like the real one: `-l` on an empty table says so on stderr and exits 1.
        file_put_contents($this->work . '/bin/crontab', "#!/bin/sh\ncase \"\$1\" in\n  -l) if [ -f \"" . $this->work . "/table\" ]; then cat \"" . $this->work . "/table\"; else echo 'no crontab for tester' >&2; exit 1; fi ;;\n  -) cat > \"" . $this->work . "/table\" ;;\nesac\n");
        chmod($this->work . '/bin/crontab', 0755);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->work . '/{bin/*,*}', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->work . '/bin');
        @rmdir($this->work);
    }

    private static function expectedLine(string $dir = self::DIR, string $php = self::PHP): string
    {
        return '* * * * * cd ' . $dir . ' && [ ! -f var/maintenance.json ] && flock -n var/cron.lock ' . $php
            . ' bin/console messenger:consume async --time-limit=3550 --sleep=5 --memory-limit=128M --env=prod >> var/log/messenger.log 2>&1';
    }

    /** Runs the two functions out of the real script; $path is the PATH the snippet sees (the stand-in crontab first). @return array{string, int} output and exit code */
    private function bash(string $snippet, ?string $path = null): array
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/bin/rbx-install.sh');
        self::assertSame(1, preg_match('/^cron_lines\(\) \{.*?^\}\n/ms', $source, $cronLines));
        self::assertSame(1, preg_match('/^setup_cron\(\) \{.*?^\}\n/ms', $source, $setupCron));
        self::assertSame(1, preg_match('/^refresh_cron\(\) \{.*?^\}\n/ms', $source, $refreshCron));
        $code = 'set -euo pipefail; PHP=' . escapeshellarg(self::PHP) . '; SKIP_CRON=0; confirm() { return 0; }; info() { :; }; warn() { printf "WARN %s\n" "$*"; };'
            . "\n" . $cronLines[0] . $setupCron[0] . $refreshCron[0] . "\n" . $snippet;
        $process = proc_open(['bash', '-c', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['PATH' => $path ?? ($this->work . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'))]);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [$out, proc_close($process)];
    }

    /** @return list<string> */
    private function table(): array
    {
        $table = (string) @file_get_contents($this->work . '/table');

        return array_values(array_filter(explode("\n", $table), static fn (string $l): bool => $l !== ''));
    }

    public function testItPrintsExactlyTheOneLineWithFlockAndTheMaintenanceGuard(): void
    {
        [$out, $exit] = $this->bash('cron_lines ' . escapeshellarg(self::DIR));

        self::assertSame(0, $exit);
        self::assertSame(self::expectedLine() . "\n", $out);
    }

    public function testTheLineUsesThePhpTheInstallerWasGiven(): void
    {
        [$out] = $this->bash('PHP=/opt/php/bin/php; cron_lines ' . escapeshellarg('/srv/site'));

        self::assertSame(self::expectedLine('/srv/site', '/opt/php/bin/php') . "\n", $out);
    }

    public function testWithoutFlockTheLineRunsTheWorkerUnlockedAndFor55SecondsOnly(): void
    {
        // An empty PATH: `command -v flock` finds nothing. cron_lines needs only builtins.
        [$out] = $this->bash('cron_lines ' . escapeshellarg(self::DIR), '/nonexistent');

        self::assertSame(
            '* * * * * cd ' . self::DIR . ' && [ ! -f var/maintenance.json ] && ' . self::PHP
            . " bin/console messenger:consume async --time-limit=55 --sleep=5 --memory-limit=128M --env=prod >> var/log/messenger.log 2>&1\n",
            $out,
        );
        self::assertStringNotContainsString('3550', $out, 'no guard, no hour-long worker');
    }

    public function testThereIsNoSecondLineAndNoPruneLine(): void
    {
        [$out] = $this->bash('cron_lines ' . escapeshellarg(self::DIR));

        self::assertCount(1, array_filter(explode("\n", $out)));
        self::assertStringContainsString('messenger:consume async', $out, 'the worker reads the async transport only, never the failed one');
        self::assertStringNotContainsString('--all', $out);
    }

    public function testSetupCronInstallsTheOneLineIntoAnEmptyCrontab(): void
    {
        [$out, $exit] = $this->bash('setup_cron ' . escapeshellarg(self::DIR));

        self::assertSame(0, $exit, $out);
        self::assertSame([self::expectedLine()], $this->table());
        self::assertStringNotContainsString('WARN', $out, 'with flock present there is nothing to warn about');
    }

    public function testWithoutFlockSetupCronStillInstallsTheLineButSaysWhyItIsRisky(): void
    {
        // A PATH holding only the stand-in crontab and the two tools the installer and the stand-in use: `command -v flock` finds nothing.
        foreach (['awk', 'cat'] as $tool) {
            symlink(trim((string) shell_exec('command -v ' . $tool)), $this->work . '/bin/' . $tool);
        }

        [$out] = $this->bash('setup_cron ' . escapeshellarg(self::DIR), $this->work . '/bin');

        self::assertStringContainsString('WARN flock was not found', $out);
        self::assertSame([
            '* * * * * cd ' . self::DIR . ' && [ ! -f var/maintenance.json ] && ' . self::PHP
            . ' bin/console messenger:consume async --time-limit=55 --sleep=5 --memory-limit=128M --env=prod >> var/log/messenger.log 2>&1',
        ], $this->table());
    }

    public function testSetupCronRemovesThisFoldersOldWorkerLinesAndKeepsEverythingElse(): void
    {
        $other = '* * * * * cd /home/example/other-app && /usr/bin/php bin/console messenger:consume async --time-limit=55';
        file_put_contents($this->work . '/table', implode("\n", [
            '* * * * * unrelated-job',
            '* * * * * cd ' . self::DIR . ' && [ ! -f var/maintenance.json ] && flock -n var/log/messenger-consume.lock ' . self::PHP . ' bin/console messenger:consume async --time-limit=55 --memory-limit=128M --quiet --env=prod >> var/log/messenger.log 2>&1',
            $other,
            '30 4 * * 1 backup.sh',
        ]) . "\n");

        $this->bash('setup_cron ' . escapeshellarg(self::DIR));

        self::assertSame(
            ['* * * * * unrelated-job', $other, '30 4 * * 1 backup.sh', self::expectedLine()],
            $this->table(),
            'the old line is gone, nothing else was touched, and exactly one line of this folder remains',
        );
    }

    public function testRunningTheInstallerAgainLeavesExactlyOneLine(): void
    {
        $this->bash('setup_cron ' . escapeshellarg(self::DIR));
        $this->bash('setup_cron ' . escapeshellarg(self::DIR));
        $this->bash('PHP=/opt/php/bin/php; setup_cron ' . escapeshellarg(self::DIR));

        self::assertSame([self::expectedLine(self::DIR, '/opt/php/bin/php')], $this->table(), 'an update replaces the line, it never adds one');
    }

    public function testAnUpdateMovesThisFoldersOldDocumentedLineOntoTheCurrentOne(): void
    {
        $other = '* * * * * cd /home/example/other-app && /usr/bin/php bin/console messenger:consume async --time-limit=55';
        file_put_contents($this->work . '/table', implode("\n", [
            '* * * * * unrelated-job',
            '* * * * * cd ' . self::DIR . ' && mkdir -p var/log && php bin/console messenger:consume async --time-limit=55 --limit=100 >> var/log/messenger.log 2>&1',
            $other,
        ]) . "\n");

        [$out, $exit] = $this->bash('refresh_cron ' . escapeshellarg(self::DIR));

        self::assertSame(0, $exit, $out);
        self::assertSame(['* * * * * unrelated-job', $other, self::expectedLine()], $this->table());
    }

    public function testAnUpdateReplacesTheOneLineWithoutAddingASecond(): void
    {
        $this->bash('setup_cron ' . escapeshellarg(self::DIR));

        $this->bash('refresh_cron ' . escapeshellarg(self::DIR));

        self::assertSame([self::expectedLine()], $this->table());
    }

    public function testAnUpdateLeavesAnInstallWithNoCronOfItsOwnAlone(): void
    {
        file_put_contents($this->work . '/table', "* * * * * unrelated-job\n* * * * * cd /home/example/other-app && php bin/console messenger:consume async\n");

        $this->bash('refresh_cron ' . escapeshellarg(self::DIR));

        self::assertSame(['* * * * * unrelated-job', '* * * * * cd /home/example/other-app && php bin/console messenger:consume async'], $this->table());
    }

    public function testAnUpdateWithNoCrontabAtAllAddsNone(): void
    {
        [$out, $exit] = $this->bash('refresh_cron ' . escapeshellarg(self::DIR));

        self::assertSame(0, $exit, $out);
        self::assertFileDoesNotExist($this->work . '/table');
    }

    public function testNoCronAlsoKeepsTheUpdateAwayFromTheCrontab(): void
    {
        $old = '* * * * * cd ' . self::DIR . ' && php bin/console messenger:consume async --time-limit=55';
        file_put_contents($this->work . '/table', $old . "\n");

        $this->bash('SKIP_CRON=1; refresh_cron ' . escapeshellarg(self::DIR));

        self::assertSame([$old], $this->table());
    }

    public function testNoCronLeavesTheCrontabAlone(): void
    {
        file_put_contents($this->work . '/table', "* * * * * unrelated-job\n");

        $this->bash('SKIP_CRON=1; setup_cron ' . escapeshellarg(self::DIR));

        self::assertSame(['* * * * * unrelated-job'], $this->table());
    }
}
