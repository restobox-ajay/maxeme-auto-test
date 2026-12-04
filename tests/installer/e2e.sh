#!/usr/bin/env bash
# End-to-end test of bin/rbx-install.sh against a local bare git repository (RBX_GIT_URL); never touches GitHub or production.
# Seeds the repository from this checkout (tracked and new, not-ignored files), then each "release" is a commit pushed to it:
# fresh install, no-op, update, dirty check, rehearsal failure, failed migration after the swap + automatic rollback, SIGTERM recovery,
# recovery of a swap killed half-way, manual `rollback`, cron handling and the lock.
#
# It also proves the two server rules: THE APP FOLDER IS NEVER RENAMED, MOVED, DELETED OR RECREATED (its inode, mode and group, and
# public/'s inode, are compared after the install, the update, the automatic rollback, the manual rollback and the crash recovery), and
# every backup folder is mode 700. And that vendor/ is copied into the temp folder BEFORE Composer runs (the stub logs what it saw).
#
# Composer: by default a STUB (it copies a slim copy of this checkout's vendor/ on the first install, and records what it saw), so no network is needed
# and the run takes a few minutes. E2E_REAL_COMPOSER=1 uses the real Composer instead (network; the first install then runs the real thing).
#   PHP=/path/to/php bash tests/installer/e2e.sh        (this checkout needs `composer install` first: it is the source of vendor/)
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PHP="$(command -v "${PHP:-php}")"
T="$(mktemp -d)"; SRC="$T/src"; ORIGIN="$T/origin.git"; SITE="$T/site"; mkdir -p "$SRC" "$T/bin"
PASS=0; FAIL=0
trap 'rm -rf "${T:?}"' EXIT
export GIT_AUTHOR_NAME=e2e GIT_AUTHOR_EMAIL=e2e@example.com GIT_COMMITTER_NAME=e2e GIT_COMMITTER_EMAIL=e2e@example.com
export COMPOSER_ALLOW_SUPERUSER=1
[ -d "$ROOT/vendor" ] || { echo "Run composer install in $ROOT first (its vendor/ seeds the stub Composer)."; exit 2; }

ok()   { PASS=$((PASS + 1)); printf '  ok   %s\n' "$1"; }
bad()  { FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; tail -n 12 "$T/last.log" | sed 's/^/       | /'; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }
# The sandbox PHP may be 8.3; the floor is 8.3 too, so no lowering is needed. "refuses an old PHP" below raises it.
inst() { PATH="$T/bin:$PATH" RBX_GIT_URL="file://$ORIGIN" bash "$ROOT/bin/rbx-install.sh" --php "$PHP" --composer "${COMPOSER_FOR_TEST:-$(command -v composer)}" "$@" >"$T/last.log" 2>&1 </dev/null; }
sql() { "$PHP" -r '$p = new PDO("sqlite:" . $argv[1]); $r = $p->query($argv[2]); if ($r) { echo $r->fetchColumn(); }' "$SITE/var/data_prod.db" "$1"; }
canary() { sql "SELECT count(*) FROM canary"; }
version() { cat "$SITE/VERSION"; }
release() { # release <version> [shell snippet run in the source tree]: one commit on main, pushed
    (cd "$SRC" && eval "${2:-true}" && echo "$1" > VERSION && git add -A && git commit -qm "release $1" && git push -q origin HEAD:main)
}
# The app folder: its inode, mode and group, and public/'s inode, as they were right after the install. Every later step must leave them.
folder_facts() { printf '%s %s %s %s' "$(stat -c %i "$SITE")" "$(stat -c %a "$SITE")" "$(stat -c %G "$SITE")" "$(stat -c %i "$SITE/public")"; }
folder_unchanged() { [ "$(folder_facts)" = "$FACTS" ]; }
backups_private() { [ "$(stat -c %a "$SITE/var/backups")" = 700 ] && [ -z "$(find "$SITE/var/backups" -type d -printf '%m\n' | grep -vx 700)" ]; }

