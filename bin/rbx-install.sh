#!/usr/bin/env bash
# Installs or updates Maxeme Auto from the latest commit on main (or master) over a read-only SSH deploy key.
# Needs bash, curl, git, unzip and PHP >= 8.3 with pdo_sqlite. Composer is installed for this user if it is missing.
#
#   rbx-install.sh [install|update|rollback|check|auto] [--dir DIR] [--domain HOST] [--admin-domain HOST] [--php PATH]
#                  [--composer PATH] [--deploy-key PATH] [--dev] [--force-dirty] [--no-cron]
#
# ONE command does everything: `auto` (default) updates an existing install in --dir and installs into a missing or empty one.
# THE APP FOLDER (--dir) IS NEVER RENAMED, MOVED, DELETED OR RECREATED: our servers give that exact folder group=nobody, mode 750, and a
# new folder breaks the web server. A release is swapped in by moving the folder's CONTENTS (public/ keeps its own directory too).
#
# --php pins the PHP binary (cPanel's default `php` is often older); it is recorded as RBX_PHP in .env.local, and later runs and the
# cron line reuse it. --dev installs Composer's dev packages too (recorded as RBX_DEV=1). --force-dirty updates over uncommitted changes.
# With no terminal (the admin page starts it detached, cron, ssh without a tty) it never prompts: it takes the defaults. The dirty
# override is --force-dirty: on the command line, or the Override checkbox on the admin System Update page; nothing else turns it on.
# `check` asks GitHub for the latest commit and writes the answer to <dir>/var/update-check.json; it changes nothing else.
# update/rollback write what the admin page shows by themselves (stdout may go to /dev/null): <dir>/var/update-status.json,
# <dir>/var/update.log and, when they finish, <dir>/var/update-last.json (epoch seconds).
# $RBX_ALLOW_IP (comma-separated) keeps those IPs able to reach the site during an update.
# --deploy-key PATH: the read-only SSH deploy key (mode 600); `install` copies it to <dir>/var/.deploy_key, where every update finds it.
# Test hooks: $RBX_GIT_URL (another repository), $RBX_DEPLOY_KEY_FILE (a key on disk, wins over --deploy-key), $RBX_COMPOSER_ARGS, $RBX_MIN_PHP_ID.
set -euo pipefail

REPO_URL="${RBX_GIT_URL:-git@github.com:axcelmediacorp/maxemeauto-symfony.git}"
# GitHub's published SSH host key, pinned so the first connection cannot be intercepted.
GITHUB_HOST_KEY="github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl"
# The deploy key is NEVER in git: it is read from <app dir>/var/.deploy_key (mode 600; var/ is gitignored and never touched by a swap),
# or from --deploy-key on the first install. The admin page's Generate Key button writes it there.
MIN_PHP_ID="${RBX_MIN_PHP_ID:-80300}"
MIN_SQLITE="3.26.0"
# Untracked per-server paths an update leaves exactly where they are (they are never moved out of the app folder): the secrets file, the
# hosting panel's php.ini/.user.ini/.htaccess/cgi-bin/.well-known, and the uploaded files. Files and folders; the .env.*.local files are added too.
# (public/.htaccess is tracked in this repository, so it is replaced like any other file.) Also a push-to-deploy hook (its git settings are
# copied by keep_push_settings), and the symlinks somebody put in public/ (load_carry adds them).
CARRY_PATHS=".env.local public/uploads config/secrets/prod/prod.decrypt.private.php php.ini .user.ini .htaccess public/php.ini public/.user.ini cgi-bin .well-known public/.well-known .git/hooks/post-receive"
CARRY_ALL=""

MODE=auto; DIR=""; DOMAIN=""; ADMIN_DOMAIN=""; PHP_BIN=""; COMPOSER_BIN=""; YES=0; SKIP_CRON=0; DEV=""; FORCE_DIRTY=0
DEPLOY_KEY_ARG=""; DEPLOY_KEY_SRC=""; WORK=""; PHP=""; COMPOSER=""; LOCKDIR=""; STAGING_DIR=""; MAINT=0; COMMITTED=0
BRANCH=""; LATEST_SHA=""; RECORD=0; CHECK_MODE=0

# What the admin page shows is written here, by the script, under <dir>/var (stdout/stderr may be /dev/null). RECORD=1 once a run owns the
# folder (after the update lock); a run that lost the lock, or `check`, never touches the status or log of the run in progress.
run_file() { [ -n "$DIR" ] && [ -d "$DIR/var" ] && printf '%s/var/%s' "$DIR" "$1"; }
json_text() { printf '%s' "$1" | tr '\n\r\t' '   ' | tr -d '"\\\000-\037'; }
write_json() { # write_json <file name in var/> <json>
    local f; f="$(run_file "$1")" || return 0
    { printf '%s\n' "$2" > "$f.tmp" && mv "$f.tmp" "$f"; } 2>/dev/null || true
}
status() { # status <state> <message>
    [ "${RECORD:-0}" = 1 ] || return 0
    write_json update-status.json "$(printf '{"state":"%s","message":"%s","time":"%s","epoch":%s}' "$1" "$(json_text "$2")" "$(date -u +%FT%TZ)" "$(date +%s)")"
}
log_line() { # log_line <text>: append to var/update.log
    [ "${RECORD:-0}" = 1 ] || return 0
    local f; f="$(run_file update.log)" || return 0
    { printf '%s\n' "$1" >> "$f"; } 2>/dev/null || true
}
# The System Update page's "Last run" box shows var/update.log and nothing else, so output a failing step prints only to the terminal
# is invisible there. log_output copies ALL of a command's output into the log, indented under the step that produced it.
log_output() { # log_output <text>
    local line
    while IFS= read -r line; do [ -n "$line" ] && log_line "     $line"; done < <(printf '%s\n' "$1")
    return 0
}
# step <failure message> <command...>: runs it with stdout and stderr captured; everything it printed goes to the log, success or not.
# On failure it also prints the output and dies with the message.
step() {
    local msg="$1" out rc=0
    shift
    out="$("$@" 2>&1)" || rc=$?
    log_output "$out"
    if [ "$rc" -ne 0 ]; then
        printf '%s\n' "$out" >&2
        die "$msg"
    fi
    return 0
}
# soft_step <warning> <command...>: same capture and logging, but a failure only warns (best-effort steps). Always returns 0.
soft_step() {
    local msg="$1" out rc=0
    shift
    out="$("$@" 2>&1)" || rc=$?
    log_output "$out"
    [ "$rc" -eq 0 ] || warn "$msg"
    return 0
}
# The last finished update/rollback/install: epoch seconds, shown on the page in the app timezone.
write_last() { # write_last <mode> <label>
    write_json update-last.json "$(printf '{"mode":"%s","label":"%s","epoch":%s}' "$1" "$(json_text "$2")" "$(date +%s)")"
}
# The answer of `check`: epoch seconds, the branch, the installed and the latest commit.
write_check() { # write_check <state ok|error> <message> [branch] [local] [remote]
    local new=false; [ -n "${5:-}" ] && [ "${4:-}" != "$5" ] && new=true
    write_json update-check.json "$(printf '{"state":"%s","message":"%s","epoch":%s,"branch":"%s","local":"%s","remote":"%s","new":%s}' \
        "$1" "$(json_text "$2")" "$(date +%s)" "$(json_text "${3:-}")" "${4:-}" "${5:-}" "$new")"
}
info() { printf '\033[1;34m==>\033[0m %s\n' "$*"; status running "$*"; log_line "==> $*"; }
warn() { printf '\033[1;33m!!\033[0m %s\n' "$*" >&2; log_line "!! $*"; }
die()  {
    status failed "$*"; [ "$CHECK_MODE" = 0 ] || write_check error "$*"
    printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; log_line "ERROR: $*"; exit 1
}

