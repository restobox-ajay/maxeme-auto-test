# Dev server (set up 2026-11-23)

https://maxemenew.dev.rp017.webhelplogin.com — the Maxeme app at `/` (opens `/admin`), the mockup at `/mockup/`.

## Deploy the app

```bash
git push dev main
```

`dev` = `ssh://maxemend@maxemenew.dev.rp017.webhelplogin.com:2200/home/maxemend/app-root`, a plain repo on the
server with `receive.denyCurrentBranch=updateInstead`: the push updates the files, then the `post-receive` hook
(`~/app-root/.git/hooks/post-receive`, not in git; the server repo has `core.hooksPath` set to its own `.git/hooks`, as the composer scripts would otherwise point it at `.githooks`) finishes the deploy and prints what it did:

- `composer install --no-dev` when `composer.json` / `composer.lock` changed (`~/composer.phar`)
- `doctrine:migrations:migrate`
- `cache:clear`, `assets:install public`

Its log: `~/app-root/var/log/deploy.log`. A push is refused if someone edited tracked files on the server: commit
the change here and push instead.

## Server layout (`/home/maxemend`)

| Path | What |
|---|---|
| `app-root/` | the app (branch `main`); `711`, so the web server passes through but cannot list |
| `app-root/.env.local` | server settings, not in git (`600`): `APP_ENV=prod`, its own `APP_SECRET`, `DEFAULT_URI` and `ADMIN_HOST` = the dev host, `MAILER_DSN` / `MAILER_FROM` (see Email), `IMPORT_PHP_BINARY` |
| `app-root/var/data_prod.db` | SQLite (`600`). Copied from local on 2026-11-23, then cleaned the same day: no clients, vehicles, appointments, repair orders, invoices, payments, reminders, stock movements or logs; the settings, tax classes, payment types, email templates, the real service catalogue (341) and parts (55, stock 0) kept; the test catalogue (QA / test services, all labour, government fees and service categories, QA parts, category and vendor) and the `@example.invalid` accounts removed; then all staff accounts but `ajay@restobox.com` removed, and `ken@restobox.com` added (both Super Admin + Tech Support; Ken sets his password with "Forgot your password?"). `var/data_prod.db.bak-20261122225344` is the uncleaned copy, `var/data_prod.db.bak-before-staff-removal-*` the one with the 11 staff |
| `app-root/public/` | web root; `~/public_html` is a link to it |
| `app-root/public/mockup` | link to `mockup-root/public/mockup` |
| `app-root/public/pull-*.php` | link to the mockup's "Proceed" pull page |
| `app-root/public/.user.ini`, `php.ini`, `.well-known/` | cPanel's, copied from the mockup's web root (ignored by git) |
| `mockup-root/` | the mockup's own checkout (branch `mockup`, origin GitHub `axcelmediacorp/maxemeauto-symfony`); updated by its pull page, or `git push deploy mockup` from here |

PHP: `/opt/cpanel/ea-php82/root/usr/bin/php` (8.2, the site's default).

## Backups

The server's SQLite is 3.26, which has no `VACUUM INTO`: back up with `PRAGMA wal_checkpoint(TRUNCATE)` then `cp -p`.

## Email (switched on 2026-11-23)

The app sends through the server's cPanel mailbox **no-reply@maxemenew.dev.rp017.webhelplogin.com**:
`MAILER_DSN="smtps://no-reply%40maxemenew.dev.rp017.webhelplogin.com:<password>@mail.maxemenew.dev.rp017.webhelplogin.com:465"`
(the `@` in the user written once as `%40`, not `%%40`), `MAILER_FROM=no-reply@maxemenew.dev.rp017.webhelplogin.com`.
The password was generated on the server and is kept only in `~/.no-reply-mailbox-pass` (`600`) and `.env.local`;
after changing it in cPanel (Email Accounts), update both and run `cache:clear`. Earlier settings: `.env.local.bak-*`.

Checked: `bin/console mailer:test` to the mailbox itself arrived. Emails go through the queue (the cron worker
sends them within a minute). The database holds no clients and two staff logins (ajay@ and ken@restobox.com); staff added later get real
invitations and password resets. To switch email off again: `MAILER_DSN="null://null"`, then
`cache:clear`.

## Cron — ONE line for the app (MA-012, "One Cron", as in symfony-auth-boilerplate ADR-152)

The app has a single OS cron line: the Messenger worker, which reads `async` (emails, GHL calls) and
`scheduler_default`. Everything else that used to have its own line runs inside that worker from
`App\Maxeme\Scheduler\MaxemeSchedule` (`bin/console debug:scheduler` lists it), at shop time (the Settings
timezone; BC has been UTC−7 all year since March 2026, MA-019):

| When (shop time) | Job | Was |
|---|---|---|
| every minute | `import:process` (queued product imports; exits at once when none) | its own line |
| :15 every hour | `app:inventory-recalc` (stock buckets drift) | its own line |
| 05:00 | `app:maxeme:generate-reminders` | its own line (06:00 server) |
| 09:00 | `app:maxeme:send-service-reminders` (marked Sent; nothing leaves the server) | its own line (10:00 server) |

`~/maxeme.crontab`, installed 2026-12-10 (the live crontab had been found empty, nothing had run since 2026-12-09 03:38;
backups `~/crontab.bak-20261210-025446` and `~/crontab.live-bak-20261210-025446`):

```
* * * * * cd $A && mkdir -p var/log && [ ! -f var/maintenance.json ] && flock -n var/cron.lock $P bin/console messenger:consume async scheduler_default --time-limit=3550 --sleep=5 --memory-limit=128M --env=prod >> var/log/messenger.log 2>&1
0 * * * * PATH=/usr/local/cpanel/3rdparty/lib/path-bin:/usr/local/bin:/usr/bin:/bin; cd /home/maxemend/mockup-root && scripts/pull.sh >> /home/maxemend/pull.log 2>&1
```

`flock` keeps it to one worker (the next minute's start exits while one runs); `--time-limit=3550` restarts it
just under hourly; the schedule is stateful (cache), so a restart neither skips nor repeats a job.
Job output goes to `messenger.log`.

Change: edit `~/maxeme.crontab`, then `crontab ~/maxeme.crontab`.

## Not set up

- The mockup's old cache headers (`no-store` for HTML) were in the mockup's web-root `.htaccess`, which is no longer
  the web root.

## Undo

Point the site back at the mockup only: `ln -sfn /home/maxemend/mockup-root/public ~/public_html`.