# A stand-in crontab that keeps its table in a file.
cat > "$T/bin/crontab" <<EOS
#!/bin/sh
case "\$1" in -l) cat "$T/cron" 2>/dev/null ;; -) cat > "$T/cron" ;; esac
EOS
chmod +x "$T/bin/crontab"

# A slim copy of this checkout's vendor/ for the stub to hand out: without nested .git folders (a Composer run that fell back to source
# installs leaves gigabytes of them), tests and docs. The whole run copies vendor/ about twenty times.
echo "Preparing a slim copy of vendor/"
mkdir -p "$T/vendor-src" && (cd "$ROOT" && tar --exclude=.git --exclude=tests --exclude=Tests --exclude=docs -cf - vendor) | tar -xf - -C "$T/vendor-src"

# The Composer stub: it answers --version like Composer, records whether vendor/ was ALREADY in the temp folder when it ran and the
# flags it got, and (only when vendor/ is missing, i.e. the first install) copies this checkout's vendor/.
cat > "$T/composer-stub.php" <<EOS
<?php
if ((\$argv[1] ?? "") === "--version") { echo "Composer stub\n"; exit(0); }
file_put_contents("$T/composer.log", (is_file("vendor/autoload_runtime.php") ? "vendor-present" : "vendor-missing") . " in " . basename(getcwd()) . ": " . implode(" ", array_slice(\$argv, 1)) . "\n", FILE_APPEND);
if (!is_dir("vendor")) { exec("cp -a " . escapeshellarg("$T/vendor-src/vendor") . " ./vendor", \$o, \$rc); exit(\$rc); }
exit(0);
EOS
if [ "${E2E_REAL_COMPOSER:-0}" = 1 ]; then COMPOSER_FOR_TEST="$(command -v composer)"; else COMPOSER_FOR_TEST="$T/composer-stub.php"; fi
export COMPOSER_FOR_TEST

echo "Seeding the repository"
(cd "$ROOT" && git ls-files -z --cached --others --exclude-standard | while IFS= read -r -d '' f; do [ -f "$f" ] && cp --parents -p "$f" "$SRC/"; done)
git init -q --bare "$ORIGIN"
(cd "$SRC" && git init -q -b main && git remote add origin "$ORIGIN")
release 9.9.8
MIG='<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20990102000000 extends AbstractMigration {
    public function isTransactional(): bool { return false; }
    public function up(Schema $schema): void {
        // Fails only against the live tree (the marker lives in the live var/), after already damaging the data.
        if (is_file(dirname(__DIR__) . "/var/fail-migration")) { $this->connection->executeStatement("DELETE FROM canary"); throw new \RuntimeException("boom"); }
        $this->addSql("SELECT 1");
    }
}'
KILL='<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20990103000000 extends AbstractMigration {
    public function isTransactional(): bool { return false; }
    public function up(Schema $schema): void {
        // Live tree only: damage the data, then SIGTERM the installer (its pid is in the update lock) while it is mid-update.
        $marker = dirname(__DIR__) . "/var/kill-me";
        if (is_file($marker)) { $this->connection->executeStatement("DELETE FROM canary"); exec("kill -TERM " . (int) file_get_contents(dirname(__DIR__) . ".update.lock/pid")); }
        $this->addSql("SELECT 1");
    }
}'

echo "PHP floor"
PATH="$T/bin:$PATH" RBX_GIT_URL="file://$ORIGIN" RBX_MIN_PHP_ID=99999 bash "$ROOT/bin/rbx-install.sh" install --php "$PHP" --dir "$T/nophp" --domain app.example.com >"$T/last.log" 2>&1; rc=$?
check "refuses a PHP older than the floor, naming --php" '[ "$rc" -ne 0 ] && grep -q -- "--php" "$T/last.log" && [ ! -e "$T/nophp" ]'

