<?php

declare(strict_types=1);

namespace App\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * Where bin/rbx-install.sh gets its code and how it swaps it in: the deploy key (<app dir>/var/.deploy_key or --deploy-key, never in
 * git) and pinned GitHub host key, main before master, the vendor/-first fetch, the dirty check, the content swap that never touches the
 * app folder itself, and the 700 backups. The script's functions are lifted out and run in bash against local git repositories and
 * throwaway folders, with no network and no ssh (a stand-in `ssh`/`ssh-keygen` on PATH). The whole installer runs in tests/installer/e2e.sh.
 */
final class InstallerSourceTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/installer-source-' . bin2hex(random_bytes(4));
        mkdir($this->work . '/bin', 0777, true);
        foreach (['ssh', 'ssh-keygen'] as $tool) {
            file_put_contents($this->work . '/bin/' . $tool, "#!/bin/sh\n[ \"\$1\" != -l ] || echo '256 SHA256:fake key (ED25519)'\nexit 0\n");
            chmod($this->work . '/bin/' . $tool, 0755);
        }
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwX ' . escapeshellarg($this->work) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->work));
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    private static function functions(string ...$names): string
    {
        $source = (string) file_get_contents(self::root() . '/bin/rbx-install.sh');
        $code = '';
        foreach ($names as $name) {
            self::assertSame(1, preg_match('/^' . preg_quote($name, '/') . '\(\)\s+\{(?:[^\n]*\}\n|.*?^\}\n)/ms', $source, $m), $name);
            $code .= $m[0];
        }
        self::assertSame(1, preg_match('/^GITHUB_HOST_KEY=.*\n/m', $source, $hostKey));
        self::assertSame(1, preg_match('/^CARRY_PATHS=.*\n/m', $source, $carry));

        return $hostKey[0] . $carry[0] . 'CARRY_ALL=""; SWAP_MARKER=""' . "\n" . $code;
    }

    /** @return array{string, int} output and exit code */
    private function bash(string $code, array $env = []): array
    {
        $script = 'set -euo pipefail; WORK=' . escapeshellarg($this->work) . '; info() { echo "INFO $*"; }; warn() { echo "WARN $*"; }; die() { echo "DIE $*"; exit 1; }' . "\n" . $code;
        $process = proc_open(['bash', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->work, $env + [
            'PATH' => $this->work . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'),
            'HOME' => $this->work,
            'GIT_AUTHOR_NAME' => 't', 'GIT_AUTHOR_EMAIL' => 't@example.com', 'GIT_COMMITTER_NAME' => 't', 'GIT_COMMITTER_EMAIL' => 't@example.com',
        ]);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [$out, proc_close($process)];
    }

    private function repo(string ...$branches): string
    {
        $origin = $this->work . '/origin.git';
        $this->bash(sprintf(
            'git init -q --bare %1$s && git init -q -b %2$s src && cd src && echo a > f && git add f && git commit -qm one && git push -q %1$s %2$s %3$s',
            escapeshellarg($origin),
            $branches[0],
            implode(' ', array_map(static fn (string $b): string => 'HEAD:refs/heads/' . $b, \array_slice($branches, 1))),
        ));

        return 'file://' . $origin;
    }

    /** @return array{string, int} */
    private function ssh(string $env = '', array $vars = []): array
    {
        return $this->bash(self::functions('git_setup') . 'REPO_URL=git@github.com:o/r.git; DEPLOY_KEY_ARG=""; DEPLOY_KEY_SRC=""; DIR="$WORK/app"; ' . $env . ' git_setup; echo "CMD $GIT_SSH_COMMAND"; cat "$WORK/known_hosts"; stat -c %a "$WORK/deploy_key"; echo "SRC $DEPLOY_KEY_SRC"', $vars);
    }

    private function key(string $path, int $mode = 0600): void
    {
        @mkdir(\dirname($path), 0777, true);
        file_put_contents($path, "-----BEGIN OPENSSH PRIV" . "ATE KEY-----\nAAAA\n-----END OPENSSH PRIV" . "ATE KEY-----\n");
        chmod($path, $mode);
    }

    public function testAnSshUrlUsesTheDeployKeyAndOnlyGithubsPinnedHostKey(): void
    {
        $this->key($this->work . '/key');

        [$out, $code] = $this->ssh('', ['RBX_DEPLOY_KEY_FILE' => $this->work . '/key']);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('CMD ssh -i ' . $this->work . '/deploy_key -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=' . $this->work . '/known_hosts', $out);
        self::assertStringContainsString("github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl\n600", $out, 'the pinned key, and the key file is private');
    }

    /** A fake Composer outside every default place: PHP runs it and it answers like Composer. */
    private function fakeComposer(): string
    {
        @mkdir($this->work . '/elsewhere', 0777, true);
        file_put_contents($this->work . '/elsewhere/composer', "<?php echo \"Composer version 2.8.0\\n\";\n");
        @mkdir($this->work . '/app', 0777, true);
        file_put_contents($this->work . '/app/.env.local', "APP_ENV=prod\n");

        return $this->work . '/elsewhere/composer';
    }

    private function findComposer(string $path): array
    {
        $code = self::functions('env_setting', 'set_env_setting', 'remember_composer', 'find_composer')
            . 'DIR=' . escapeshellarg($this->work . '/app') . '; PHP=' . escapeshellarg(\PHP_BINARY) . '; COMPOSER_BIN=""; COMPOSER=""' . "\n"
            . 'find_composer; echo "COMPOSER $COMPOSER"';

        return $this->bash($code, ['PATH' => $path]);
    }

    /** SSH: `composer` is on the login PATH. The run records where it was, so the admin page's run (a bare PATH) uses the same one. */
    public function testARunRecordsTheComposerItFoundAsRbxComposer(): void
    {
        $composer = $this->fakeComposer();

        [$out, $code] = $this->findComposer($this->work . '/elsewhere:/usr/bin:/bin');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('COMPOSER ' . $composer, $out);
        self::assertStringContainsString('RBX_COMPOSER=' . $composer . "\n", (string) file_get_contents($this->work . '/app/.env.local'));
    }

    /** The admin page: PHP-FPM's bare PATH has no composer; the recorded RBX_COMPOSER is used and nothing is downloaded. */
    public function testTheAdminPagesBarePathUsesTheRecordedComposerAndInstallsNothing(): void
    {
        $composer = $this->fakeComposer();
        file_put_contents($this->work . '/app/.env.local', 'RBX_COMPOSER=' . $composer . "\n", \FILE_APPEND);

        [$out, $code] = $this->findComposer('/usr/bin:/bin');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('COMPOSER ' . $composer, $out);
        self::assertStringNotContainsString('Composer not found', $out);
    }

    /**
     * Hosts switch allow_url_fopen off, and Composer's setup script downloads Composer with it. The one rootless install therefore
     * runs `php -d allow_url_fopen=1`. The stand-in PHP below fails the way such a host does (no -d, no download), and the real
     * `curl` is replaced, so nothing touches the network. The hosting-path candidates are cut from the lifted function so this
     * sandbox's own Composer cannot satisfy the lookup before the download branch.
     */
    public function testTheRootlessComposerInstallRunsItsDownloadWithAllowUrlFopenOn(): void
    {
        $realPhp = escapeshellarg(\PHP_BINARY);
        file_put_contents($this->work . '/bin/php-wrap', <<<SH
            #!/bin/bash
            case " \$* " in
              *" --install-dir="*)
                case " \$* " in *" -d allow_url_fopen=1 "*) ;; *) echo "allow_url_fopen is off on this host" >&2; exit 1 ;; esac
                echo "\$*" > "{$this->work}/setup.args"
                for a in "\$@"; do case \$a in --install-dir=*) d=\${a#*=} ;; esac; done
                printf '<?php echo "Composer version 2.8.0\\n";' > "\$d/composer"
                exit 0 ;;
            esac
            exec {$realPhp} "\$@"
            SH);
        file_put_contents($this->work . '/bin/curl', <<<SH
            #!/bin/bash
            if [ "\$2" = "-o" ] || [ "\$3" = "-o" ]; then echo '<?php // setup' > "{$this->work}/composer-setup.php"; exit 0; fi
            sha384sum "{$this->work}/composer-setup.php" | cut -d' ' -f1
            SH);
        chmod($this->work . '/bin/php-wrap', 0755);
        chmod($this->work . '/bin/curl', 0755);
        @mkdir($this->work . '/app', 0777, true);
        file_put_contents($this->work . '/app/.env.local', "APP_ENV=prod\n");

        $source = self::functions('env_setting', 'set_env_setting', 'remember_composer', 'find_composer');
        $cut = str_replace(' \\' . "\n" . '        /opt/cpanel/composer/bin/composer /usr/local/bin/composer /usr/bin/composer "$home/bin/composer" "$home/composer.phar"; do', '; do', $source);
        self::assertNotSame($source, $cut, 'the hosting-path candidates were not found in find_composer');

        [$out, $code] = $this->bash($cut . 'DIR=' . escapeshellarg($this->work . '/app') . '; PHP=' . escapeshellarg($this->work . '/bin/php-wrap') . '; COMPOSER_BIN=""; COMPOSER=""' . "\n"
            . 'find_composer; echo "COMPOSER $COMPOSER"', ['PATH' => $this->work . '/bin:/usr/bin:/bin']);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Composer not found; installing it', $out);
        self::assertStringContainsString('-d allow_url_fopen=1 ', (string) file_get_contents($this->work . '/setup.args'), 'the setup script runs with allow_url_fopen on');
        self::assertStringContainsString('COMPOSER ' . $this->work . '/.local/bin/composer', $out);
        self::assertStringContainsString('RBX_COMPOSER=' . $this->work . "/.local/bin/composer\n", (string) file_get_contents($this->work . '/app/.env.local'), 'the install is recorded too');
    }

    public function testAnUpdateFindsTheKeyAtVarDeployKey(): void
    {
        $this->key($this->work . '/app/var/.deploy_key');

        [$out, $code] = $this->ssh();

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('SRC ' . $this->work . '/app/var/.deploy_key', $out);
    }

    public function testTheDeployKeyOptionBeatsTheAppFolderAndTheTestHookBeatsBoth(): void
    {
        $this->key($this->work . '/app/var/.deploy_key');
        $this->key($this->work . '/given');
        $this->key($this->work . '/hook');

        [$out] = $this->ssh('DEPLOY_KEY_ARG="$WORK/given";');
        self::assertStringContainsString('SRC ' . $this->work . '/given', $out);
        [$out] = $this->ssh('DEPLOY_KEY_ARG="$WORK/given";', ['RBX_DEPLOY_KEY_FILE' => $this->work . '/hook']);
        self::assertStringContainsString('SRC ' . $this->work . '/hook', $out);
    }

    public function testAGroupOrWorldReadableKeyIsRefusedWithChmod600(): void
    {
        foreach ([0640, 0644, 0604, 0660] as $mode) {
            $this->key($this->work . '/app/var/.deploy_key', $mode);
            [$out, $code] = $this->ssh();
            self::assertSame(1, $code, decoct($mode) . ': ' . $out);
            self::assertStringContainsString('chmod 600', $out);
            self::assertStringNotContainsString('CMD ssh', $out);
        }
        foreach ([0600, 0400] as $mode) {
            $this->key($this->work . '/app/var/.deploy_key', $mode);
            [$out, $code] = $this->ssh();
            self::assertSame(0, $code, decoct($mode) . ': ' . $out);
        }
    }

    public function testAMissingKeyNamesWhereToPutIt(): void
    {
        [$out, $code] = $this->ssh();

        self::assertSame(1, $code);
        self::assertStringContainsString('DIE No deploy key', $out);
        self::assertStringContainsString($this->work . '/app/var/.deploy_key', $out);
        self::assertStringContainsString('--deploy-key', $out);
    }

    public function testAFileThatIsNotAPrivateKeyIsRefused(): void
    {
        file_put_contents($this->work . '/app-token', "github_pat_abc\n");
        chmod($this->work . '/app-token', 0600);

        [$out, $code] = $this->ssh('DEPLOY_KEY_ARG="$WORK/app-token";');

        self::assertSame(1, $code);
        self::assertStringContainsString('not a private key', $out);
    }

    public function testInstallKeepsTheGivenKeyAtVarDeployKeyWithMode600(): void
    {
        $this->key($this->work . '/given', 0400);
        $fn = self::functions('remember_deploy_key');

        [$out, $rc] = $this->bash($fn . 'DIR="$WORK/app"; mkdir -p "$DIR"; DEPLOY_KEY_SRC="$WORK/given"; umask 022; remember_deploy_key; stat -c %a "$DIR/var/.deploy_key"; cmp "$WORK/given" "$DIR/var/.deploy_key" && echo SAME');
        self::assertSame(0, $rc, $out);
        self::assertStringContainsString("600\nSAME", $out);

        [$out] = $this->bash($fn . 'DIR="$WORK/app2"; mkdir -p "$DIR"; DEPLOY_KEY_SRC=""; remember_deploy_key; [ ! -e "$DIR/var/.deploy_key" ] && echo NONE');
        self::assertStringContainsString('NONE', $out, 'no key given, none written');
    }

    // ---- the carried per-server files and var/ ----

    public function testAnUpdateKeepsVarDeployKeyAndItNeverReachesABackup(): void
    {
        $fns = self::functions('backup_dbs', 'secure_backups');
        [$out, $rc] = $this->bash($fns . 'db_relpath() { echo var/data.db; }; copy_db() { cp "$1" "$2"; }
            DIR="$WORK/app"; mkdir -p "$DIR/var"; echo k > "$DIR/var/.deploy_key"; chmod 600 "$DIR/var/.deploy_key"; echo db > "$DIR/var/data.db"; echo e > "$DIR/.env.local"
            backup_dbs "$WORK/bk"; ls -A "$WORK/bk"');

        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('data.db', $out);
        self::assertStringNotContainsString('deploy_key', $out, 'the backup holds no key');
    }

    // ---- 2.1 / 2.2 / 3: a temp folder next to the app, vendor/ copied in first, then the code fetched into it ----

    public function testTheTempFolderIsNextToTheAppAndDoesNotExistYet(): void
    {
        [$out, $code] = $this->bash(self::functions('new_temp_dir') . 'mkdir -p "$WORK/parent/app" "$WORK/parent/temp-1"; d="$(new_temp_dir "$WORK/parent")"; echo "T $d"; [ ! -e "$d" ] && echo FRESH; w="$(new_temp_dir "$WORK/not-writable-because-missing")"; echo "W $w"');

        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('#^T ' . preg_quote($this->work, '#') . '/parent/temp-\d+$#m', $out);
        self::assertStringContainsString('FRESH', $out);
        self::assertMatchesRegularExpression('#^W ' . preg_quote($this->work, '#') . '/temp-\d+$#m', $out, 'a parent that is not writable stages in the work dir instead');
    }

    /** The existing vendor/ must already be in the temp folder when git first touches it, and it must survive the forced checkout. */
    public function testVendorIsCopiedIntoTheTempFolderBeforeTheCodeIsFetched(): void
    {
        $url = $this->repo('main');
        $realGit = trim((string) shell_exec('command -v git'));
        file_put_contents($this->work . '/bin/git', "#!/bin/bash\n"
            . 'for a in "$@"; do [ "$a" = fetch ] && { [ -f "$RBX_TEST_TEMP/vendor/composer/installed.json" ] && echo "VENDOR-BEFORE-FETCH" >> "$RBX_TEST_LOG" || echo "NO-VENDOR-AT-FETCH" >> "$RBX_TEST_LOG"; }; done' . "\n"
            . 'exec ' . escapeshellarg($realGit) . ' "$@"' . "\n");
        chmod($this->work . '/bin/git', 0755);

        [$out, $code] = $this->bash(self::functions('fetch_latest') . 'REPO_URL=' . escapeshellarg($url) . '; BRANCH=main; LATEST_SHA=x
            DIR="$WORK/app"; mkdir -p "$DIR/vendor/composer"; echo "{}" > "$DIR/vendor/composer/installed.json"; echo old > "$DIR/vendor/marker"
            export RBX_TEST_TEMP="$WORK/temp-1" RBX_TEST_LOG="$WORK/fetch.log"
            fetch_latest "$WORK/temp-1"
            echo "MODE $(stat -c %a "$WORK/temp-1")"; echo "SHA $LATEST_SHA"; cat "$WORK/temp-1/f"; echo "VENDOR $(cat "$WORK/temp-1/vendor/marker")"
            git -C "$WORK/temp-1" rev-parse --abbrev-ref HEAD; git -C "$WORK/temp-1" status --porcelain | head -3');

        self::assertSame(0, $code, $out);
        self::assertSame("VENDOR-BEFORE-FETCH\n", (string) file_get_contents($this->work . '/fetch.log'), 'vendor/ was copied in first');
        self::assertStringContainsString('MODE 700', $out, 'the temp folder is private (it holds a copy of the database during a rehearsal)');
        self::assertMatchesRegularExpression('/^SHA [0-9a-f]{40}$/m', $out);
        self::assertStringContainsString("a\nVENDOR old\nmain\n", $out, 'the code is checked out, vendor/ survived the forced checkout, on the branch');
        self::assertStringContainsString('Seeding vendor/', $out);
    }

    public function testFetchingWorksWithNoVendorToSeedAndRefusesAFolderThatExists(): void
    {
        $url = $this->repo('master');
        [$out, $code] = $this->bash(self::functions('fetch_latest') . 'REPO_URL=' . escapeshellarg($url) . '; BRANCH=master; LATEST_SHA=x; DIR="$WORK/none"
            fetch_latest "$WORK/temp-2"; [ ! -e "$WORK/temp-2/vendor" ] && echo NO_VENDOR; mkdir "$WORK/temp-3"; fetch_latest "$WORK/temp-3"');

        self::assertSame(1, $code);
        self::assertStringContainsString('NO_VENDOR', $out);
        self::assertStringContainsString('DIE Could not create the temporary folder', $out, 'a folder that already exists is never reused');
    }

    // ---- 13 / 16: THE APP FOLDER ITSELF IS NEVER RENAMED, MOVED, DELETED OR RECREATED ----

    private const SWAP = ['load_carry', 'is_carried', 'is_carry_parent', 'move_entries', 'prune_empty', 'swap_marker', 'content_swap', 'undo_swap', 'swap_done'];

    /** A live install and the new release's staging tree, as the swap sees them. */
    private function tree(): string
    {
        return 'DIR="$WORK/app"; STG="$WORK/temp-9"; OLD="$WORK/app.old-1"
            rm -rf "$WORK/app" "$WORK/temp-9" "$WORK/app.old-1"
            mkdir -p "$DIR" "$STG"; chmod 750 "$DIR"
            cd "$DIR"; mkdir -p bin src vendor/composer public/assets public/uploads config/secrets/prod var/backups var/cache cgi-bin .git
            echo old-console > bin/console; echo old-a > src/a.php; echo old-v > vendor/composer/x; echo old-index > public/index.php; echo old-css > public/assets/a.css
            echo old-htaccess > public/.htaccess; echo photo > public/uploads/p.jpg; echo ini > public/.user.ini; echo err > public/error_log
            echo old-cfg > config/a.yaml; echo secret > config/secrets/prod/prod.decrypt.private.php; echo env > .env.local; echo envp > .env.prod.local; echo oldphp > .env.local.php
            chmod 700 var/backups; echo db > var/data_prod.db; echo bk > var/backups/b; echo key > var/.deploy_key; chmod 600 var/.deploy_key; echo c > var/cache/c; echo host > .htaccess; echo cgi > cgi-bin/x; echo HEAD-old > .git/HEAD; echo 1.0 > VERSION
            cd "$STG"; mkdir -p bin src vendor/composer public/assets config var/log .git
            echo new-console > bin/console; echo new-b > src/b.php; echo new-v > vendor/composer/y; echo new-index > public/index.php; echo new-css > public/assets/b.css
            echo new-htaccess > public/.htaccess; echo new-cfg > config/new.yaml; echo 2.0 > VERSION; : > var/log/.gitkeep; echo HEAD-new > .git/HEAD; echo STAGED-ENV > .env.local
            cd "$WORK"
            snap() { (cd "$1" && { find . -mindepth 1 -type d -printf "d %p %m\\n"; find . -mindepth 1 -type f -printf "f %p %m\\n"; find . -type f -exec md5sum {} +; } | sort); }
';
    }

    public function testTheContentSwapKeepsTheAppFolderAndPublicAsTheSameDirectoriesAndLeavesPerServerFilesAlone(): void
    {
        [$out, $code] = $this->bash(self::functions(...self::SWAP) . $this->tree() . '
            inode_dir="$(stat -c %i "$DIR")"; inode_pub="$(stat -c %i "$DIR/public")"; mode_dir="$(stat -c %a "$DIR")"; inode_var="$(stat -c %i "$DIR/var")"
            content_swap "$STG" "$OLD"
            echo "SAME_DIR $([ "$(stat -c %i "$DIR")" = "$inode_dir" ] && echo yes || echo NO)"
            echo "SAME_PUBLIC $([ "$(stat -c %i "$DIR/public")" = "$inode_pub" ] && echo yes || echo NO)"
            echo "SAME_VAR $([ "$(stat -c %i "$DIR/var")" = "$inode_var" ] && echo yes || echo NO)"
            echo "MODE $(stat -c %a "$DIR") was $mode_dir"; echo "OLDMODE $(stat -c %a "$OLD")"
            echo "NEW $(cat "$DIR/VERSION") $(cat "$DIR/bin/console") $(cat "$DIR/public/index.php") $(cat "$DIR/vendor/composer/y") $(cat "$DIR/config/new.yaml") $(cat "$DIR/public/.htaccess") $(cat "$DIR/.git/HEAD")"
            echo "GONE $(ls "$DIR/src" "$DIR/vendor/composer" "$DIR/public/assets" "$DIR/config" | tr "\n" " ")"
            echo "OLD $(cat "$OLD/VERSION") $(cat "$OLD/bin/console") $(cat "$OLD/public/index.php") $(cat "$OLD/vendor/composer/x") $(cat "$OLD/public/assets/a.css") $(cat "$OLD/public/error_log") $(cat "$OLD/.git/HEAD") $(cat "$OLD/.env.local.php")"
            echo "CARRIED $(cat "$DIR/.env.local") $(cat "$DIR/.env.prod.local") $(cat "$DIR/public/uploads/p.jpg") $(cat "$DIR/public/.user.ini") $(cat "$DIR/config/secrets/prod/prod.decrypt.private.php") $(cat "$DIR/.htaccess") $(cat "$DIR/cgi-bin/x")"
            echo "VAR $(cat "$DIR/var/data_prod.db") $(cat "$DIR/var/backups/b") $(stat -c %a "$DIR/var/.deploy_key") $(ls "$DIR/var" | tr "\n" " ")"
            echo "NOT_CARRIED_IN_OLD $(ls -A "$OLD" | tr "\n" " ")"; echo "OLDPUBLIC $(ls -A "$OLD/public" | tr "\n" " ")"
            echo "MARKER $(cat "$DIR/var/backups/.swap" | tr "\n" " ")"');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString("SAME_DIR yes\nSAME_PUBLIC yes\nSAME_VAR yes\n", $out, 'the app folder and public/ keep their inode: never renamed, moved or recreated');
        self::assertStringContainsString("MODE 750 was 750\nOLDMODE 700\n", $out, 'the folder keeps its mode; the backup folder is private');
        self::assertStringContainsString('NEW 2.0 new-console new-index new-v new-cfg new-htaccess HEAD-new', $out);
        self::assertMatchesRegularExpression('#GONE \S+/app/config: new\.yaml secrets\s+\S+/app/public/assets: b\.css\s+\S+/app/src: b\.php\s+\S+/app/vendor/composer: y\s#', $out, 'no old code is left in the live folder');
        self::assertStringContainsString('OLD 1.0 old-console old-index old-v old-css err HEAD-old oldphp', $out, 'every old entry, public/error_log included, is in the backup folder');
        self::assertStringContainsString('CARRIED env envp photo ini secret host cgi', $out, 'the staged .env.local never replaces the server one');
        self::assertStringContainsString('VAR db bk 600 backups cache data_prod.db', $out);
        self::assertMatchesRegularExpression('/MARKER src=.*temp-9 dst=.*app\.old-1 phase=done/', $out);
        self::assertStringContainsString("NOT_CARRIED_IN_OLD .env.local.php .git VERSION bin config public src vendor \n", $out, 'nothing carried or in var/ was moved out of the app folder');
        self::assertStringContainsString("OLDPUBLIC .htaccess assets error_log index.php \n", $out, 'only the non-carried public/ entries moved; uploads and .user.ini stayed');
    }

    public function testUndoingTheSwapPutsEveryFileBackAndTheAppFolderStillNeverMoved(): void
    {
        [$out, $code] = $this->bash(self::functions(...self::SWAP) . $this->tree() . '
            snap "$DIR" > "$WORK/before.txt"; inode_dir="$(stat -c %i "$DIR")"; inode_pub="$(stat -c %i "$DIR/public")"
            content_swap "$STG" "$OLD"
            undo_swap
            snap "$DIR" > "$WORK/after.txt"
            cmp "$WORK/before.txt" "$WORK/after.txt" && echo IDENTICAL
            echo "INODES $([ "$(stat -c %i "$DIR")" = "$inode_dir" ] && [ "$(stat -c %i "$DIR/public")" = "$inode_pub" ] && echo same || echo CHANGED)"
            [ ! -e "$OLD" ] && echo OLD_GONE; [ ! -e "$DIR/var/backups/.swap" ] && echo MARKER_GONE
            echo "STAGING $(cat "$STG/VERSION") $(cat "$STG/public/index.php") $(cat "$STG/vendor/composer/y") $(cat "$STG/.env.local")"');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString("IDENTICAL\nINODES same\nOLD_GONE\nMARKER_GONE\nSTAGING 2.0 new-index new-v STAGED-ENV", $out, 'the folder is exactly as before and the new release is back in staging');
    }

    /**
     * A kill (here: a failing mv) after any number of moves, in either phase, is recovered by undo_swap alone: the live folder is then
     * byte-for-byte what it was, and its inode, and public/'s, never changed.
     */
    public function testAnInterruptedSwapIsRecoveredFromAtEveryPointWithTheFolderNeverMoved(): void
    {
        $setup = self::functions(...self::SWAP) . $this->tree();
        [$count] = $this->bash($setup . "\n" . 'mv() { case "${*: -1}" in *.swap) command mv "$@"; return ;; esac; n=$((n+1)); command mv "$@"; }; n=0; content_swap "$STG" "$OLD"; echo "$n"');
        $moves = (int) trim($count);
        self::assertGreaterThan(15, $moves, $count);

        $failures = [];
        for ($kill = 0; $kill <= $moves; ++$kill) {
            [$out, $code] = $this->bash($setup . "\n" . 'snap "$DIR" > "$WORK/before.txt"; inode_dir="$(stat -c %i "$DIR")"; inode_pub="$(stat -c %i "$DIR/public")"
                ( mv() { case "${*: -1}" in *.swap) command mv "$@"; return ;; esac; n=$((n+1)); [ "$n" -le ' . $kill . ' ] || exit 99; command mv "$@"; }; n=0; content_swap "$STG" "$OLD" ) || true
                [ -f "$DIR/var/backups/.swap" ] || echo "NO_MARKER"
                undo_swap
                snap "$DIR" > "$WORK/after.txt"; cmp -s "$WORK/before.txt" "$WORK/after.txt" || { echo DIFFERENT; diff "$WORK/before.txt" "$WORK/after.txt" | head -5; }
                [ "$(stat -c %i "$DIR")" = "$inode_dir" ] && [ "$(stat -c %i "$DIR/public")" = "$inode_pub" ] || echo INODE_CHANGED
                [ -d "$OLD" ] && echo OLD_REMAINS; [ ! -e "$DIR/var/backups/.swap" ] || echo MARKER_REMAINS');
            if ($code !== 0 || trim($out) !== '') {
                $failures[] = 'killed after ' . $kill . ' moves: ' . trim($out);
            }
        }
        self::assertSame([], $failures);
    }

    public function testTheMarkerWordsAreWrittenBeforeAnythingMoves(): void
    {
        [$out] = $this->bash(self::functions(...self::SWAP) . $this->tree() . "\n" . '( mv() { case "${*: -1}" in *.swap) command mv "$@"; return ;; esac; cat "$DIR/var/backups/.swap"; exit 99; }; content_swap "$STG" "$OLD" ) || true');

        self::assertStringContainsString("src=" . $this->work . "/temp-9\ndst=" . $this->work . "/app.old-1\nphase=out\n", $out);
    }

    public function testNothingInTheScriptRenamesDeletesOrRecreatesTheAppFolder(): void
    {
        $source = (string) file_get_contents(self::root() . '/bin/rbx-install.sh');
        $offenders = [];
        foreach (explode("\n", $source) as $n => $line) {
            $code = trim((string) preg_replace('/\s#.*$/', '', $line));
            if ($code === '' || str_starts_with($code, '#')) {
                continue;
            }
            // mv/rm/rmdir/mkdir/cp/ln on the bare folder: "$DIR" or "$DIR"/ or ${DIR:?} as the whole argument, not "$DIR/something".
            if (preg_match('/\b(mv|rm|rmdir|cp|ln|chmod|chown)\b[^|;&]*(?:\s-\S+)*\s+"?\$\{?DIR(?::\?)?\}?"?\/?(\s|$|;)/', $code) === 1 && !str_contains($code, 'chmod 700')) {
                $offenders[] = ($n + 1) . ': ' . $code;
            }
        }
        // The only mkdir of the folder itself is the fresh install's, and only when it does not exist yet.
        self::assertSame([], $offenders);
        self::assertSame(1, preg_match('/\[ -d "\$DIR" \] \|\| mkdir -p "\$DIR"/', $source), 'install creates the folder only when it is missing');
        self::assertStringNotContainsString('mv "$DIR"', $source);
        self::assertStringNotContainsString('rm -rf "${DIR:?}"', $source);
        self::assertStringNotContainsString('cp -a "$STAGING_DIR"/. "$DIR"/', $source, 'cp -a src/. dest/ would overwrite the folder\'s own mode');
    }

    // ---- security: backups are 700, the key is 600 ----

    public function testBackupsAndEveryFolderInThemAreMode700(): void
    {
        $fns = self::functions('backup_dbs', 'secure_backups');
        [$out, $rc] = $this->bash($fns . 'db_relpath() { echo var/data.db; }; copy_db() { cp "$1" "$2"; }
            DIR="$WORK/app"; mkdir -p "$DIR/var/backups/pre-old/nested/deeper" "$DIR/var/backups/failed-x"; chmod 755 "$DIR/var" "$DIR/var/backups" "$DIR/var/backups/pre-old" "$DIR/var/backups/pre-old/nested" "$DIR/var/backups/pre-old/nested/deeper" "$DIR/var/backups/failed-x"
            echo db > "$DIR/var/data.db"; echo e > "$DIR/.env.local"; chmod 644 "$DIR/.env.local"
            umask 022; backup_dbs "$DIR/var/backups/pre-new-1"
            echo "NEW $(stat -c %a "$DIR/var/backups") $(stat -c %a "$DIR/var/backups/pre-new-1") files $(stat -c %a "$DIR/var/backups/pre-new-1/data.db")"
            secure_backups
            find "$DIR/var/backups" -type d -printf "%m %P\n" | sort');

        self::assertSame(0, $rc, $out);
        self::assertStringContainsString('NEW 700 700 files 600', $out);
        foreach (explode("\n", trim(substr($out, (int) strpos($out, "\n700 ")))) as $line) {
            self::assertStringStartsWith('700 ', $line, 'every backup folder is private: ' . $line);
        }
        self::assertStringContainsString('700 pre-old/nested/deeper', $out);
        self::assertStringContainsString('700 failed-x', $out);
    }

    public function testTheScriptCreatesBackupFoldersOnlyThroughTheOnesThatSetMode700(): void
    {
        $source = (string) file_get_contents(self::root() . '/bin/rbx-install.sh');

        self::assertSame(1, preg_match('/^secure_backups\(\) \{.*chmod 700.*\n\}/ms', $source));
        foreach (['content_swap', 'backup_dbs', 'swap_marker'] as $fn) {
            self::assertSame(1, preg_match('/^' . $fn . '\(\) \{.*?^\}\n/ms', $source, $m), $fn);
            self::assertStringContainsString('chmod 700', $m[0], $fn . ' makes what it creates private');
        }
        self::assertStringContainsString('mkdir -m 700 "$dest"', $source, 'the temp folder is private from the moment it exists');
    }

    // ---- .env.local: this app's names, the pinned PHP ----

    public function testTheEnvLocalHasThisAppsNamesAndRecordsThePinnedPhpAndIsPrivate(): void
    {
        [$out, $code] = $this->bash(self::functions('write_env_local') . 'PHP=' . escapeshellarg(\PHP_BINARY) . '; DEV=""; mkdir -p "$WORK/app"; umask 022; write_env_local "$WORK/app" shop.example.com admin.shop.example.com
            stat -c "MODE %a" "$WORK/app/.env.local"; cat "$WORK/app/.env.local"');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('MODE 600', $out);
        foreach (['APP_ENV=prod', 'DEFAULT_URI=https://shop.example.com', 'ADMIN_HOST=admin.shop.example.com', 'CUSTOMER_HOST=shop.example.com', 'MAILER_FROM=noreply@shop.example.com', 'RBX_PHP=' . \PHP_BINARY, 'RBX_DEV=0'] as $line) {
            self::assertMatchesRegularExpression('/^' . preg_quote($line, '/') . '$/m', $out);
        }
        self::assertMatchesRegularExpression('/^APP_SECRET=[0-9a-f]{64}$/m', $out);
        self::assertDoesNotMatchRegularExpression('/ADMIN_DOMAIN|APP_DOMAIN/', $out, 'the boilerplate\'s names do not exist in this app');
    }

    public function testPhpPinningPrefersThePassedBinaryThenTheRecordedOneAndRefusesAnOldOne(): void
    {
        $fns = self::functions('abs_path', 'env_setting', 'find_php');
        $php = escapeshellarg(\PHP_BINARY);
        file_put_contents($this->work . '/bin/old-php', "#!/bin/sh\nexit 1\n");
        chmod($this->work . '/bin/old-php', 0755);
        @mkdir($this->work . '/app');

        [$out] = $this->bash($fns . 'MIN_PHP_ID=80300; DIR="$WORK/app"; PHP_BIN=' . $php . '; find_php; echo "PHP $PHP"');
        self::assertStringContainsString('PHP ' . \PHP_BINARY, $out);

        symlink(\PHP_BINARY, $this->work . '/bin/pinned-php');
        file_put_contents($this->work . '/app/.env.local', 'RBX_PHP=' . $this->work . "/bin/pinned-php\n");
        [$out] = $this->bash($fns . 'MIN_PHP_ID=80300; DIR="$WORK/app"; PHP_BIN=""; find_php; echo "PHP $PHP"');
        self::assertStringContainsString('PHP ' . $this->work . '/bin/pinned-php', $out, 'a later run reuses the recorded RBX_PHP before anything it finds on PATH');

        [$out, $code] = $this->bash($fns . 'MIN_PHP_ID=80300; DIR="$WORK/app"; PHP_BIN="$WORK/bin/old-php"; find_php');
        self::assertSame(1, $code);
        self::assertStringContainsString('DIE --php ' . $this->work . '/bin/old-php is older than the PHP this app needs (8.3)', $out);

        [$out, $code] = $this->bash($fns . 'MIN_PHP_ID=99999; DIR="$WORK/app"; PHP_BIN=""; find_php');
        self::assertSame(1, $code);
        self::assertStringContainsString('PHP 8.3 or newer not found', $out);
    }

    public function testTheScriptsDefaultsPointAtThisAppsRepositoryAndMinimumPhp(): void
    {
        $source = (string) file_get_contents(self::root() . '/bin/rbx-install.sh');

        self::assertStringContainsString('REPO_URL="${RBX_GIT_URL:-git@github.com:axcelmediacorp/maxemeauto-symfony.git}"', $source);
        self::assertStringContainsString('MIN_PHP_ID="${RBX_MIN_PHP_ID:-80300}"', $source);
        self::assertStringContainsString('/opt/cpanel/ea-php83/root/usr/bin/php', $source);
        self::assertStringContainsString('app:create-admin --email="$email" --role=ROLE_TECH_SUPPORT', $source);
        self::assertSame(0, (int) exec('bash -n ' . escapeshellarg(self::root() . '/bin/rbx-install.sh') . ' && echo 0 || echo 1'));
    }

    public function testAMarkerOfAKilledSwapMakesAutoModeAnUpdateNotAFreshInstall(): void
    {
        $source = (string) file_get_contents(self::root() . '/bin/rbx-install.sh');

        self::assertStringContainsString('[ -f "$DIR/var/backups/.swap" ]; then MODE=update', $source);
    }

    public function testMainIsPreferredAndMasterIsTheFallback(): void
    {
        $url = $this->repo('master', 'main');
        [$out] = $this->bash(self::functions('remote_head') . 'REPO_URL=' . escapeshellarg($url) . '; remote_head; echo "B=$BRANCH S=${#LATEST_SHA}"');
        self::assertStringContainsString('B=main S=40', $out);

        exec('rm -rf ' . escapeshellarg($this->work . '/origin.git') . ' ' . escapeshellarg($this->work . '/src'));
        $url = $this->repo('master');
        [$out] = $this->bash(self::functions('remote_head') . 'REPO_URL=' . escapeshellarg($url) . '; remote_head; echo "B=$BRANCH"');
        self::assertStringContainsString('B=master', $out);
    }

    public function testTheDirtyCheckListsRealChangesIgnoresPerServerFilesAndYieldsToForceDirty(): void
    {
        $check = self::functions('check_clean', 'load_carry', 'is_carried', 'log_line');
        $setup = static fn (string $site): string => 'git init -q ' . $site . ' && (cd ' . $site . ' && echo a > tracked.txt && git add tracked.txt && git commit -qm one) && DIR="$WORK/' . $site . '" && cd "$DIR"; ';

        [$out, $code] = $this->bash($check . $setup('a') . 'mkdir -p public/uploads var/log && echo x > public/uploads/photo.jpg && echo y > php.ini && echo z > .env.prod.local && echo e > public/error_log && echo v > var/log/messenger.log && FORCE_DIRTY=0 check_clean && echo CLEAN');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('CLEAN', $out, 'per-server files, the host\'s error_log and var/ are not local changes');

        [$out, $code] = $this->bash($check . $setup('b') . 'echo b >> tracked.txt && echo n > new.txt && FORCE_DIRTY=0 check_clean');
        self::assertSame(1, $code);
        self::assertStringContainsString('M tracked.txt', $out);
        self::assertStringContainsString('?? new.txt', $out);
        self::assertStringContainsString('--force-dirty', $out);

        // The page's "Last run" box shows var/update.log, so the dirty files must be written there too, not only to stderr.
        [$out, $code] = $this->bash($check . $setup('d') . 'echo b >> tracked.txt && echo n > new.txt && run_file() { echo "$WORK/update-d.log"; } && RECORD=1 && FORCE_DIRTY=0; (check_clean) >/dev/null 2>&1 || true; cat "$WORK/update-d.log"');
        self::assertStringContainsString('Uncommitted changes in', $out);
        self::assertStringContainsString(' M tracked.txt', $out);
        self::assertStringContainsString('?? new.txt', $out);

        [$out, $code] = $this->bash($check . $setup('c') . 'echo b >> tracked.txt && FORCE_DIRTY=1 check_clean && echo WENT_ON');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('WENT_ON', $out);
    }

    public function testAFailedProdEnvCheckWritesItsReasonsToTheUpdateLog(): void
    {
        $fns = self::functions('finalize_app', 'log_line', 'log_output', 'step', 'soft_step', 'info', 'warn', 'die');
        $body = 'run_file() { echo "$WORK/update-e.log"; }; RECORD=1; PHP=true; mkdir -p "$WORK/app" && touch "$WORK/app/.env.local.php"; '
            . 'console() { echo "ADMIN_HOST is not set."; echo "APP_SECRET is shorter than 32 characters."; return 1; }; '
            . '(finalize_app "$WORK/app") >/dev/null 2>&1 || true; cat "$WORK/update-e.log"';
        [$out] = $this->bash($fns . $body);
        self::assertStringContainsString('ADMIN_HOST is not set.', $out, 'the page\'s Last run box shows var/update.log');
        self::assertStringContainsString('APP_SECRET is shorter than 32 characters.', $out);
    }

    // ---- the script writes what the page shows, never prompts without a terminal, never forces the dirty override ----

    /** @return array{string, int} */
    private function recording(string $body): array
    {
        $fns = self::functions('run_file', 'json_text', 'write_json', 'status', 'log_line', 'write_last', 'write_check', 'info', 'warn', 'die');

        return $this->bash($fns . 'DIR="$WORK/app"; mkdir -p "$DIR/var"; CHECK_MODE=0; RECORD=0; ' . $body);
    }

    public function testTheScriptWritesStatusLogAndLastUpdateItselfWithStdoutDiscarded(): void
    {
        [$out, $code] = $this->recording('RECORD=1; { info "Fetching main@abc1234"; warn "careful"; status done "Updated to 1.5.0"; write_last update "1.5.0 (abc1234)"; } >/dev/null 2>&1');

        self::assertSame(0, $code, $out);
        $status = json_decode((string) file_get_contents($this->work . '/app/var/update-status.json'), true);
        self::assertSame(['done', 'Updated to 1.5.0'], [$status['state'], $status['message']]);
        self::assertGreaterThan(1_700_000_000, $status['epoch']);
        self::assertSame("==> Fetching main@abc1234\n!! careful\n", (string) file_get_contents($this->work . '/app/var/update.log'));
        $last = json_decode((string) file_get_contents($this->work . '/app/var/update-last.json'), true);
        self::assertSame(['update', '1.5.0 (abc1234)'], [$last['mode'], $last['label']]);
        self::assertGreaterThan(1_700_000_000, $last['epoch']);
    }

    /** A run that lost the lock (RECORD stays 0) must not overwrite the status or log of the run in progress. */
    public function testARunThatDoesNotOwnTheFolderLeavesTheStatusAndLogAlone(): void
    {
        [$out, $code] = $this->recording('echo RUNNING > "$DIR/var/update.log"; echo \'{"state":"running"}\' > "$DIR/var/update-status.json"; { info "x"; warn "y"; } >/dev/null 2>&1; ( die "Another update is already running (pid 1)." ) >/dev/null 2>&1 || true');

        self::assertSame(0, $code, $out);
        self::assertSame("RUNNING\n", (string) file_get_contents($this->work . '/app/var/update.log'));
        self::assertSame("{\"state\":\"running\"}\n", (string) file_get_contents($this->work . '/app/var/update-status.json'));
    }

    public function testNothingInTheScriptPromptsWithoutATerminalOrAcceptsANonInteractiveFlag(): void
    {
        $source = (string) file_get_contents(self::root() . '/bin/rbx-install.sh');
        self::assertStringNotContainsString('--non-interactive', $source);
        self::assertStringNotContainsString('--yes', $source);
        self::assertStringNotContainsString('/dev/tty', $source, 'prompts read the terminal the script runs on, never open /dev/tty behind its back');
        self::assertSame(1, substr_count($source, 'FORCE_DIRTY=1'), 'the dirty override is set in one place');
        self::assertSame(1, preg_match('/^\s+--force-dirty\) FORCE_DIRTY=1 ;;$/m', $source), 'and that place is the command-line flag');
        // Behaviour: no terminal, no domain: it fails at once instead of waiting for an answer.
        [$out, $code] = $this->bash('timeout 8 bash ' . escapeshellarg(self::root() . '/bin/rbx-install.sh') . ' install --dir ' . escapeshellarg($this->work . '/fresh') . ' < <(sleep 20 2>/dev/null) 2>&1 || echo "RC $?"');
        self::assertStringContainsString('not a valid domain name', $out);
        self::assertStringNotContainsString('RC 124', $out, 'it did not hang');
        self::assertSame(0, $code);
    }

    public function testCheckAsksTheRemoteReadOnlyAndSaysWhetherThereIsANewCommit(): void
    {
        $url = $this->repo('main');
        $fns = self::functions('run_file', 'json_text', 'write_json', 'write_check', 'git_setup', 'remote_head', 'local_commit', 'do_check');
        $common = $fns . 'REPO_URL=' . escapeshellarg($url) . '; CHECK_MODE=1; DIR="$WORK/app"; ';

        [$out, $code] = $this->bash($common . 'git clone -q --branch main ' . escapeshellarg($url) . ' "$DIR" && mkdir -p "$DIR/bin" "$DIR/var" && touch "$DIR/bin/console"; do_check; cat "$DIR/var/update-check.json"');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('"new":false', $out);
        self::assertStringContainsString('"state":"ok"', $out);

        $this->bash('git -C src commit -q --allow-empty -m two && git -C src push -q ' . escapeshellarg($this->work . '/origin.git') . ' HEAD:refs/heads/main');
        [$out, $code] = $this->bash($common . 'before="$(git -C "$DIR" rev-parse HEAD)"; do_check; cat "$DIR/var/update-check.json"; [ "$before" = "$(git -C "$DIR" rev-parse HEAD)" ] && echo UNCHANGED');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('"new":true', $out);
        self::assertStringContainsString('UNCHANGED', $out, 'check changes nothing in the install');
    }

    public function testACheckThatCannotReachTheRemoteWritesTheErrorForThePage(): void
    {
        $fns = self::functions('run_file', 'json_text', 'write_json', 'write_check', 'git_setup', 'remote_head', 'local_commit', 'do_check', 'status', 'log_line', 'info', 'warn', 'die');
        [$out, $code] = $this->bash($fns . 'REPO_URL=file:///nonexistent/repo.git; CHECK_MODE=1; RECORD=0; DIR="$WORK/app"; mkdir -p "$DIR/bin" "$DIR/var"; touch "$DIR/bin/console"; ( do_check ) >/dev/null 2>&1 || true; cat "$DIR/var/update-check.json"');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('"state":"error"', $out);
        self::assertStringContainsString('Could not reach', $out);
    }
}