# Runs on every exit, including INT/TERM/HUP (below). An abort while maintenance mode is on never leaves the site down or on a
# half-swapped tree: the old code and its pre-update DB come back (best effort), then maintenance is lifted.
cleanup() {
    # COMMITTED: the new code passed its health check; a late signal must not restore the old DB under it.
    if [ "$MAINT" = 1 ] && [ "$COMMITTED" = 0 ] && [ -n "$DIR" ] && [ -d "$DIR" ]; then
        warn "Aborted during maintenance mode; restoring the previous state."
        MAINT=0
        undo_swap || true
        if [ -f "$DIR/var/backups/.inflight" ]; then restore_inflight || true; fi
        rm -rf "${DIR:?}/var/cache"
        maintenance_off || true
    fi
    [ -z "$WORK" ] || rm -rf "${WORK:?}"
    [ -z "$STAGING_DIR" ] || rm -rf "${STAGING_DIR:?}"
    [ -z "$LOCKDIR" ] || rm -rf "${LOCKDIR:?}"
}
trap cleanup EXIT
trap 'exit 143' INT TERM HUP

ask() { # ask <prompt> <default> -> echoes answer
    local answer
    if [ "$YES" = 1 ]; then printf '%s' "$2"; return; fi   # no terminal: the default
    read -r -p "$1${2:+ [$2]}: " answer
    printf '%s' "${answer:-$2}"
}

confirm() { # confirm <prompt> <default y|n>
    [ "$YES" = 1 ] && { [ "$2" = y ]; return; }
    local answer; read -r -p "$1 [$2]: " answer
    case "${answer:-$2}" in y|Y|yes) return 0 ;; *) return 1 ;; esac
}

parse_args() {
    while [ $# -gt 0 ]; do
        case "$1" in
            install|update|rollback|check|auto) MODE="$1" ;;
            --dir) DIR="${2:?--dir needs a value}"; shift ;;
            --domain) DOMAIN="${2:?--domain needs a value}"; shift ;;
            --admin-domain) ADMIN_DOMAIN="${2:?--admin-domain needs a value}"; shift ;;
            --php) PHP_BIN="${2:?--php needs a value}"; shift ;;
            --composer) COMPOSER_BIN="${2:?--composer needs a value}"; shift ;;
            --deploy-key) DEPLOY_KEY_ARG="${2:?--deploy-key needs a value}"; shift ;;
            --dev) DEV=1 ;;
            --force-dirty) FORCE_DIRTY=1 ;;
            --no-cron) SKIP_CRON=1 ;;
            -h|--help) sed -n '2,21p' "$0"; exit 0 ;;
            *) die "Unknown argument: $1" ;;
        esac
        shift
    done
}

abs_path() { # an existing folder resolves to its real path (so "." works); a folder that does not exist yet keeps its name
    if [ -d "$1" ]; then (cd "$1" && pwd -P); else printf '%s/%s' "$(cd "$(dirname "$1")" && pwd -P)" "$(basename "$1")"; fi
}

# A setting this installer recorded in <dir>/.env.local (RBX_PHP, RBX_DEV, RBX_COMPOSER).
env_setting() { # env_setting <name>
    [ -n "$DIR" ] && [ -f "$DIR/.env.local" ] || return 0
    sed -n "s/^$1=//p" "$DIR/.env.local" | head -n1 | tr -d "\"'"
}

set_env_setting() { # set_env_setting <name> <value>
    local file="$DIR/.env.local"
    if grep -q "^$1=" "$file"; then
        sed -i "s#^$1=.*#$1=$2#" "$file"
    else
        [ -z "$(tail -c1 "$file")" ] || echo >> "$file"   # never glue it onto an unterminated last line
        printf '%s=%s\n' "$1" "$2" >> "$file"
    fi
}

# ---- preflight -------------------------------------------------------------------------------

# --php, else the PHP this install recorded, else the newest cPanel EasyApache PHP, else `php`.
find_php() {
    local candidate recorded; recorded="${RBX_PHP:-$(env_setting RBX_PHP)}"
    for candidate in "$PHP_BIN" "$recorded" /usr/local/bin/ea-php85 /usr/local/bin/ea-php84 /usr/local/bin/ea-php83 \
        /opt/cpanel/ea-php85/root/usr/bin/php /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php "$(command -v php || true)"; do
        [ -n "$candidate" ] || continue
        [ -x "$candidate" ] || { [ "$candidate" != "$PHP_BIN" ] || die "--php $PHP_BIN is not an executable."; continue; }
        if "$candidate" -r "exit(PHP_VERSION_ID >= $MIN_PHP_ID ? 0 : 1);" 2>/dev/null; then PHP="$(abs_path "$candidate")"; return; fi
        [ "$candidate" != "$PHP_BIN" ] || die "--php $PHP_BIN is older than the PHP this app needs (8.3)."
    done
    die "PHP 8.3 or newer not found. Pass one with --php /path/to/php (e.g. /opt/cpanel/ea-php83/root/usr/bin/php)."
}

check_tools() {
    local tool
    for tool in curl git unzip; do command -v "$tool" >/dev/null || die "'$tool' is required but not installed."; done
    local missing="" modules
    modules="$("$PHP" -m)"   # not piped into `grep -q`: its early exit would SIGPIPE php and trip pipefail
    for tool in ctype iconv pdo_sqlite mbstring openssl; do
        printf '%s\n' "$modules" | grep -qix "$tool" || missing="$missing $tool"
    done
    [ -z "$missing" ] || die "PHP is missing required extension(s):$missing. Enable them in your host's PHP settings."
    "$PHP" -r 'exit(version_compare((new PDO("sqlite::memory:"))->query("SELECT sqlite_version()")->fetchColumn(), $argv[1], ">=") ? 0 : 1);' "$MIN_SQLITE" \
        || die "PHP's SQLite is older than $MIN_SQLITE, which the app requires."
}

# ---- source: git over the deploy key ---------------------------------------------------------

git_setup() {
    export GIT_TERMINAL_PROMPT=0
    case "$REPO_URL" in git@*|ssh://*) ;; *) return 0 ;; esac   # a local or https test repository needs no key
    command -v ssh >/dev/null || die "'ssh' is required but not installed."
    local key="$WORK/deploy_key" src=""
    if [ -n "${RBX_DEPLOY_KEY_FILE:-}" ]; then src="$RBX_DEPLOY_KEY_FILE"
    elif [ -n "$DEPLOY_KEY_ARG" ]; then src="$DEPLOY_KEY_ARG"
    elif [ -n "$DIR" ] && [ -f "$DIR/var/.deploy_key" ]; then src="$DIR/var/.deploy_key"
    fi
    [ -n "$src" ] || die "No deploy key. Put the read-only deploy key at ${DIR:-<app dir>}/var/.deploy_key (chmod 600; the admin page's Generate Key makes one), or pass --deploy-key PATH."
    [ -f "$src" ] || die "Deploy key $src does not exist."
    local mode; mode="$(stat -c %a "$src" 2>/dev/null || stat -f %Lp "$src")"
    case "$mode" in *00) ;; *) die "Deploy key $src is readable by others (mode $mode); run: chmod 600 $src" ;; esac
    ( umask 077; cat "$src" > "$key" )
    grep -q 'PRIVATE KEY' "$key" || die "$src is not a private key. Put the read-only deploy key at ${DIR:-<app dir>}/var/.deploy_key (chmod 600), or pass --deploy-key PATH."
    DEPLOY_KEY_SRC="$src"
    printf '%s\n' "${RBX_KNOWN_HOSTS:-$GITHUB_HOST_KEY}" > "$WORK/known_hosts"
    export GIT_SSH_COMMAND="ssh -i $key -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$WORK/known_hosts"
}

