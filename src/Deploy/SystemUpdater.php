<?php

declare(strict_types=1);

namespace App\Deploy;

use App\Service\AuditLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The web side of bin/rbx-install.sh: reports the installed code, the last update and the last check, and launches
 * `update`, `rollback` or `check`. The launch is always exactly `exec("<command> >/dev/null 2>&1 &")` (see {@see self::launchLine()}); the
 * command is the RBX_LAUNCH_COMMAND template (default `bash {script} {mode} --dir {dir}`). Because stdout/stderr go to /dev/null, the script
 * writes what this page shows (status, log, last update, check result) under <dir>/var itself. The script is never started with the dirty
 * override, so a server with local changes refuses here and is fixed by hand.
 *
 * WARNING FOR CODING AGENTS: no proc_open, Symfony Process, shell_exec, popen, setsid, nohup, `bash -c` wrapper, copy of the script into /tmp,
 * env assignment in front of the command, or a non-interactive flag. Our servers are very specific; a test (SystemUpdaterTest::testNoSourceFileStartsAProcessAnyOtherWay) guards this.
 */
class SystemUpdater
{
    public const MODES = ['update', 'rollback'];
    public const DEFAULT_TEMPLATE = 'bash {script} {mode} --dir {dir}';
    /** What every launch is followed by. The only place it is written. */
    private const DETACH = ' >/dev/null 2>&1 &';