echo "Install into a folder the host made (mode 750, its own group, cgi-bin inside)"
mkdir -p "$SITE/cgi-bin"; echo "host htaccess" > "$SITE/.htaccess"; chmod 750 "$SITE"
chgrp "$(getent group nobody nogroup | head -n1 | cut -d: -f1)" "$SITE" 2>/dev/null || echo "  (note: could not chgrp the folder to nobody/nogroup here; its group is still compared)"
INO0="$(stat -c %i "$SITE")"
printf '%s\n' '* * * * * unrelated-job' "* * * * * cd $SITE && php bin/console messenger:consume async --old" > "$T/cron"
inst install --dir "$SITE" --domain app.example.com --admin-domain admin.app.example.com
FACTS="$(folder_facts)"
check "installs the latest commit of main as a git checkout" '[ "$(version)" = 9.9.8 ] && [ "$(git -C "$SITE" rev-parse HEAD)" = "$(git -C "$ORIGIN" rev-parse main)" ]'
check "used the folder the host made: same inode, mode 750 kept, host files kept" '[ "$INO0" = "$(stat -c %i "$SITE")" ] && [ "$(stat -c %a "$SITE")" = 750 ] && grep -q "host htaccess" "$SITE/.htaccess" && [ -d "$SITE/cgi-bin" ]'
check "asked Composer for --no-dev --optimize-autoloader" 'grep -q "install .*--no-dev" "$T/composer.log" && grep -q -- "--optimize-autoloader" "$T/composer.log"'
check "records the Composer it ran with as RBX_COMPOSER (the admin page's run has a bare PATH)" 'grep -q "^RBX_COMPOSER=/" "$SITE/.env.local"'
check "leaves no temp folder behind"      '[ -z "$(ls -d "$T"/temp-* 2>/dev/null)" ]'
check "writes prod env with this app's names and the pinned PHP" 'grep -q "^APP_ENV=prod" "$SITE/.env.local" && grep -q "^ADMIN_HOST=admin.app.example.com" "$SITE/.env.local" && grep -q "^CUSTOMER_HOST=app.example.com" "$SITE/.env.local" && grep -q "^MAILER_FROM=" "$SITE/.env.local" && grep -qx "RBX_PHP=$(command -v "$PHP")" "$SITE/.env.local"'
check ".env.local is mode 600 with a generated secret" '[ "$(stat -c %a "$SITE/.env.local")" = 600 ] && grep -Eq "^APP_SECRET=[0-9a-f]{64}$" "$SITE/.env.local"'
check ".env.local.php is private"         '[ "$(stat -c %a "$SITE/.env.local.php")" = 600 ]'
check "ran app:verify-prod-env"           'grep -q "Production environment OK" "$T/last.log"'
check "migrated the database"             '[ "$(sql "SELECT count(*) FROM doctrine_migration_versions")" -ge 1 ]'
check "installs the one cron line with the pinned PHP, replacing only this folder's own old one" '[ "$(grep -c "cd $SITE" "$T/cron")" = 1 ] && grep -q "&& \[ ! -f var/maintenance.json \] && flock -n var/cron.lock $(command -v "$PHP") bin/console messenger:consume async --time-limit=3550" "$T/cron" && grep -q unrelated-job "$T/cron" && ! grep -q -- "--old" "$T/cron"'
check "without a terminal it tells how to create the Tech Support admin" 'grep -q -- "app:create-admin --email=you@example.com --role=ROLE_TECH_SUPPORT" "$T/last.log"'
check "prints the manual leftovers and the update command" 'grep -q "Document Root" "$T/last.log" && grep -q MAILER_DSN "$T/last.log" && grep -q "rbx-install.sh update --dir $SITE" "$T/last.log"'
check "a fresh install has no local changes (var/ is runtime state, not code)" '[ -z "$(git -C "$SITE" status --porcelain | grep -Ev " (var/|.htaccess$|cgi-bin)")" ]'
(cd "$SITE" && "$PHP" bin/console app:create-admin --email=owner@example.com --password=correct-horse-battery --role=ROLE_TECH_SUPPORT --env=prod --no-interaction >"$T/last.log" 2>&1)
check "app:create-admin makes the Tech Support admin the installer offers" 'sql "SELECT roles FROM admin_user WHERE email = '"'owner@example.com'"'" | grep -q ROLE_TECH_SUPPORT'