# On install, keeps the key (given by --deploy-key) at <dir>/var/.deploy_key, mode 600, so every later update finds it.
remember_deploy_key() {
    [ -n "$DEPLOY_KEY_SRC" ] || return 0
    [ "$DEPLOY_KEY_SRC" != "$DIR/var/.deploy_key" ] || return 0
    mkdir -p "$DIR/var"
    ( umask 077; cat "$DEPLOY_KEY_SRC" > "$DIR/var/.deploy_key" )
    chmod 600 "$DIR/var/.deploy_key"
}

# Sets BRANCH (main, else master) and LATEST_SHA, its newest commit.
remote_head() {
    local heads
    heads="$(git ls-remote --heads "$REPO_URL" main master 2>"$WORK/git.err")" \
        || die "Could not reach $REPO_URL: $(tail -n1 "$WORK/git.err")"
    BRANCH=main; LATEST_SHA="$(printf '%s\n' "$heads" | awk '$2 == "refs/heads/main" {print $1}')"
    if [ -z "$LATEST_SHA" ]; then BRANCH=master; LATEST_SHA="$(printf '%s\n' "$heads" | awk '$2 == "refs/heads/master" {print $1}')"; fi
    [ -n "$LATEST_SHA" ] || die "$REPO_URL has neither a main nor a master branch."
}

# 2.1: a folder next to <dir> that does not exist yet (<parent>/temp-<random>), on the same filesystem so the swap is a rename. An install
# into a folder whose parent is not writable (the folder made for us by the host) stages in the work dir instead; an update needs the parent.
new_temp_dir() { # new_temp_dir <parent>
    local d parent="$1"
    [ -w "$parent" ] || parent="$WORK"
    while :; do d="$parent/temp-$RANDOM$RANDOM"; [ -e "$d" ] || break; done
    printf '%s' "$d"
}

# 2.2 + 3: the temp folder is made private, the existing vendor/ is copied into it FIRST (Composer then has almost nothing to download),
# then the code is fetched into it. `git clone` refuses a non-empty folder, so: init, remote add, shallow fetch, force checkout (vendor/ is
# gitignored, so the checkout leaves it alone).
fetch_latest() { # fetch_latest <dest, must not exist>
    local dest="$1"
    mkdir -m 700 "$dest" || die "Could not create the temporary folder $dest."
    if [ -d "$DIR/vendor" ]; then
        info "Seeding vendor/ from the current install"
        cp -a "$DIR/vendor" "$dest/vendor" || die "Could not copy vendor/ into $dest."
    fi
    info "Fetching $BRANCH@${LATEST_SHA:0:7}"
    {
        git -C "$dest" init -q \
            && git -C "$dest" remote add origin "$REPO_URL" \
            && git -C "$dest" fetch -q --depth 1 origin "$BRANCH" \
            && git -C "$dest" checkout -q -f -B "$BRANCH" FETCH_HEAD
    } 2>"$WORK/git.err" || { log_output "$(cat "$WORK/git.err")"; die "git fetch failed: $(tail -n1 "$WORK/git.err")"; }
    LATEST_SHA="$(git -C "$dest" rev-parse HEAD)"   # the branch may have moved since ls-remote
    keep_push_settings "$dest"
}

# A server that is also deployed with `git push` keeps accepting pushes: the new .git gets the old one's settings for it.
keep_push_settings() { # keep_push_settings <dest>
    local key value
    [ -d "$DIR/.git" ] || return 0
    for key in receive.denyCurrentBranch core.hooksPath; do
        value="$(git config --file "$DIR/.git/config" --get "$key" 2>/dev/null || true)"
        [ -z "$value" ] || git -C "$1" config "$key" "$value" || warn "Could not keep the git setting $key."
    done
}

local_commit() { [ -d "$DIR/.git" ] && git -c safe.directory="$DIR" -C "$DIR" rev-parse HEAD 2>/dev/null || true; }

label() { # label <dir>: "1.4.0 (abc1234)", the VERSION file plus the commit
    local v="" c=""
    [ ! -f "$1/VERSION" ] || v="$(tr -d '[:space:]' < "$1/VERSION")"
    [ ! -d "$1/.git" ] || c="$(git -c safe.directory="$1" -C "$1" rev-parse --short HEAD 2>/dev/null || true)"
    printf '%s' "${v:-unknown}${c:+ ($c)}"
}

# ---- composer --------------------------------------------------------------------------------

# --composer, else `composer` on PATH or in ~/.local/bin, as long as it runs with the pinned PHP; otherwise installs it for this user.
find_composer() {
    local candidate home="${HOME:-$(dirname "$DIR")}" tools="${HOME:-$(dirname "$DIR")}/.local/bin"
    # The admin page starts this script from PHP-FPM with a bare PATH, so a `composer` found over SSH is not on it. Every run records the
    # Composer it used as RBX_COMPOSER in .env.local and tries that first, plus the usual hosting locations, so the page finds the same one.
    for candidate in "$COMPOSER_BIN" "$(env_setting RBX_COMPOSER)" "$(command -v composer || true)" "$tools/composer" \
        /opt/cpanel/composer/bin/composer /usr/local/bin/composer /usr/bin/composer "$home/bin/composer" "$home/composer.phar"; do
        [ -n "$candidate" ] && [ -f "$candidate" ] || continue
        # A shell wrapper "runs" under PHP too (PHP echoes it), so the output must really be Composer's.
        if "$PHP" "$candidate" --version 2>/dev/null | grep -q '^Composer'; then COMPOSER="$candidate"; remember_composer; return; fi
    done
    [ -z "$COMPOSER_BIN" ] || die "--composer $COMPOSER_BIN does not run with $PHP."
    info "Composer not found; installing it into $tools"
    mkdir -p "$tools"
    curl -fsSL https://getcomposer.org/installer -o "$WORK/composer-setup.php" || die "Could not download the Composer installer."
    local expected actual
    expected="$(curl -fsSL https://composer.github.io/installer.sig)" || die "Could not download the Composer installer's checksum."
    actual="$("$PHP" -r 'echo hash_file("sha384", $argv[1]);' "$WORK/composer-setup.php")"
    [ -n "$expected" ] && [ "$expected" = "$actual" ] || die "The Composer installer's checksum does not match; refusing to run it."
    # The setup script downloads Composer with allow_url_fopen, which some hosts switch off; it is allowed for this one run only.
    "$PHP" -d allow_url_fopen=1 "$WORK/composer-setup.php" --quiet --install-dir="$tools" --filename=composer || die "Composer could not be installed."
    COMPOSER="$tools/composer"
    remember_composer
}

