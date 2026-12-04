<?php

declare(strict_types=1);

namespace App\Service\Import;

use Psr\Log\LoggerInterface;

/**
 * Spawns `bin/console import:process` as a detached, fire-and-forget child process using the
 * server-mandated exec form: `exec("<command> >/dev/null 2>&1 &")`. Symfony Process and proc_open
 * break on our servers, so this class is the one place that launches the import queue drain, and
 * every import (and the admin "Process Queue"/"Retry Queue" buttons) shares it. On Windows (local
 * WAMP) the same command is launched with `start /B` instead.
 *
 * The environment and debug flags are passed as console options (--env, --no-debug) rather than
 * as APP_ENV/APP_DEBUG environment variables, because the server forbids environment assignments
 * in front of the command.
 *
 * The PHP binary is IMPORT_PHP_BINARY when set, otherwise the CLI sibling of the running PHP. A
 * binary older than 8.2 (or one that cannot run) is refused with an Error Log entry instead of
 * starting a worker that would die on the first line (F17).
 *
 * ImportLock's flock is what actually prevents duplicate workers — this class does not check the
 * lock itself; calling it while a drain is already running is harmless, since import:process's own
 * tryAcquire() will just exit immediately (see D6/D9).
 */
final class ImportQueueSpawner
{
    private const LAUNCH_SUFFIX = ' >/dev/null 2>&1 &';

    /** The oldest PHP the app runs on (composer.json "php": ">=8.2"). */
    private const MINIMUM_PHP_VERSION_ID = 80200;

    public function __construct(
        private readonly string $projectDir,
        private readonly string $environment,
        private readonly bool $debug,
        private readonly string $phpBinary = '',
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function spawn(): void
    {
        $phpBinary = $this->phpBinary();

        $version = $this->versionOf($phpBinary);
        if ($version < self::MINIMUM_PHP_VERSION_ID) {
            $this->logger?->error(sprintf(
                'Import queue not started: %s %s. Set IMPORT_PHP_BINARY to the PHP the site runs on (8.2 or newer), or run "php bin/console import:process" from cron.',
                $phpBinary,
                $version === 0 ? 'could not be run' : sprintf('is PHP %d.%d', intdiv($version, 10000), intdiv($version % 10000, 100)),
            ));

            return;
        }

        // Fire-and-forget: the caller (a web request, or another console command) must not block
        // on how long the whole queue takes to drain.
        try {
            if (\DIRECTORY_SEPARATOR === '\\') {
                pclose(popen($this->windowsLaunchLine($phpBinary), 'r'));
            } else {
                exec($this->launchLine());
            }
        } catch (\Throwable $e) {
            $this->logger?->error(sprintf('Import queue not started: %s could not be run (%s).', $phpBinary, $e->getMessage()));
        }
    }

    /**
     * The full string handed to exec(). Public so the exact launch form can be asserted in tests.
     */
    public function launchLine(): string
    {
        return $this->command($this->phpBinary()) . self::LAUNCH_SUFFIX;
    }

    private function windowsLaunchLine(string $phpBinary): string
    {
        return 'start "" /B ' . $this->command($phpBinary) . ' > NUL 2>&1';
    }

    private function command(string $phpBinary): string
    {
        return escapeshellarg($phpBinary)
            . ' ' . escapeshellarg($this->projectDir . '/bin/console')
            . ' import:process --env=' . escapeshellarg($this->environment)
            . ($this->debug ? '' : ' --no-debug');
    }

    /**
     * IMPORT_PHP_BINARY when set. Otherwise: under PHP-FPM, PHP_BINARY is the php-fpm binary, not
     * a CLI interpreter, so look for the sibling CLI binary before falling back to whatever `php`
     * is on the PATH.
     */
    private function phpBinary(): string
    {
        if (trim($this->phpBinary) !== '') {
            return trim($this->phpBinary);
        }

        $candidates = [];
        if (\in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            $candidates[] = PHP_BINARY;
        }
        $candidates[] = PHP_BINDIR . '/php';
        $candidates[] = \dirname(PHP_BINARY) . '/php';
        $candidates[] = str_replace('/sbin/php-fpm', '/bin/php', PHP_BINARY);

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_executable($candidate)) {
                return $candidate;
            }
        }

        return 'php';
    }

    /** PHP_VERSION_ID of $phpBinary, or 0 when it cannot be run. */
    private function versionOf(string $phpBinary): int
    {
        try {
            $output = [];
            $code = 1;
            exec(escapeshellarg($phpBinary) . ' -r ' . escapeshellarg('echo PHP_VERSION_ID;') . ' 2>&1', $output, $code);

            return $code === 0 ? (int) trim(implode('', $output)) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