check "refuses a non-empty folder"        '! inst install --dir "$SITE" --domain app.example.com --no-cron'
mkdir -p "$T/stray"; echo hi > "$T/stray/index.html"
check "refuses a folder with a stray file" '! inst install --dir "$T/stray" --domain app.example.com --no-cron && grep -q "index.html" "$T/last.log"'
check "an install with no terminal and no --domain fails instead of prompting" '! inst install --dir "$T/nodomain" --no-cron && grep -q -- "--domain" "$T/last.log"'
"$PHP" -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("CREATE TABLE canary(v TEXT)"); $p->exec("INSERT INTO canary VALUES (1)");' "$SITE/var/data_prod.db"
echo keep > "$SITE/var/marker.txt"; mkdir -p "$SITE/public/uploads/products"; echo photo > "$SITE/public/uploads/products/p.jpg"

echo "No-op and update"
inst update --dir "$SITE"
check "no-op when already on the latest commit" 'grep -q "Already up to date" "$T/last.log"'
release 9.9.9
mkdir -p "$SITE/var/cache/prod"; echo stale > "$SITE/var/cache/prod/old-container"
for i in 1 2 3; do mkdir -p "$SITE/var/backups/pre-aaaaaa$i-2020010100000$i"; chmod 755 "$SITE/var/backups/pre-aaaaaa$i-2020010100000$i"; sleep 1; done
chmod 755 "$SITE/var/backups"   # a backup folder somebody loosened: the next run tightens it again
printf '%s\n' "* * * * * cd $SITE && php bin/console messenger:consume async --old2" >> "$T/cron"
# cPanel writes these next to the code; they are not local changes. HOME unset: how PHP-FPM starts a run from the admin page.
echo "PHP Warning" > "$SITE/public/error_log"; echo "memory_limit=256M" > "$SITE/public/.user.ini"
: > "$T/composer.log"
HOME= inst update --dir "$SITE"
check "updates to the new commit"         '[ "$(version)" = 9.9.9 ] && [ "$(git -C "$SITE" rev-parse HEAD)" = "$(git -C "$ORIGIN" rev-parse main)" ]'
check "the app folder was never renamed, moved or recreated (inode, mode, group, public/ inode)" 'folder_unchanged'
check "vendor/ was copied into the temp folder BEFORE Composer ran (the stub saw it)" 'grep -q "^vendor-present in temp-.*install" "$T/composer.log" && ! grep -q vendor-missing "$T/composer.log"'
check "says what it updated from and to"  'grep -q "Updating 9.9.8 (.*) -> 9.9.9 (" "$T/last.log" && grep -q "Seeding vendor/" "$T/last.log"'
check "an update leaves exactly one cron line of this folder" '[ "$(grep -c "cd $SITE" "$T/cron")" = 1 ] && grep -q "messenger:consume async --time-limit=3550" "$T/cron" && ! grep -q -- "--old2" "$T/cron" && grep -q unrelated-job "$T/cron"'
check "keeps var/ contents and data"      '[ "$(cat "$SITE/var/marker.txt")" = keep ] && [ "$(canary)" = 1 ]'
check "keeps the uploads, .env.local and the hosting files" '[ "$(cat "$SITE/public/uploads/products/p.jpg")" = photo ] && grep -q "^APP_SECRET=" "$SITE/.env.local" && grep -q "host htaccess" "$SITE/.htaccess" && [ -d "$SITE/cgi-bin" ] && [ "$(cat "$SITE/public/.user.ini")" = memory_limit=256M ]'
check "never reuses the old compiled cache" '[ ! -e "$SITE/var/cache/prod/old-container" ]'
check "maintenance is off afterwards"     '[ ! -f "$SITE/var/maintenance.json" ]'
check "keeps previous code for rollback"  '[ "$(cat "$SITE.previous/VERSION")" = 9.9.8 ] && [ -f "$SITE.previous/public/error_log" ]'
check "keeps this update's DB backup and only the last 3" '[ "$(ls -d "$SITE"/var/backups/pre-* | wc -l)" = 3 ] && ls "$SITE/var/backups" | grep -q "^pre-$(git -C "$ORIGIN" rev-parse --short=7 main)-"'
check "var/backups and every folder in it are mode 700" 'backups_private'
check "the previous-code folder is private too" '[ "$(stat -c %a "$SITE.previous")" = 700 ]'
check "leaves no temp folder behind"      '[ -z "$(ls -d "$T"/temp-* "$SITE".old-* 2>/dev/null)" ] && [ ! -e "$SITE/var/backups/.swap" ]'
check "cPanel's public/error_log did not block it" '[ ! -e "$SITE/public/error_log" ]'
OTHER_PHP="$(readlink -f "$PHP")"
if [ "$OTHER_PHP" != "$PHP" ]; then
    inst update --dir "$SITE" --php "$OTHER_PHP"
    check "--php re-pins RBX_PHP and the cron line even when already up to date" 'grep -qx "RBX_PHP=$OTHER_PHP" "$SITE/.env.local" && grep -q "flock -n var/cron.lock $OTHER_PHP bin/console" "$T/cron" && grep -q "Already up to date" "$T/last.log"'