# Records the Composer this run used (RBX_COMPOSER in .env.local), so the next run, from SSH or from the admin page, uses the same one.
remember_composer() {
    [ -n "$DIR" ] && [ -f "$DIR/.env.local" ] || return 0
    case "$COMPOSER" in /*) ;; *) return 0 ;; esac
    [ "$(env_setting RBX_COMPOSER)" = "$COMPOSER" ] || set_env_setting RBX_COMPOSER "$COMPOSER"
}

# 4: composer install --no-dev --optimize-autoloader (--dev keeps the dev packages).
composer_install() { # composer_install <dir>
    local args=(install --no-interaction --no-progress --no-scripts --optimize-autoloader)
    [ "$DEV" = 1 ] || args+=(--no-dev)
    info "Installing dependencies (composer${DEV:+, with dev packages})"
    # shellcheck disable=SC2086 # RBX_COMPOSER_ARGS is a list of extra flags
    local composer_rc=0
    ( cd "$1" && COMPOSER_MEMORY_LIMIT=-1 "$PHP" "$COMPOSER" "${args[@]}" ${RBX_COMPOSER_ARGS:-} ) >"$WORK/composer.log" 2>&1 || composer_rc=$?
    log_output "$(cat "$WORK/composer.log")"
    [ "$composer_rc" -eq 0 ] || { tail -n 20 "$WORK/composer.log" >&2; die "composer install failed."; }
    # Composer plugins (symfony/runtime) are skipped as root without COMPOSER_ALLOW_SUPERUSER, which leaves the front controller unbootable.
    [ -f "$1/vendor/autoload_runtime.php" ] || die "composer install did not write vendor/autoload_runtime.php (as root, set COMPOSER_ALLOW_SUPERUSER=1)."
    ( cd "$1" && "$PHP" -r 'require "vendor/composer/platform_check.php";' ) >/dev/null 2>&1 \
        || die "The new code needs a newer PHP or extensions than $PHP provides. Nothing was changed."
}

# ---- app steps -------------------------------------------------------------------------------

# cache:clear compiles every template and needs more than the 128 MB many hosts give the command line.
console() { (cd "$1" && shift && "$PHP" -d memory_limit=1G bin/console "$@" --env=prod --no-interaction); }

# DATABASE_URL must be the SQLite file under var/ (the default); prints its path relative to the install folder.
db_relpath() { # db_relpath <dir>
    local url prefix='sqlite:///%kernel.project_dir%/var/' rel
    url="$(sed -n 's/^DATABASE_URL=//p' "$1/.env.local" 2>/dev/null | head -n1 | tr -d "\"'")"
    url="${url:-${prefix}data_%kernel.environment%.db}"
    case "$url" in "$prefix"*) ;; *) die "The updater only supports the SQLite file under var/ that this app installs with (DATABASE_URL=$url)." ;; esac
    rel="${url#"$prefix"}"
    case "$rel" in */*|"") die "Unsupported DATABASE_URL: $url" ;; esac
    printf 'var/%s' "${rel//%kernel.environment%/prod}"
}

finalize_app() { # finalize_app <dir>
    local dir="$1"
    mkdir -p "$dir/var/log" "$dir/var/share"
    info "Compiling production environment"
    # This app has no `dotenv:dump` console command (Flex's `composer dump-env` is a Composer plugin), so the Dotenv component's own command
    # class compiles .env + .env.local into .env.local.php directly.
    ( cd "$dir" && "$PHP" -r 'require "vendor/autoload.php";
        exit((new Symfony\Component\Dotenv\Command\DotenvDumpCommand(getcwd()))->run(new Symfony\Component\Console\Input\ArrayInput(["env" => "prod"]), new Symfony\Component\Console\Output\NullOutput()));' ) \
        || die "Compiling .env.local.php failed."
    chmod 600 "$dir/.env.local.php"   # holds APP_SECRET and MAILER_DSN
    local envout envrc=0
    envout="$(console "$dir" app:verify-prod-env 2>&1)" || envrc=$?
    printf '%s\n' "$envout"
    log_output "$envout"   # var/update.log is what the System Update page's "Last run" box shows (stdout/stderr never reach it)
    if [ "$envrc" -ne 0 ]; then
        die "The production environment check failed (app:verify-prod-env). The reasons are listed above (fix them in .env.local)."
    fi
    step "assets:install failed." console "$dir" assets:install public
    info "Running database migrations"
    step "Database migrations failed." console "$dir" doctrine:migrations:migrate --allow-no-migration
    step "cache:clear failed." console "$dir" cache:clear
    step "cache:warmup failed." console "$dir" cache:warmup
}

# The migrations ran, the app boots in prod (container, routes, Doctrine mapping), and the SQLite file is sound. (`doctrine:migrations:up-to-date`
# and `lint:container` are not used: this app has a migration that skips itself on a shipped database and so stays "new" for good, and a
# service that takes an optional null parameter, which lint:container rejects. Both are normal here, neither stops the app.)
health_check() { # health_check <dir>
    local dir="$1" db out
    out="$(console "$dir" doctrine:migrations:status 2>&1)" && log_output "$out" || { log_output "$out"; return 1; }
    out="$(console "$dir" doctrine:schema:validate --skip-sync 2>&1)" && log_output "$out" || { log_output "$out"; return 1; }
    out="$(console "$dir" debug:router 2>&1)" && log_output "$out" || { log_output "$out"; return 1; }
    db="$dir/$(db_relpath "$dir")"
    "$PHP" -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("PRAGMA busy_timeout = 5000");
        exit($p->query("PRAGMA quick_check")->fetchColumn() === "ok" && $p->query("PRAGMA foreign_key_check")->fetch() === false ? 0 : 1);' "$db"
}

write_env_local() { # write_env_local <dir> <public domain> <admin domain>
    local dir="$1" domain="$2" admin="$3" secret
    secret="$("$PHP" -r 'echo bin2hex(random_bytes(32));')"
    umask 077
    cat > "$dir/.env.local" <<EOF
APP_ENV=prod
APP_SECRET=$secret
DEFAULT_URI=https://$domain
ADMIN_HOST=$admin
CUSTOMER_HOST=$domain
MAILER_FROM=noreply@$domain
# Set a real transport before real use, then delete .env.local.php (the compiled copy of this file; every update writes it again).
# MAILER_DSN=smtp://user:pass@smtp.example.com:587
# The PHP binary bin/rbx-install.sh updates with (and the cron line runs); change it with: rbx-install.sh update --php /path/to/php
RBX_PHP=$PHP
RBX_DEV=${DEV:-0}
EOF
    umask 022
}

# The ONE cron line: the worker reads the async transport (the mail queue), runs for just under an hour, and the next minute's start takes
# over; flock keeps it to one instance, and it does nothing while var/maintenance.json exists (an update is swapping the code).
cron_lines() { # cron_lines <dir>
    # Without flock nothing stops overlapping starts, so the worker lives 55 s, not an hour: at most a few overlap, never 60.
    local lock="" limit=55; command -v flock >/dev/null && { lock="flock -n var/cron.lock "; limit=3550; }
    printf '* * * * * cd %s && [ ! -f var/maintenance.json ] && %s%s bin/console messenger:consume async scheduler_default --time-limit=%s --sleep=5 --memory-limit=128M --env=prod >> var/log/messenger.log 2>&1\n' "$1" "$lock" "$PHP" "$limit"
}

setup_cron() { # setup_cron <dir>
    [ "$SKIP_CRON" = 0 ] || return 0
    command -v flock >/dev/null || warn "flock was not found, so the line has no single-instance guard and its worker lives 55 s instead of an hour (--time-limit=55); install flock (util-linux) for the one-hour worker."
    if command -v crontab >/dev/null && confirm "Add the cron job (the background worker that sends the queued email) now?" y; then
        # Replace only this folder's own worker lines, never anything else in the crontab.
        local current table rc=0
        current="$(crontab -l 2>&1)" || rc=$?
        # "no crontab for user" is normal; any other failure must not end in replacing the whole table.
        if [ "$rc" -eq 0 ] || case "$current" in *[Nn]o\ crontab*) true ;; *) false ;; esac; then
            [ "$rc" -eq 0 ] || current=""
            table="$(printf '%s\n' "$current" | awk -v d="cd $1 && " 'index($0, d) && /messenger:consume/ {next} {print}'; cron_lines "$1")"
            if printf '%s\n' "$table" | crontab -; then
                info "Cron job installed."; return
            fi
        fi
        warn "Could not edit the crontab automatically."
    fi
    warn "Add this cron entry yourself:"; cron_lines "$1"
}

