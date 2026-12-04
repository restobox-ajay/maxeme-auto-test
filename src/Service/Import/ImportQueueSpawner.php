<?php

declare(strict_types=1);

namespace App\Service\Import;

/**
 * Spawns `bin/console import:process` as a detached, fire-and-forget child process using the
 * server-mandated exec form: `exec("<command> >/dev/null 2>&1 &")`. Symfony Process and proc_open
 * break on our servers, so this class is the one place that launches the import queue drain, and
 * every import (and the admin "Process Queue"/"Retry Queue" buttons) shares it.
 *
 * The environment and debug flags are passed as console options (--env, --no-debug) rather than
 * as APP_ENV/APP_DEBUG environment variables, because the server forbids environment assignments
 * in front of the command.
 *
 * ImportLock's flock is what actually prevents duplicate workers — this class does not check the
 * lock itself; calling it while a drain is already running is harmless, since import:process's own
 * tryAcquire() will just exit immediately (see D6/D9).
 */
final class ImportQueueSpawner
{
    private const LAUNCH_SUFFIX = ' >/dev/null 2>&1 &';

    public function __construct(
        private readonly string $projectDir,
        private readonly string $environment,
        private readonly bool $debug,
    ) {
    }

    public function spawn(): void
    {
        // Fire-and-forget: the caller (a web request, or another console command) must not block
        // on how long the whole queue takes to drain.
        exec($this->launchLine());
    }

    /**
     * The full string handed to exec(). Public so the exact launch form can be asserted in tests.
     */
    public function launchLine(): string
    {
        $command = escapeshellarg($this->phpBinary())
            . ' ' . escapeshellarg($this->projectDir . '/bin/console')
            . ' import:process --env=' . escapeshellarg($this->environment)
            . ($this->debug ? '' : ' --no-debug');

        return $command . self::LAUNCH_SUFFIX;
    }

    /**
     * Under PHP-FPM, PHP_BINARY is the php-fpm binary, not a CLI interpreter, so look for the
     * sibling CLI binary before falling back to whatever `php` is on the PATH.
     */
    private function phpBinary(): string
    {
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
}