fi

echo "Dirty install"
release 9.9.10
echo "// local hack" >> "$SITE/src/Kernel.php"; echo stray > "$SITE/notes.txt"
inst update --dir "$SITE"; rc=$?
check "refuses to update over local changes and lists them" '[ "$rc" -ne 0 ] && grep -q "src/Kernel.php" "$T/last.log" && grep -q "notes.txt" "$T/last.log" && grep -q -- "--force-dirty" "$T/last.log"'
check "per-server files are not reported as changes" '! grep -q "public/uploads\|public/.user.ini\|cgi-bin" "$T/last.log"'
check "nothing was changed"               '[ "$(version)" = 9.9.9 ] && grep -q "local hack" "$SITE/src/Kernel.php" && folder_unchanged'
inst update --force-dirty --dir "$SITE"
check "--force-dirty updates anyway and keeps the old files in .previous" '[ "$(version)" = 9.9.10 ] && ! grep -q "local hack" "$SITE/src/Kernel.php" && grep -q "local hack" "$SITE.previous/src/Kernel.php" && folder_unchanged'

echo "Bad commit is caught by the rehearsal"
release 9.9.11 "printf '<?php\nthis is not php;\n' > migrations/Version20990101000000.php"
inst update --dir "$SITE"; rc=$?
check "exits non-zero"                    '[ "$rc" -ne 0 ] && grep -q "rehearsal" "$T/last.log"'
check "live site untouched"               '[ "$(version)" = 9.9.10 ] && [ ! -f "$SITE/var/maintenance.json" ] && [ "$(canary)" = 1 ] && folder_unchanged'
check "no temp folder left behind"        '[ -z "$(ls -d "$T"/temp-* 2>/dev/null)" ]'
release 9.9.12 "rm migrations/Version20990101000000.php"

echo "Failed migration after the swap rolls back code and DB automatically"
release 9.9.13 "printf '%s\n' \"\$MIG\" > migrations/Version20990102000000.php"; touch "$SITE/var/fail-migration"
inst update --dir "$SITE"; rc=$?
check "exits non-zero"                    '[ "$rc" -ne 0 ] && grep -q "rolled back" "$T/last.log"'
check "rolled back to 9.9.10"             '[ "$(version)" = 9.9.10 ] && [ ! -f "$SITE/var/maintenance.json" ]'
check "the app folder was never renamed, moved or recreated by the automatic rollback" 'folder_unchanged'
check "DB restored although the migration had deleted rows" '[ "$(canary)" = 1 ] && [ "$(cat "$SITE/var/marker.txt")" = keep ]'
check "uploads and hosting files survived it" '[ "$(cat "$SITE/public/uploads/products/p.jpg")" = photo ] && [ -d "$SITE/cgi-bin" ]'
check "failed backup is not a rollback target" 'ls "$SITE/var/backups" | grep -q "^failed-pre-"'
check "backups are still mode 700 afterwards" 'backups_private'
check "nothing is left of the aborted attempt" '[ -z "$(ls -d "$T"/temp-* "$SITE".old-* 2>/dev/null)" ] && [ ! -e "$SITE/var/backups/.swap" ] && [ ! -e "$SITE/var/backups/.inflight" ]'
rm -f "$SITE/var/fail-migration"

