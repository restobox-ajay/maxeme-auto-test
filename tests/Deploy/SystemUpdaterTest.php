<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Deploy\SystemUpdater;
use App\Entity\AuditLog;
use App\Service\AuditLogger;
use App\Service\DocumentActorResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use PHPUnit\Framework\TestCase;

/**
 * The web side of bin/rbx-install.sh, against a throwaway folder with a fake installer (never the real script).
 * The launch is exactly `exec("<command> >/dev/null 2>&1 &")` and nothing else; these tests are the guard the owner asked for.
 */
final class SystemUpdaterTest extends TestCase
{
    private string $root;
    private string $dir;
    /** @var list<array{string, string}> action, summary */
    private array $audits = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sysupd-' . bin2hex(random_bytes(4));
        $this->dir = $this->root . '/app';
        mkdir($this->dir . '/bin', 0777, true);
        mkdir($this->dir . '/var', 0777, true);
        mkdir($this->dir . '/.git/refs/heads', 0777, true);
        file_put_contents($this->dir . '/VERSION', "1.4.0\n");
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/master\n");
        file_put_contents($this->dir . '/.git/refs/heads/master', str_repeat('ab', 20) . "\n");
        file_put_contents($this->dir . '/.env.local', "APP_ENV=prod\n");
        // The fake installer records its arguments and whether it has a terminal and what extra env it was given, then writes the
        // status and log files itself, as the real script does (stdout is /dev/null).
        file_put_contents($this->dir . '/bin/rbx-install.sh', <<<'SH'
            #!/usr/bin/env bash
            d="$(cd "$(dirname "$0")/.." && pwd)"
            printf '%s\n' "$*" > "$d/../args"
            { [ -t 0 ] && echo tty || echo notty; } > "$d/../tty"
            echo "fake run" > "$d/var/update.log"
            printf '{"state":"done","message":"Updated to 1.5.0","time":"%s","epoch":%s}\n' "$(date -u +%FT%TZ)" "$(date +%s)" > "$d/var/update-status.json"
            SH);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function updater(?string $template = null, ?string $dir = null): SystemUpdater
    {
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $entity): void {
            if ($entity instanceof AuditLog) {
                $this->audits[] = [$entity->getAction(), $entity->getSummary()];
            }
        });
        $audit = new AuditLogger($em, new DocumentActorResolver($this->createStub(Security::class)), new RequestStack());

        return new SystemUpdater($dir ?? $this->dir, $audit, $template);
    }

    private function waitForStatus(): void
    {
        $deadline = microtime(true) + 10;
        while (($this->updater()->status()['state'] ?? '') !== 'done' && microtime(true) < $deadline) {
            usleep(100_000);
        }
    }

    public function testTheLabelIsTheVersionAndTheCheckedOutCommit(): void
    {
        self::assertSame('1.4.0 (ababab' . 'a)', $this->updater()->currentLabel());

        unlink($this->dir . '/.git/refs/heads/master');
        file_put_contents($this->dir . '/.git/packed-refs', "# pack-refs\n" . str_repeat('cd', 20) . " refs/heads/master\n");
        self::assertSame('1.4.0 (cdcdcdc)', $this->updater()->currentLabel(), 'a packed ref is read too');

        self::assertNull($this->updater()->previousLabel(), 'nothing kept, nothing to roll back to');
    }

    /** Guard 1: the string handed to exec() is `<command> >/dev/null 2>&1 &`, for the default template and for a custom one. */
    public function testTheLaunchLineIsTheCommandThenDevNullAndBackgroundForTheDefaultAndACustomTemplate(): void
    {
        $dir = realpath($this->dir);
        $script = escapeshellarg($dir . '/bin/rbx-install.sh');

        self::assertSame('bash ' . $script . " 'update' --dir " . escapeshellarg($dir) . ' >/dev/null 2>&1 &', $this->updater()->launchLine('update'));
        self::assertSame('bash ' . $script . " 'rollback' --dir " . escapeshellarg($dir) . ' >/dev/null 2>&1 &', $this->updater()->launchLine('rollback'));
        self::assertSame('/opt/php83/bin/php ' . $script . " 'check' >/dev/null 2>&1 &", $this->updater('/opt/php83/bin/php {script} {mode}')->launchLine('check'));

        // The Override checkbox: the literal --force-dirty goes after the command, for an update only.
        self::assertSame('bash ' . $script . " 'update' --dir " . escapeshellarg($dir) . ' --force-dirty >/dev/null 2>&1 &', $this->updater()->launchLine('update', true));
        self::assertSame('bash ' . $script . " 'rollback' --dir " . escapeshellarg($dir) . ' >/dev/null 2>&1 &', $this->updater()->launchLine('rollback', true));
    }

    /** The owner (2026-11-18: "force dirty is fine"): a launch command may carry --force-dirty; the wrapper stays the exec form. */
    public function testATemplateMayCarryTheDirtyOverride(): void
    {
        $template = 'bash {script} {mode} --dir {dir} --force-dirty';
        $dir = realpath($this->dir);

        self::assertNull(SystemUpdater::templateProblem($template));
        self::assertSame(
            'bash ' . escapeshellarg($dir . '/bin/rbx-install.sh') . " 'update' --dir " . escapeshellarg($dir) . ' --force-dirty >/dev/null 2>&1 &',
            $this->updater($template)->launchLine('update'),
        );
    }

    /** The mode is whitelisted: it cannot carry a second command. */
    public function testAnUnknownModeIsRefused(): void
    {
        foreach (['update; rm -rf /', 'UPDATE', '', 'update --force-dirty'] as $mode) {
            try {
                $this->updater()->launchLine($mode);
                self::fail('mode accepted: ' . $mode);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->updater()->start('update; rm -rf /');
    }

    /** Guard 2: each of these is refused with a clear error, at launch and in startProblem(). */
    public function testATemplateWithAForbiddenProcessTrickIsRefused(): void
    {
        $forbidden = [
            'nohup bash {script} {mode} --dir {dir}' => 'nohup',
            'setsid bash {script} {mode} --dir {dir}' => 'setsid',
            'php -r "proc_open(1);" {mode}' => 'proc_open',
            'shell_exec {script} {mode}' => 'shell_exec',
            "bash -c 'bash {script} {mode}'" => 'bash -c',
            'sh -c "{script} {mode}"' => 'bash -c',
            'bash {script} {mode} --dir {dir} --non-interactive' => '--non-interactive',
            'FOO=bar bash {script} {mode} --dir {dir}' => 'environment assignment',
            'PATH=/x:$PATH bash {script} {mode}' => 'environment assignment',
            'env FOO=bar bash {script} {mode} --dir {dir}' => 'environment assignment',
            '/usr/bin/env -i bash {script} {mode} --dir {dir}' => 'environment assignment',
            'bash {script} {mode}; rm -rf /' => 'one plain command',
            'bash {script} {mode} && true' => 'one plain command',
            'bash {script} {mode} | tee x' => 'one plain command',
            'bash {script} {mode} > /tmp/x' => 'one plain command',
            'bash {script} --dir {dir}' => '{mode}',
            'bash {script} {mode} {evil}' => 'placeholders',
            '' => 'empty',
        ];
        foreach ($forbidden as $template => $why) {
            $updater = $this->updater($template);
            self::assertStringContainsString($why, (string) SystemUpdater::templateProblem($template), $template);
            self::assertStringContainsString($why, (string) $updater->startProblem(), $template);
            try {
                $updater->launchLine('update');
                self::fail('launched: ' . $template);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('RBX_LAUNCH_COMMAND', $e->getMessage());
            }
        }
        self::assertNull(SystemUpdater::templateProblem(SystemUpdater::DEFAULT_TEMPLATE));
        self::assertNull(SystemUpdater::templateProblem('/usr/bin/bash {script} {mode} --dir {dir}'));
    }

    /** Guard 3: a folder with a space or a quote stays one argument and cannot add a command. */
    public function testPlaceholderValuesAreEscaped(): void
    {
        $evil = $this->root . "/my app's; touch pwned #";
        mkdir($evil . '/bin', 0777, true);
        $line = $this->updater(dir: $evil)->launchLine('update');

        self::assertStringContainsString(escapeshellarg(realpath($evil) . '/bin/rbx-install.sh'), $line);
        self::assertStringContainsString('--dir ' . escapeshellarg(realpath($evil)), $line);
        // Parsed by a real shell, the line is one `bash` command with exactly five words: bash, script, mode, --dir, dir.
        $words = explode("\n", (string) shell_exec('cd ' . escapeshellarg($this->root) . ' && set -- ' . substr($line, 0, -\strlen(' >/dev/null 2>&1 &')) . '; printf "%s\n" "$#" "$1" "$2" "$3" "$4" "$5"'));
        self::assertSame(['5', 'bash', realpath($evil) . '/bin/rbx-install.sh', 'update', '--dir', realpath($evil)], \array_slice($words, 0, 6));
        self::assertFileDoesNotExist($this->root . '/pwned');
    }

    public function testStartLaunchesTheInstallerDetachedAndAuditsItAndTheScriptWritesTheStatusItself(): void
    {
        $this->updater()->start('update');

        $this->waitForStatus();
        self::assertSame('done', $this->updater()->status()['state'] ?? null, 'the script wrote var/update-status.json');
        self::assertGreaterThan(0, $this->updater()->status()['epoch']);
        self::assertSame('update --dir ' . realpath($this->dir), trim((string) file_get_contents($this->root . '/args')), 'no flag but --dir; no --non-interactive, no --force-dirty');
        self::assertSame('notty', trim((string) file_get_contents($this->root . '/tty')), 'started with no terminal');
        self::assertStringContainsString('fake run', $this->updater()->logTail());
        self::assertSame([['system_update_start', 'Update started from 1.4.0 (abababa)']], $this->audits);
    }

    public function testRollbackIsLaunchedTheSameWay(): void
    {
        $this->updater()->start('rollback');

        $this->waitForStatus();
        self::assertSame('rollback --dir ' . realpath($this->dir), trim((string) file_get_contents($this->root . '/args')));
    }

    public function testCheckPutsCheckingFirstAndLaunchesTheCheckMode(): void
    {
        $this->updater()->check();

        $deadline = microtime(true) + 10;
        while (!is_file($this->root . '/args') && microtime(true) < $deadline) {
            usleep(100_000);
        }
        self::assertSame('check --dir ' . realpath($this->dir), trim((string) file_get_contents($this->root . '/args')));
        self::assertSame('checking', $this->updater()->lastCheck()['state'] ?? null, 'the fake script wrote no answer, so "checking" is what is there');
        self::assertTrue($this->updater()->isChecking());

        file_put_contents($this->dir . '/var/update-check.json', json_encode(['state' => 'checking', 'message' => 'x', 'epoch' => time() - 120]));
        self::assertSame('error', $this->updater()->lastCheck()['state'], 'a check that never answered is not "checking" forever');
    }

    public function testTheLastUpdateIsReadFromTheEpochTheScriptWrote(): void
    {
        self::assertNull($this->updater()->lastUpdate());
        file_put_contents($this->dir . '/var/update-last.json', '{"mode":"update","label":"1.5.0 (abc1234)","epoch":1790000000}');

        self::assertSame(['mode' => 'update', 'label' => '1.5.0 (abc1234)', 'epoch' => 1790000000], $this->updater()->lastUpdate());
    }

    public function testAFolderTheInstallerDoesNotManageRefusesAndTheRefusalIsAudited(): void
    {
        unlink($this->dir . '/.env.local');
        $updater = $this->updater();
        self::assertStringContainsString('.env.local', (string) $updater->startProblem());

        try {
            $updater->start('rollback');
            self::fail('a folder with no .env.local must refuse');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('.env.local', $e->getMessage());
        }
        self::assertSame('system_rollback_start', $this->audits[0][0]);
        self::assertStringStartsWith('Refused: ', $this->audits[0][1]);
        self::assertFileDoesNotExist($this->root . '/args', 'nothing was launched');
    }

    public function testARunningUpdateIsNotStartedTwice(): void
    {
        mkdir($this->dir . '.update.lock');
        file_put_contents($this->dir . '.update.lock/pid', (string) getmypid());

        $this->expectExceptionMessage('already running');
        $this->updater()->start('update');
    }

    /**
     * Files that already started a process through Symfony Process BEFORE the hard rule was written down (a dev-only provisioning
     * command). They are the known exceptions, not a licence: the guard below fails for any other file, and nothing in the update
     * system (src/Deploy, the System Update controller) may ever be added here.
     */
    private const LEGACY_PROCESS_USERS = [
        'src/Command/TestInstanceProvisionCommand.php',
    ];

    /**
     * Calls allowed by their EXACT text in one named file, never by file: anything else in that file is still scanned.
     * - The import queue's Windows branch: `&` does not background under cmd.exe, so local WAMP development launches with
     *   `start /B` through popen. It only runs when DIRECTORY_SEPARATOR is '\', i.e. never on our Linux servers.
     * - The import queue's PHP version probe: a SYNCHRONOUS exec that waits for the configured PHP's version (it is refused,
     *   with an Error Log entry, when too old). It detaches nothing, so the detached-launch form does not apply to it.
     */
    private const EXACT_EXCEPTIONS = [
        'src/Service/Import/ImportQueueSpawner.php' => [
            "pclose(popen(\$this->windowsLaunchLine(\$phpBinary), 'r'));",
            "exec(escapeshellarg(\$phpBinary) . ' -r ' . escapeshellarg('echo PHP_VERSION_ID;') . ' 2>&1', \$output, \$code);",
        ],
    ];

    /**
     * Guard 4, the no-list over src/: no proc_open, Symfony Process, shell_exec, popen, setsid, nohup, `bash -c`, copy of a script into
     * the temp dir or `VAR=x command` anywhere in the code that starts processes, and the one exec() in the updater is the exact form.
     */
    public function testNoSourceFileStartsAProcessAnyOtherWay(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), \strlen(\dirname(__DIR__, 2)) + 1);
            $source = (string) file_get_contents($file->getPathname());
            if ($path === 'src/Deploy/SystemUpdater.php') {
                // Its own refusal list names the forbidden words on purpose.
                $source = (string) preg_replace('/public static function templateProblem.*?\n    }\n/s', '', $source);
            }
            $tokens = token_get_all($source);
            $code = '';
            $strings = '';
            foreach ($tokens as $i => $token) {
                if (!\is_array($token)) {
                    $code .= $token;
                    continue;
                }
                if (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true)) {
                    continue;
                }
                if (\in_array($token[0], [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true)) {
                    $strings .= ' ' . $token[1];
                }
                $code .= $token[1];
            }
            if (\in_array($path, self::LEGACY_PROCESS_USERS, true)) {
                continue;
            }
            foreach (self::EXACT_EXCEPTIONS[$path] ?? [] as $allowed) {
                // Only the whole call: `shell_exec(...)` contains the allowed `exec(...)` text, so a match must not start mid-name.
                $code = (string) preg_replace('/(?<![\w>:$\\\\])' . preg_quote($allowed, '/') . '/', '', $code);
            }
            // A method call or declaration (DocumentActor::system(), function system()) is not the PHP function.
            if (preg_match('/(?<![>:\w$])(?<!function )(proc_open|shell_exec|popen|pcntl_exec|passthru|system)\s*\(/', $code, $m) === 1) {
                $offenders[] = $path . ': ' . $m[1] . '()';
            }
            if (preg_match('/Symfony\\\\Component\\\\Process|new\s+Process\b|Process::fromShellCommandline/', $code) === 1) {
                $offenders[] = $path . ': Symfony Process';
            }
            if (preg_match('/\b(nohup|setsid)\b|\b(ba|z|da)?sh\s+-\w*c\b|--non-interactive/i', $strings, $m) === 1 && !str_contains($path, 'Command/')) {
                $offenders[] = $path . ': ' . trim($m[0]) . ' in a string';
            }
            if (str_starts_with($path, 'src/Deploy/') && preg_match('/sys_get_temp_dir|tempnam/', $code) === 1) {
                $offenders[] = $path . ': copies something to the temp dir';
            }
            if (preg_match_all('/(?<![>:\w$])exec\s*\(([^;]*);/', $code, $calls) > 0 && str_starts_with($path, 'src/')) {
                foreach ($calls[0] as $call) {
                    // exec( must be handed the launch line (or a command with the detach suffix), never a bare string with a prefix.
                    if (!str_contains($call, 'launchLine(') && !str_contains($call, "' >/dev/null 2>&1 &'") && !str_contains($call, 'DETACH')) {
                        $offenders[] = $path . ': ' . trim($call);
                    }
                }
            }
        }
        self::assertSame([], $offenders, 'process launching must be exec("<command> >/dev/null 2>&1 &") only (the hard rule)');

        $updater = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Deploy/SystemUpdater.php');
        self::assertSame(2, substr_count($updater, 'exec($this->launchLine('), 'start() and check() each hand exec() the launch line, nothing else');
        self::assertSame(1, substr_count($updater, "' >/dev/null 2>&1 &'"), 'the wrapper is written in exactly one place');
    }
}