# An update moves this folder's older worker line onto the current one (and onto the pinned PHP); an install with none of its own is left alone.
refresh_cron() { # refresh_cron <dir>
    if [ "$SKIP_CRON" != 0 ] || ! command -v crontab >/dev/null; then return 0; fi
    if crontab -l 2>/dev/null | awk -v d="cd $1 && " 'index($0, d) && /messenger:consume/ {found=1} END {exit !found}'; then
        local saved="${YES:-0}"; YES=1; setup_cron "$1"; YES="$saved"
    fi
}

# A new hosting folder already holds .htaccess/.user.ini/php.ini, so those (and folders) are OK.
check_install_dir() { # check_install_dir <dir>
    [ -d "$1" ] || return 0
    local found blockers
    found="$(find "$1" -mindepth 1 -maxdepth 1 -printf '%f\n' | sort)"
    [ -n "$found" ] || return 0
    blockers="$(find "$1" -mindepth 1 -maxdepth 1 ! -type d ! -name '.*' ! -name php.ini -printf '%f\n' | sort)"
    if [ -n "$blockers" ]; then
        die "$1 is not empty (only folders, dot-files and php.ini are allowed). Found: $(printf '%s' "$blockers" | tr '\n' ' ')"
    fi
    [ ! -e "$1/.git" ] || die "$1 already holds a .git folder; install into an empty folder."
    warn "$1 is not empty; installing anyway. Existing files kept: $(printf '%s' "$found" | tr '\n' ' ')"
}

# ---- the content swap: THE APP FOLDER ITSELF IS NEVER RENAMED, MOVED, DELETED OR RECREATED -------