echo "SIGTERM during an update restores code and DB and lifts maintenance"
release 9.9.14 "printf '%s\n' \"\$KILL\" > migrations/Version20990103000000.php"; touch "$SITE/var/kill-me"
inst update --dir "$SITE"; rc=$?
check "exits non-zero"                    '[ "$rc" -ne 0 ] && grep -q "Aborted during maintenance" "$T/last.log"'
check "back on 9.9.10, maintenance off, folder untouched" '[ "$(version)" = 9.9.10 ] && [ ! -f "$SITE/var/maintenance.json" ] && [ -z "$(ls -d "$SITE".old-* "$T"/temp-* 2>/dev/null)" ] && folder_unchanged'
check "data restored"                     '[ "$(canary)" = 1 ] && [ "$(cat "$SITE/var/marker.txt")" = keep ] && [ ! -f "$SITE/var/backups/.inflight" ] && [ ! -f "$SITE/var/backups/.swap" ]'
rm -f "$SITE/var/kill-me"

echo "Unsupported database"
cp "$SITE/.env.local" "$T/env.bak"; echo 'DATABASE_URL=mysql://u:p@h/db' >> "$SITE/.env.local"
inst update --dir "$SITE"; rc=$?
check "refuses a non-SQLite DATABASE_URL"  '[ "$rc" -ne 0 ] && grep -q "only supports the SQLite" "$T/last.log" && [ "$(version)" = 9.9.10 ]'
cp "$T/env.bak" "$SITE/.env.local"

echo "Recovery from a swap killed half-way (the next run puts everything back, then updates)"
# Built from the script's own functions (everything but its last line, `main "$@"`): a staged release, the maintenance flag, the DB
# backup and the swap marker, then a `mv` that dies after 9 moves, which is a SIGKILL in the middle of the swap.
sed '$d' "$ROOT/bin/rbx-install.sh" > "$T/rbx-lib.sh"
git clone -q --depth 1 --branch main "file://$ORIGIN" "$T/temp-crash" && cp -a "$SITE/vendor" "$T/temp-crash/vendor"
PATH="$T/bin:$PATH" bash -c '
    source "$1"; set +e; DIR="$2"; PHP="$3"; RECORD=0; STAGING_DIR=""; WORK="$4"
    maintenance_on "killed swap"; backup_dbs "$DIR/var/backups/pre-killed-1"; echo "$DIR/var/backups/pre-killed-1" > "$DIR/var/backups/.inflight"
    mv() { case "${*: -1}" in *.swap) command mv "$@"; return ;; esac; n=$((n+1)); [ "$n" -le 9 ] || kill -KILL $$; command mv "$@"; }; n=0
    content_swap "$5" "$2.old-20200101000000"' _ "$T/rbx-lib.sh" "$SITE" "$PHP" "$T" "$T/temp-crash" >/dev/null 2>&1
check "the killed swap left its marker, the maintenance flag and a half-moved folder" '[ -f "$SITE/var/backups/.swap" ] && [ -f "$SITE/var/maintenance.json" ] && [ -d "$SITE.old-20200101000000" ] && [ ! -f "$SITE/bin/console" ]'
check "the app folder itself is still the same directory" 'folder_unchanged'
mkdir "$SITE.old-backup"; echo precious > "$SITE.old-backup/note"   # a sibling the user named themselves is never touched
inst --dir "$SITE"
check "auto mode recovers instead of installing fresh, then updates to the latest commit" '[ "$(version)" = 9.9.14 ] && [ -f "$SITE/bin/console" ] && [ "$(canary)" = 1 ] && grep -q "interrupted" "$T/last.log"'
check "the folder was never renamed, moved or recreated by the recovery" 'folder_unchanged'
check "leaves a foreign .old-* sibling alone and cleans up its own" '[ "$(cat "$SITE.old-backup/note")" = precious ] && [ ! -d "$SITE.old-20200101000000" ] && [ ! -e "$SITE/var/backups/.swap" ] && [ ! -f "$SITE/var/maintenance.json" ]'
check "uploads, data and hosting files survived it" '[ "$(cat "$SITE/public/uploads/products/p.jpg")" = photo ] && [ "$(cat "$SITE/var/marker.txt")" = keep ] && [ -d "$SITE/cgi-bin" ]'
rm -rf "$SITE.old-backup" "$T/temp-crash"