    private readonly string $dir;
    private readonly string $launchTemplate;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
        private readonly AuditLogger $auditLogger,
        #[Autowire('%env(default::RBX_LAUNCH_COMMAND)%')]
        ?string $launchTemplate = null,
    ) {
        $this->dir = rtrim((string) (realpath($projectDir) ?: $projectDir), '/');
        $this->launchTemplate = $launchTemplate ?? self::DEFAULT_TEMPLATE;
    }

    /** "1.4.0 (abc1234)": the VERSION file and the checked-out commit, either part left out when unknown. */
    public function currentLabel(): string
    {
        return $this->label($this->dir);
    }

    /** The code `rollback` would return to, or null when none is kept. */
    public function previousLabel(): ?string
    {
        return is_dir($this->dir . '.previous') ? $this->label($this->dir . '.previous') : null;
    }

    public function statusFile(): string
    {
        return $this->dir . '/var/update-status.json';
    }

    public function logFile(): string
    {
        return $this->dir . '/var/update.log';
    }

    private function varFile(string $name): string
    {
        return $this->dir . '/var/' . $name;
    }

    /** @return array<string, mixed>|null */
    private function json(string $file): ?array
    {
        $raw = @file_get_contents($file);
        $data = $raw !== false ? json_decode($raw, true) : null;

        return \is_array($data) ? $data : null;
    }

    /** @return array{state: string, message: string, time: string, epoch: int}|null written by the script */
    public function status(): ?array
    {
        $data = $this->json($this->statusFile());

        return $data !== null && isset($data['state'], $data['message'])
            ? ['state' => (string) $data['state'], 'message' => (string) $data['message'], 'time' => (string) ($data['time'] ?? ''), 'epoch' => (int) ($data['epoch'] ?? (strtotime((string) ($data['time'] ?? '')) ?: 0))]
            : null;
    }

    /** @return array{mode: string, label: string, epoch: int}|null the last finished install, update or rollback (epoch seconds) */
    public function lastUpdate(): ?array
    {
        $data = $this->json($this->varFile('update-last.json'));

        return $data !== null && isset($data['epoch']) && (int) $data['epoch'] > 0
            ? ['mode' => (string) ($data['mode'] ?? 'update'), 'label' => (string) ($data['label'] ?? ''), 'epoch' => (int) $data['epoch']]
            : null;
    }

    /** @return array{state: string, message: string, epoch: int, branch: string, local: string, remote: string, new: bool}|null */
    public function lastCheck(): ?array
    {
        $data = $this->json($this->varFile('update-check.json'));
        if ($data === null || !isset($data['state'], $data['epoch'])) {
            return null;
        }
        $state = (string) $data['state'];
        if ($state === 'checking' && time() - (int) $data['epoch'] >= 60) {
            $state = 'error';   // the check died without answering
            $data['message'] = 'The check did not finish.';
        }

        return [
            'state' => $state, 'message' => (string) ($data['message'] ?? ''), 'epoch' => (int) $data['epoch'],
            'branch' => (string) ($data['branch'] ?? ''), 'local' => (string) ($data['local'] ?? ''), 'remote' => (string) ($data['remote'] ?? ''),
            'new' => ($data['new'] ?? false) === true,
        ];
    }

    public function isChecking(): bool
    {
        return ($this->lastCheck()['state'] ?? '') === 'checking';
    }

    public function logTail(int $lines = 30): string
    {
        $raw = @file_get_contents($this->logFile());
        if ($raw === false) {
            return '';
        }
        $raw = (string) preg_replace('/\e\[[0-9;]*m/', '', $raw);

        return implode("\n", \array_slice(explode("\n", rtrim($raw)), -$lines));
    }

    /** Running now (the script holds the lock), or its "running" status is under a minute old (a crashed run leaves that status behind). */
    public function isActive(): bool
    {
        $pid = (int) @file_get_contents($this->dir . '.update.lock/pid');
        if ($pid > 0 && (\function_exists('posix_kill') ? posix_kill($pid, 0) : is_dir('/proc/' . $pid))) {
            return true;
        }
        $status = $this->status();

        return $status !== null && $status['state'] === 'running' && (time() - $status['epoch']) < 60;
    }

    /** Why a run cannot be launched from the browser, or null when it can. */
    public function startProblem(): ?string
    {
        if (!is_file($this->installerPath())) {
            return 'bin/rbx-install.sh is missing, so this is not an installer-managed folder.';
        }
        if (!is_file($this->dir . '/.env.local')) {
            return 'There is no .env.local, so this is not an installer-managed folder.';
        }
        if (!is_writable(\dirname($this->dir))) {
            return \dirname($this->dir) . ' is not writable by the web server, so the code folder cannot be swapped.';
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!\function_exists('exec') || \in_array('exec', $disabled, true)) {
            return 'This server disables exec, so the update cannot be started from the browser.';
        }

        return self::templateProblem($this->launchTemplate);
    }

    /** Why a launch template is refused, or null. Only the command is configurable; the wrapper never is. */
    public static function templateProblem(string $template): ?string
    {
        $bad = 'RBX_LAUNCH_COMMAND is refused: ';
        if (trim($template) === '') {
            return $bad . 'it is empty.';
        }
        if (preg_match('/\b(nohup|setsid|proc_open|shell_exec|popen)\b/i', $template, $m) === 1) {
            return $bad . $m[1] . ' is not allowed on our servers; the page launches with exec("<command> >/dev/null 2>&1 &") only.';
        }
        if (preg_match('/\b(?:ba|z|da|k)?sh\s+-\w*c\b/i', $template) === 1) {
            return $bad . 'a `bash -c` wrapper is not allowed.';
        }
        if (str_contains($template, '--non-interactive')) {
            return $bad . '--non-interactive is not allowed; the script detects a missing terminal by itself.';
        }
        if (preg_match('/^\s*[A-Za-z_][A-Za-z0-9_]*=/', $template) === 1 || preg_match('~^\s*(?:\S*/)?env(?:\s|$)~', $template) === 1) {
            return $bad . 'an environment assignment in front of the command is not allowed (neither VAR=value nor `env`).';
        }
        if (preg_match('/[;|&<>`\n\r]|\$\(/', $template) === 1) {
            return $bad . 'it must be one plain command (no ; | & < > ` or $( ); the redirect and the background marker are added by the page.';
        }
        if (!str_contains($template, '{mode}')) {
            return $bad . 'it must contain {mode}.';
        }
        if (preg_match_all('/\{([a-z]+)\}/', $template, $m) > 0 && array_diff($m[1], ['script', 'mode', 'dir']) !== []) {
            return $bad . 'only {script}, {mode} and {dir} are placeholders.';
        }

        return null;
    }

    public function sshCommand(string $mode = 'update'): string
    {
        return $this->command($mode);
    }

    /** The command with its placeholders filled in; each value is escapeshellarg'ed, the mode is whitelisted. */
    private function command(string $mode, bool $forceDirty = false): string
    {
        if (!\in_array($mode, [...self::MODES, 'check'], true)) {
            throw new \InvalidArgumentException('Unknown mode.');
        }

        $command = strtr($this->launchTemplate, [
            '{script}' => escapeshellarg($this->installerPath()),
            '{mode}' => escapeshellarg($mode),
            '{dir}' => escapeshellarg($this->dir),
        ]);

        // The Override checkbox on the page: update over uncommitted changes (they are not carried over; they stay in <dir>.previous).
        // A fixed literal flag after the command, never anything the browser sent; only ever for an update.
        return $forceDirty && $mode === 'update' ? $command . ' --force-dirty' : $command;
    }

    /**
     * @internal exposed for tests: the whole string handed to exec(), `<command> >/dev/null 2>&1 &`. The one place the wrapper is built.
     *
     * @throws \RuntimeException when the template is refused
     */
    public function launchLine(string $mode, bool $forceDirty = false): string
    {
        if (($problem = self::templateProblem($this->launchTemplate)) !== null) {
            throw new \RuntimeException($problem);
        }

        return $this->command($mode, $forceDirty) . self::DETACH;
    }

    /**
     * Launches `update` or `rollback` and audits it (the actor and IP come from the request, through AuditLogger). No IP is let through maintenance mode: behind a proxy the client IP would be the proxy's
     * (letting every visitor in mid-swap), and this page's own polling must not boot the app while the code is swapped. The page answers
     * 503 for that minute and picks up again afterwards.
     *
     * @throws \RuntimeException when it cannot start (the reason is the message); that attempt is audited as a failure
     */
    public function start(string $mode, bool $forceDirty = false): void
    {
        if (!\in_array($mode, self::MODES, true)) {
            throw new \InvalidArgumentException('Unknown mode.');
        }
        $action = 'system_' . $mode . '_start';

        try {
            if (($problem = $this->startProblem()) !== null) {
                throw new \RuntimeException($problem);
            }
            if ($this->isActive()) {
                throw new \RuntimeException('An update is already running.');
            }
            exec($this->launchLine($mode, $forceDirty));
        } catch (\RuntimeException $e) {
            $this->auditLogger->log('system', 'SystemUpdate', null, $action, 'Refused: ' . $e->getMessage());

            throw $e;
        }
        $this->auditLogger->log('system', 'SystemUpdate', null, $action, ucfirst($mode) . ' started from ' . $this->currentLabel() . ($forceDirty && $mode === 'update' ? ' (override: local changes on the server ignored)' : ''));
    }

    /**
     * Asks the script whether GitHub has a newer commit (`check`: git ls-remote over the deploy key, read-only). The script writes the answer
     * to var/update-check.json; "checking" is put there first so the page has something to show until it does.
     *
     * @throws \RuntimeException when it cannot start
     */
    public function check(): void
    {
        if (($problem = $this->startProblem()) !== null) {
            throw new \RuntimeException($problem);
        }
        if (!is_dir($this->dir . '/var')) {
            throw new \RuntimeException('There is no var/ folder.');
        }
        file_put_contents($this->varFile('update-check.json'), json_encode(['state' => 'checking', 'message' => 'Asking GitHub', 'epoch' => time()]));
        exec($this->launchLine('check'));
    }

    private function installerPath(): string
    {
        return $this->dir . '/bin/rbx-install.sh';
    }

    private function label(string $dir): string
    {
        $version = trim((string) @file_get_contents($dir . '/VERSION'));
        $commit = $this->commit($dir . '/.git');

        return ($version !== '' ? $version : 'unknown') . ($commit !== null ? ' (' . substr($commit, 0, 7) . ')' : '');
    }

    /** The checked-out commit, read from the git files directly (no `git` process from a web request). */
    private function commit(string $gitDir): ?string
    {
        $head = trim((string) @file_get_contents($gitDir . '/HEAD'));
        if (preg_match('/^[0-9a-f]{40}$/', $head) === 1) {
            return $head;
        }
        if (!str_starts_with($head, 'ref: ')) {
            return null;
        }
        $ref = substr($head, 5);
        $sha = trim((string) @file_get_contents($gitDir . '/' . $ref));
        if (preg_match('/^[0-9a-f]{40}$/', $sha) === 1) {
            return $sha;
        }
        foreach (explode("\n", (string) @file_get_contents($gitDir . '/packed-refs')) as $line) {
            if (preg_match('/^([0-9a-f]{40}) (\S+)$/', trim($line), $m) === 1 && $m[2] === $ref) {
                return $m[1];
            }
        }

        return null;
    }
}