# Fills CARRY_ALL: the carried paths plus this folder's .env.*.local files and the symlinks directly in public/ (none is in the repository).
load_carry() {
    CARRY_ALL="$CARRY_PATHS $(cd "$DIR" && ls -1d .env.*.local 2>/dev/null | tr '\n' ' ' || true)"
    CARRY_ALL="$CARRY_ALL $(cd "$DIR" && find public -maxdepth 1 -type l 2>/dev/null | tr '\n' ' ' || true)"
}
is_carried() { # is_carried <path relative to the app folder>: this path (or a parent of it) is carried
    local c
    for c in ${CARRY_ALL:-$CARRY_PATHS}; do
        [ "$1" = "$c" ] && return 0
        case "$1" in "$c"/*) return 0 ;; esac
    done
    return 1
}
is_carry_parent() { # is_carry_parent <path>: a carried path lives below it (so the folder itself must stay)
    local c
    for c in ${CARRY_ALL:-$CARRY_PATHS}; do
        case "$c" in "$1"/*) return 0 ;; esac
    done
    return 1
}

# Moves the entries of <src> into <dest>, one by one, never the folders they sit in. Skips var/ at the top (it never moves) and carried
# paths. A folder that exists on both sides (public/, a parent of a carried path, or any folder already in <dest>) is merged, so a
# directory that must keep its identity (the app folder, public/) keeps it. mv is a rename: same filesystem, no copying.
move_entries() { # move_entries <src dir> <dest dir> <relative path of src, "" for the app folder>
    local src="$1" dest="$2" rel="$3" e name path
    mkdir -p "$dest"
    for e in "$src"/* "$src"/.[!.]* "$src"/..?*; do
        [ -e "$e" ] || [ -L "$e" ] || continue
        name="$(basename "$e")"; path="${rel:+$rel/}$name"
        [ "$path" != var ] || continue
        if is_carried "$path"; then continue; fi
        if [ -d "$e" ] && [ ! -L "$e" ] && { [ "$path" = public ] || is_carry_parent "$path" || { [ -d "$dest/$name" ] && [ ! -L "$dest/$name" ]; }; }; then
            move_entries "$e" "$dest/$name" "$path"
        elif [ -e "$dest/$name" ] || [ -L "$dest/$name" ]; then
            continue   # already there (a file the hosting panel made, or a carried one): the existing one wins
        else
            mv "$e" "$dest/"
        fi
    done
    return 0
}

# Removes the empty folders left behind in a drained folder (never the app folder itself).
prune_empty() { find "$1" -depth -mindepth 1 -type d -empty -delete 2>/dev/null || true; rmdir "$1" 2>/dev/null || true; }

SWAP_MARKER=""
swap_marker() { # swap_marker <src> <dst> <phase>: what an interrupted run needs to put everything back
    local f="$DIR/var/backups/.swap"
    mkdir -p "$DIR/var/backups"; chmod 700 "$DIR/var/backups"
    printf 'src=%s\ndst=%s\nphase=%s\n' "$1" "$2" "$3" > "$f.tmp" && mv "$f.tmp" "$f"
}

# The swap: the folder's current contents go into <dst>, then <src>'s contents come in. Both folders are siblings of the app folder
# (<dir>.old-<stamp>, <dir>.previous, temp-<random>); the app folder, and public/ inside it, are never touched as folders.
# Phase out: some of the old contents are in <dst>, nothing new is in yet. Phase in: all old contents are out, new ones come in.
content_swap() { # content_swap <src: the tree to install> <dst: where the current tree goes>
    local src="$1" dst="$2"
    load_carry
    mkdir -p "$dst"; chmod 700 "$dst"
    swap_marker "$src" "$dst" out
    move_entries "$DIR" "$dst" ""
    swap_marker "$src" "$dst" in
    move_entries "$src" "$DIR" ""
    swap_marker "$src" "$dst" done
}

# Reverses a content_swap (whatever phase a kill left it in), so the folder holds exactly the code it held before; the marker goes last.
undo_swap() {
    local f="$DIR/var/backups/.swap" src dst phase
    [ -f "$f" ] || return 0
    src="$(sed -n 's/^src=//p' "$f")"; dst="$(sed -n 's/^dst=//p' "$f")"; phase="$(sed -n 's/^phase=//p' "$f")"
    [ -d "$dst" ] || { warn "The swap marker names $dst, which is gone; leaving the folder as it is."; return 1; }
    load_carry
    case "$phase" in
        out) ;;   # nothing new came in; only some old entries left
        *) mkdir -p "$src"; move_entries "$DIR" "$src" "" ;;   # new entries (all or some) go back where they came from
    esac
    move_entries "$dst" "$DIR" ""
    prune_empty "$dst"
    rm -f "$f"
}

swap_done() { rm -f "${DIR:?}/var/backups/.swap"; }

# ---- modes -----------------------------------------------------------------------------------

do_install() {
    [ -n "$DIR" ] || DIR="$(ask "Install folder" "$HOME/maxemeauto-symfony")"
    [ -n "$DIR" ] || die "No install folder given (--dir)."
    check_install_dir "$DIR"
    if [ -z "$DOMAIN" ]; then DOMAIN="$(ask "Public domain name of the shop (e.g. shop.example.com)" "")"; fi
    DOMAIN="$(printf '%s' "$DOMAIN" | sed -E 's#^https?://##; s#/.*$##')"
    printf '%s' "$DOMAIN" | grep -Eq '^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$' || die "\"$DOMAIN\" is not a valid domain name (--domain)."
    if [ -z "$ADMIN_DOMAIN" ]; then ADMIN_DOMAIN="$(ask "Admin domain name" "admin.$DOMAIN")"; fi
    ADMIN_DOMAIN="$(printf '%s' "$ADMIN_DOMAIN" | sed -E 's#^https?://##; s#/.*$##')"
    printf '%s' "$ADMIN_DOMAIN" | grep -Eq '^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}$' || die "\"$ADMIN_DOMAIN\" is not a valid domain name (--admin-domain)."
    [ -d "$DIR" ] || mkdir -p "$DIR"   # an existing folder (the host made it, with its own owner and mode) is used as it is
    DIR="$(abs_path "$DIR")"
    DEV="${DEV:-0}"; [ "$DEV" = 1 ] || DEV=""

    find_composer
    git_setup
    remember_deploy_key
    remote_head
    STAGING_DIR="$(new_temp_dir "$(dirname "$DIR")")"
    fetch_latest "$STAGING_DIR"
    composer_install "$STAGING_DIR"
    # Merge into $DIR (it may hold starter files); a file already there is kept. Entries are moved, the folder is not touched.
    CARRY_ALL=""
    move_entries "$STAGING_DIR" "$DIR" ""
    rm -rf "${STAGING_DIR:?}"; STAGING_DIR=""
    RECORD=1
    write_env_local "$DIR" "$DOMAIN" "$ADMIN_DOMAIN"
    remember_composer   # find_composer ran before .env.local existed
    finalize_app "$DIR"
    mkdir -p "$DIR/var/backups"; chmod 700 "$DIR/var/backups"

    setup_cron "$DIR"
    local email=""
    if [ "$YES" = 0 ] && confirm "Create the first Tech Support admin (the highest role) now?" y; then
        email="$(ask "Admin email" "")"
    fi
    if [ -n "$email" ]; then
        # Interactive on purpose: the command asks for the password with hidden input.
        ( cd "$DIR" && "$PHP" bin/console app:create-admin --email="$email" --role=ROLE_TECH_SUPPORT --env=prod ) \
            || warn "Admin creation failed; run: cd $DIR && $PHP bin/console app:create-admin --email=you@example.com --role=ROLE_TECH_SUPPORT --env=prod"
    else
        warn "Create the first Tech Support admin: cd $DIR && $PHP bin/console app:create-admin --email=you@example.com --role=ROLE_TECH_SUPPORT --env=prod"
    fi
    status done "Installed $(label "$DIR")"; write_last install "$(label "$DIR")"

    cat <<EOF

Installed $(label "$DIR") in $DIR

Left for you to do by hand:
  1. Point the Document Root of $DOMAIN and $ADMIN_DOMAIN at:  $DIR/public   (and enable HTTPS)
  2. Set a real MAILER_DSN in $DIR/.env.local, then delete $DIR/.env.local.php (the compiled copy; the next update writes it again)
  3. Open https://$ADMIN_DOMAIN/admin
Update later with one command, or the Update Now button at https://$ADMIN_DOMAIN/admin/system/update:
  bash $DIR/bin/rbx-install.sh update --dir $DIR
EOF
}

# ---- update helpers --------------------------------------------------------------------------

# The run owns the folder from here: a fresh log and status for the page. (A run that lost the lock below wrote neither.)
begin_run() { # begin_run <update|rollback>
    RECORD=1
    local f; f="$(run_file update.log)" && { : > "$f"; } 2>/dev/null || true
    info "Starting $1"
}

acquire_lock() {
    local lock="${DIR:?}.update.lock" pid
    if ! mkdir "$lock" 2>/dev/null; then
        pid="$(cat "$lock/pid" 2>/dev/null || true)"
        if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then die "Another update is already running (pid $pid)."; fi
        warn "Removing a stale update lock."
        rm -rf "${lock:?}"; mkdir "$lock" || die "Could not take the update lock."
    fi
    LOCKDIR="$lock"; echo $$ > "$lock/pid"
}

require_installed() {
    [ -f "$DIR/bin/console" ] && [ -f "$DIR/.env.local" ] || die "$DIR is not an installation (no bin/console / .env.local)."
    [ -f "$DIR/$(db_relpath "$DIR")" ] || die "$DIR has no database: an earlier install did not finish. Empty the folder and install again."
}

# Uncommitted changes would be discarded by the swap: list them and stop, unless --force-dirty (the admin page passes it only when its Override box is ticked).
check_clean() {
    if [ ! -d "$DIR/.git" ]; then
        warn "$DIR is not a git checkout, so local changes cannot be checked; its code is replaced as a whole."
        return 0
    fi
    local changes path keep line
    changes="$(git -c safe.directory="$DIR" -C "$DIR" status --porcelain --untracked-files=all 2>&1)" || die "git status failed in $DIR: $changes"
    keep=""; load_carry
    while IFS= read -r line; do
        [ -n "$line" ] || continue
        path="${line:3}"
        if is_carried "$path"; then continue; fi   # per-server files stay where they are
        case "$path" in var/*|error_log|*/error_log) continue ;; esac   # var/ is runtime state a swap never touches (var/log/.gitkeep is tracked); error_log is the host's
        keep="$keep$line"$'\n'
    done <<< "$changes"
    [ -n "$keep" ] || return 0
    printf '%s' "$keep" | sed 's/^/     /' >&2
    # Also into var/update.log, which is what System Update's "Last run" box shows (stderr alone never reaches the page).
    log_line "Uncommitted changes in $DIR (M = modified, D = deleted, ?? = new file):"
    while IFS= read -r line; do [ -n "$line" ] && log_line "     $line"; done <<< "$keep"
    if [ "$FORCE_DIRTY" = 1 ]; then
        warn "Updating anyway (--force-dirty): the changes above are not carried over; they stay in $DIR.previous."
        return 0
    fi
    die "$DIR has uncommitted changes (listed above; M = modified, D = deleted, ?? = new file) that an update would discard. Commit them to the repository, revert them (git checkout -- <file>), or re-run with --force-dirty."
}

# A consistent copy of a live SQLite file on any SQLite >= 3.26 (VACUUM INTO needs 3.27, so it is not used):
# hold the write lock so no commit or checkpoint can run, then copy the database and its WAL together.
copy_db() { # copy_db <src> <dest>
    "$PHP" -r '
        $p = new PDO("sqlite:" . $argv[1]); $p->exec("PRAGMA busy_timeout = 5000");
        $p->exec("BEGIN IMMEDIATE");
        $ok = copy($argv[1], $argv[2]) && (!is_file($argv[1] . "-wal") || copy($argv[1] . "-wal", $argv[2] . "-wal"));
        $p->exec("ROLLBACK");
        exit($ok ? 0 : 1);' "$1" "$2" || die "Could not copy the database $1."
}