echo "Manual rollback"
"$PHP" -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("INSERT INTO canary VALUES (2)");' "$SITE/var/data_prod.db"
inst rollback --dir "$SITE"
check "returns to the previous code"      '[ "$(version)" = 9.9.10 ]'
check "the app folder was never renamed, moved or recreated by the rollback" 'folder_unchanged'
check "restores the pre-update database"  '[ "$(canary)" = 1 ]'
check "maintenance is off afterwards"     '[ ! -f "$SITE/var/maintenance.json" ]'
check "uploads and hosting files survived it" '[ "$(cat "$SITE/public/uploads/products/p.jpg")" = photo ] && [ -d "$SITE/cgi-bin" ]'
check "the rolled-back leftovers are gone and backups are still mode 700" '[ -z "$(ls -d "$SITE".rolledback-* "$SITE.previous" 2>/dev/null)" ] && backups_private'

echo "Status, log, last update and check (written by the script itself; stdout is /dev/null as the admin page runs it)"
release 9.9.15
RBX_GIT_URL="file://$ORIGIN" bash "$ROOT/bin/rbx-install.sh" check --dir "$SITE" >"$T/last.log" 2>&1 </dev/null
check "check says a new commit is available and changes nothing" 'grep -q "\"new\":true" "$SITE/var/update-check.json" && [ "$(version)" = 9.9.10 ] && folder_unchanged'
PATH="$T/bin:$PATH" RBX_GIT_URL="file://$ORIGIN" bash "$ROOT/bin/rbx-install.sh" update --php "$PHP" --composer "$COMPOSER_FOR_TEST" --dir "$SITE" >/dev/null 2>&1 </dev/null
check "writes a final JSON status with an epoch" '"$PHP" -r "\$s = json_decode(file_get_contents(\$argv[1]), true); exit(\$s[\"state\"] === \"done\" && str_contains(\$s[\"message\"], \"9.9.15\") && \$s[\"epoch\"] > 1700000000 ? 0 : 1);" "$SITE/var/update-status.json"'
check "writes its log with stdout discarded" 'grep -q "Updated to 9.9.15" "$SITE/var/update.log"'
check "records the last update as epoch seconds" '"$PHP" -r "\$s = json_decode(file_get_contents(\$argv[1]), true); exit(\$s[\"mode\"] === \"update\" && \$s[\"epoch\"] > 1700000000 ? 0 : 1);" "$SITE/var/update-last.json"'
check "an update started like the admin page does it (no terminal, stdout discarded) still keeps the folder" 'folder_unchanged'
RBX_GIT_URL="file://$ORIGIN" bash "$ROOT/bin/rbx-install.sh" check --dir "$SITE" >"$T/last.log" 2>&1 </dev/null
check "check says up to date once on the latest commit" 'grep -q "\"state\":\"ok\"" "$SITE/var/update-check.json" && grep -q "\"new\":false" "$SITE/var/update-check.json"'

echo "Lock"
mkdir "$SITE.update.lock"; echo $$ > "$SITE.update.lock/pid"
inst update --dir "$SITE"; rc=$?
check "refuses while another update runs" '[ "$rc" -ne 0 ] && grep -q "already running" "$T/last.log"'
check "leaves the other lock alone"       '[ -d "$SITE.update.lock" ]'

echo; echo "$PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