# Backups hold the whole database and .env.local: var/backups and every folder in it are for this user only (other users on the same
# VPS must not read them).
secure_backups() {
    [ -d "$DIR/var/backups" ] || return 0
    find "$DIR/var/backups" -type d -exec chmod 700 {} + 2>/dev/null || true
}

backup_dbs() { # backup_dbs <dest dir>
    local rel; rel="$(db_relpath "$DIR")"
    mkdir -p "$DIR/var/backups"; chmod 700 "$DIR/var/backups"
    mkdir -p "$1"; chmod 700 "$1"
    cp -p "$DIR/.env.local" "$DIR/.env.local.php" "$1/" 2>/dev/null || true
    [ ! -f "$DIR/$rel" ] || copy_db "$DIR/$rel" "$1/$(basename "$rel")"
    chmod 600 "$1"/* "$1"/.env.local 2>/dev/null || true
}

restore_dbs() { # restore_dbs <backup dir>
    local rel name; rel="$(db_relpath "$DIR")"; name="$(basename "$rel")"
    [ -f "$1/$name" ] || return 0
    rm -f "${DIR:?}/$rel-wal" "${DIR:?}/$rel-shm"
    cp -p "$1/$name" "$DIR/$rel" || return 1
    if [ -f "$1/$name-wal" ]; then cp -p "$1/$name-wal" "$DIR/$rel-wal" || return 1; fi
}

preflight() {
    local rel need_kb avail_kb
    [ -w "$(dirname "$DIR")" ] || die "$(dirname "$DIR") is not writable, so the new code cannot be prepared next to the app folder."
    need_kb=$(( $(du -sk --exclude=backups "$DIR" | cut -f1) * 2 + 102400 ))
    avail_kb="$(df -Pk "$(dirname "$DIR")" | awk 'NR==2 {print $4}')"
    [ "$avail_kb" -ge "$need_kb" ] || die "Not enough free disk space (need about $((need_kb / 1024)) MB, have $((avail_kb / 1024)) MB)."
    rel="$(db_relpath "$DIR")"
    if [ -f "$DIR/$rel" ]; then
        "$PHP" -r '$p = new PDO("sqlite:" . $argv[1]); $p->exec("PRAGMA busy_timeout = 5000"); exit($p->query("PRAGMA quick_check")->fetchColumn() === "ok" ? 0 : 1);' "$DIR/$rel" \
            || die "SQLite integrity check failed for $(basename "$rel"); refusing to update a damaged database."
    fi
}

# var/maintenance.json makes public/index.php answer 503 before the Kernel boots (App\Maintenance\MaintenanceGate); it self-expires.
maintenance_on() { # maintenance_on <message>
    mkdir -p "$DIR/var"; MAINT=1
    RBX_M_FILE="$DIR/var/maintenance.json" RBX_M_ALLOW="${RBX_ALLOW_IP:-}" RBX_M_MSG="$1" "$PHP" -r '
        $now = time();
        file_put_contents(getenv("RBX_M_FILE"), json_encode([
            "message" => getenv("RBX_M_MSG"), "since" => $now, "expires" => $now + 1800,
            "allow_ips" => array_values(array_filter(explode(",", getenv("RBX_M_ALLOW")))),
        ]), LOCK_EX);'
}
maintenance_off() { MAINT=0; rm -f "${DIR:?}/var/maintenance.json"; }

# The maintenance flag already stops cron from starting a worker; this ends the running one and waits for it (its flock) to let go.
stop_worker() {
    info "Stopping the background worker"
    soft_step "messenger:stop-workers failed (continuing)." console "$DIR" messenger:stop-workers
    if command -v flock >/dev/null && [ -f "$DIR/var/cron.lock" ]; then
        flock -w 30 "$DIR/var/cron.lock" true || warn "The worker did not stop within 30 s; continuing (it stops at its next check)."
    else
        sleep 3
    fi
}

# Restores the DB backup an in-flight update (or rollback) recorded (never "the newest one"); the marker goes only afterwards, so a restore
# that dies can be retried.
restore_inflight() {
    local backup
    backup="$(cat "$DIR/var/backups/.inflight" 2>/dev/null || true)"
    if [ -n "$backup" ] && [ -d "$backup" ]; then
        restore_dbs "$backup" || return 1   # explicit: callers in a trap run with errexit off, and the marker must outlive a failed restore
        # A restored backup belongs to a failed attempt; keep it, but not as a `rollback` target.
        mv "$backup" "$(dirname "$backup")/failed-$(basename "$backup")" || return 1
    fi
    rm -f "${DIR:?}/var/backups/.inflight"
}

# Put the previous code back and restore its DB (only ever used while maintenance blocks all writes).
rollback_swap() {
    undo_swap || true
    restore_inflight
    rm -rf "${DIR:?}/var/cache"
    soft_step "cache:clear failed (continuing)." console "$DIR" cache:clear
    soft_step "cache:warmup failed (continuing)." console "$DIR" cache:warmup
}

# A kill mid-swap leaves a swap marker; the next run puts everything back before doing anything else.
recover_interrupted() {
    rm -f "${DIR:?}/var/backups/.swap.tmp"   # a kill between writing the marker and renaming it into place
    if [ -f "$DIR/var/backups/.swap" ]; then
        warn "A previous update was interrupted; restoring the previous version first."
        rollback_swap
        maintenance_off
    elif [ -f "$DIR/var/backups/.inflight" ]; then
        warn "A previous update died while restoring its backup; finishing that first."
        restore_inflight
        maintenance_off
    fi
}

# Runs the new code against a COPY of the database while the live site keeps serving.
rehearse() { # rehearse <new code dir>
    local new="${1:?}" rel; rel="$(db_relpath "$DIR")"
    mkdir -p "$new/var"; cp -p "$DIR/.env.local" "$new/.env.local"
    [ ! -f "$DIR/$rel" ] || copy_db "$DIR/$rel" "$new/$rel"
    ( finalize_app "$new" && health_check "$new" ) || return 1
    rm -rf "${new:?}/var" "${new:?}/.env.local.php" "${new:?}/.env.local"
}

do_update() {
    recover_interrupted
    db_relpath "$DIR" >/dev/null   # refuses a DATABASE_URL other than the SQLite file under var/ (die in a $(...) would not stop the run)
    require_installed
    secure_backups
    if [ -z "$DEV" ]; then DEV="$(env_setting RBX_DEV)"; fi
    [ "$DEV" = 1 ] || DEV=""

    info "Checking for updates"
    git_setup
    remote_head
    local current; current="$(local_commit)"
    if [ "$current" = "$LATEST_SHA" ]; then
        if [ "$(env_setting RBX_PHP)" != "$PHP" ]; then   # --php re-pins an install that is already current, its cron line too
            set_env_setting RBX_PHP "$PHP"; refresh_cron "$DIR" || true
        fi
        info "Already up to date ($(label "$DIR"), $BRANCH)."; status done "Already up to date ($(label "$DIR"))."; return
    fi
    check_clean
    find_composer
    local from; from="$(label "$DIR")"

    local stamp old backup
    stamp="$(date +%Y%m%d%H%M%S)"; old="$DIR.old-$stamp"
    backup="$DIR/var/backups/pre-${LATEST_SHA:0:7}-$stamp"

    info "Checking disk space and database health"
    preflight

    STAGING_DIR="$(new_temp_dir "$(dirname "$DIR")")"
    fetch_latest "$STAGING_DIR"
    composer_install "$STAGING_DIR"
    local to; to="$(label "$STAGING_DIR")"
    info "Updating $from -> $to"

    info "Rehearsing $to on a copy of the database (site still live)"
    rehearse "$STAGING_DIR" || die "The rehearsal of $to failed. Nothing was changed; the live site was never touched."

    info "Maintenance mode on"
    maintenance_on "Updating to $to"
    stop_worker

    info "Backing up the database"
    backup_dbs "$backup"
    echo "$backup" > "$DIR/var/backups/.inflight"

    info "Swapping in $to (the folder $DIR itself stays; its contents are swapped)"
    content_swap "$STAGING_DIR" "$old"
    # The old code's compiled container must never serve the new code (it would miss new services/commands).
    rm -rf "${DIR:?}/var/cache"

    if ! ( finalize_app "$DIR" && health_check "$DIR" ); then
        warn "Update failed; rolling back to $from"
        rollback_swap
        maintenance_off
        die "Update to $to failed and was rolled back to $from."
    fi

    COMMITTED=1; swap_done; rm -f "${DIR:?}/var/backups/.inflight"   # committed: a kill from here on must not undo it
    # Record (or re-pin with --php) the PHP this install runs with; an install from before the installer has none yet.
    [ "$(env_setting RBX_PHP)" = "$PHP" ] || set_env_setting RBX_PHP "$PHP"
    rm -rf "${DIR:?}.previous"; mv "$old" "$DIR.previous"
    rm -rf "${STAGING_DIR:?}"; STAGING_DIR=""
    maintenance_off
    refresh_cron "$DIR" || warn "Could not update the crontab; run: crontab -e (README, \"Background worker\")."
    ls -1dt "$DIR"/var/backups/pre-* 2>/dev/null | tail -n +4 | xargs -r rm -rf
    secure_backups
    info "Updated to $to. DB backup: $backup. Previous code kept in $DIR.previous (undo: rbx-install.sh rollback --dir $DIR)."
    info "The cron line starts the background worker again within a minute."
    write_last update "$to"; status done "Updated to $to."
}

do_rollback() {
    recover_interrupted
    require_installed
    secure_backups
    [ -d "$DIR.previous" ] || die "No previous version is kept next to $DIR, so there is nothing to roll back to."
    local previous stamp bad backup safety
    previous="$(label "$DIR.previous")"
    stamp="$(date +%Y%m%d%H%M%S)"; bad="$DIR.rolledback-$stamp"
    [ "$YES" = 1 ] || confirm "Roll back to $previous? Data saved since the update is lost (the DB returns to its pre-update backup)." n || die "Rollback cancelled."

    backup="$(ls -1dt "$DIR"/var/backups/pre-* 2>/dev/null | head -n1 || true)"
    [ -n "$backup" ] || die "No pre-update database backup found; refusing to roll back."

    maintenance_on "Rolling back to $previous"
    stop_worker
    # A safety copy of today's database: an interrupted rollback returns to exactly this state.
    safety="$DIR/var/backups/rollback-$stamp"
    backup_dbs "$safety"
    echo "$safety" > "$DIR/var/backups/.inflight"

    info "Rolling back to $previous"
    content_swap "$DIR.previous" "$bad"
    restore_dbs "$backup"; rm -rf "${DIR:?}/var/cache"
    # The restored code keeps its own compiled env, so only its cache is cleared.
    soft_step "cache:clear failed on the restored code; clear var/cache by hand." console "$DIR" cache:clear
    soft_step "cache:warmup failed on the restored code (the first request warms it)." console "$DIR" cache:warmup
    COMMITTED=1; swap_done; rm -f "${DIR:?}/var/backups/.inflight"
    rm -rf "${bad:?}"; rm -rf "${DIR:?}.previous"
    maintenance_off
    secure_backups
    info "Rolled back to $previous. The cron line starts the background worker again within a minute."
    write_last rollback "$previous"; status done "Rolled back to $previous."
}

# `check`: is there a new commit on main/master? Read-only (git ls-remote over the deploy key); the answer goes to var/update-check.json.
do_check() {
    [ -n "$DIR" ] || die "check needs --dir."
    [ -f "$DIR/bin/console" ] || die "$DIR is not an installation (no bin/console)."
    command -v git >/dev/null || die "'git' is required but not installed."
    git_setup
    remote_head
    local current; current="$(local_commit)"
    if [ "$current" = "$LATEST_SHA" ]; then write_check ok "Up to date ($BRANCH@${LATEST_SHA:0:7})." "$BRANCH" "$current" "$LATEST_SHA"
    else write_check ok "A new commit is available: $BRANCH@${LATEST_SHA:0:7}." "$BRANCH" "$current" "$LATEST_SHA"; fi
    echo "Installed ${current:0:7}, latest $BRANCH@${LATEST_SHA:0:7}."
}

main() {
    parse_args "$@"
    # PHP-FPM clears the environment, so a run started from the admin page has no HOME; Composer refuses to run without one.
    if [ -z "${HOME:-}" ]; then HOME="$(getent passwd "$(id -u)" 2>/dev/null | cut -d: -f6)"; export HOME="${HOME:-$(cd ~ 2>/dev/null && pwd)}"; fi
    [ "$(id -u)" != 0 ] || export COMPOSER_ALLOW_SUPERUSER=1   # Composer skips its plugins as root otherwise (symfony/runtime among them)
    WORK="$(mktemp -d)"
    # No terminal on stdin and stdout (the admin page, cron, ssh without a tty): never prompt, take every default. No flag for it.
    if [ -t 0 ] && [ -t 1 ]; then YES=0; else YES=1; fi
    [ -z "$DIR" ] || DIR="${DIR/#\~/$HOME}"
    if [ "$MODE" = auto ]; then
        [ -n "$DIR" ] || DIR="$(ask "Install folder" "$HOME/maxemeauto-symfony")"
        [ -n "$DIR" ] || die "No install folder given (--dir)."
        DIR="${DIR/#\~/$HOME}"
        # An interrupted swap leaves a marker in var/backups (the folder itself always exists); that is an update to recover, never a fresh install.
        if { [ -f "$DIR/bin/console" ] && [ -f "$DIR/.env.local" ]; } || [ -f "$DIR/var/backups/.swap" ]; then MODE=update; else MODE=install; fi
    fi
    if [ "$MODE" != install ] && [ -z "$DIR" ]; then DIR="$(ask "Existing install folder" "$PWD")"; fi
    if [ "$MODE" = check ]; then CHECK_MODE=1; DIR="$(abs_path "$DIR")"; do_check; return; fi
    if [ "$MODE" = update ] || [ "$MODE" = rollback ]; then
        DIR="$(abs_path "$DIR")"; acquire_lock; begin_run "$MODE"   # one run at a time; from here its status and log are ours
    fi
    find_php   # after --dir is known: an install's recorded RBX_PHP pins it
    check_tools
    case "$MODE" in install) do_install ;; update) do_update ;; rollback) do_rollback ;; esac
}

main "$@"
