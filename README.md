# Wholesale E-commerce Platform

A comprehensive wholesale e-commerce application built with Symfony 7.4, featuring a robust admin dashboard for managing products, companies, pricing, and orders.

## Features

- **Admin Dashboard**: Centralized control center for wholesale operations.
- **Product Management**: 
    - Detailed product grid with core, pricing, and inventory management.
    - Drag-and-drop image upload with real-time preview.
    - Category hierarchy support.
- **Company Management**:
    - Manage wholesale companies with custom price lists and private SKU access.
    - Address book and user management per company.
- **Pricing Engine**:
    - Multi-tier pricing lists.
    - Default and promotional pricing support.
- **Order Management**:
    - Comprehensive order list with status tracking (Pending, Processing, Paid, etc.).
    - Manual order creation and management.
- **User Management**:
    - Role-based access control (Superadmin, Admin, Plant Staff, User).
    - Email invitation system for new users.
- **Configuration**:
    - System settings (Base currency, etc.).
    - Database-driven email templates.
    - Inventory locations management.

## Tech Stack

- **Backend**: Symfony 7.4 (PHP 8.2+)
- **Database**: SQLite (default dev) or MySQL / MariaDB (via Doctrine ORM)
- **Frontend**: Vanilla JS (ES6+), CSS3 (Custom Design System), Twig Templating
- **Mailing**: Symfony Mailer

## Installation and updates: one command, one click

Deploying and updating are the same single script, `bin/rbx-install.sh`. It installs a fresh server, updates an existing one to the
latest commit on `main` (or `master` when there is no `main`), and undoes an update, always over a **read-only SSH deploy key**. It
needs only `bash`, `curl`, `git`, `unzip`, PHP 8.3 or newer (with `pdo_sqlite`) and Composer. If Composer is missing it installs one for
your user into `~/.local/bin` (checksum-verified, no root needed). The database is the SQLite file under `var/`.

### 1. Make the deploy key (once)

The key is stored at `<app>/var/.deploy_key` (mode 600, never in git). Two ways to make it:

- **On the admin page** (after the first install): open `/admin/system/update`, click **Generate Key**, and copy the public key shown.
  It is made in PHP, with no process; the private key is never displayed. Generating again replaces the key and asks you to confirm.
- **Before the first install** (nothing is running yet): on the server run
  `ssh-keygen -t ed25519 -N '' -C maxemeauto-deploy -f ~/maxeme_deploy_key` and copy `~/maxeme_deploy_key.pub`.

Then add the **public** key in GitHub: repository **axcelmediacorp/maxemeauto-symfony** -> **Settings** -> **Deploy keys** -> **Add deploy
key**, paste it, and leave **Allow write access** unticked (read-only).

### 2. Install (one command)

Put `bin/rbx-install.sh` on the server (copy it, or fetch it once with the key) and run it:

```bash
bash rbx-install.sh install --dir ~/maxemeauto --domain shop.example.com --deploy-key ~/maxeme_deploy_key
```

Fetch-and-run from nothing, in one paste (the GitHub host key is pinned, nothing is trusted on first use):

```bash
K=~/maxeme_deploy_key; H=$(mktemp); echo 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl' > "$H"
GIT_SSH_COMMAND="ssh -i $K -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$H" git clone --depth 1 git@github.com:axcelmediacorp/maxemeauto-symfony.git ~/maxeme-bootstrap \
  && bash ~/maxeme-bootstrap/bin/rbx-install.sh install --dir ~/maxemeauto --deploy-key "$K"; rm -rf ~/maxeme-bootstrap "$H"
```

It asks for the install folder and the public domain (and the admin domain, default `admin.<domain>`), writes `.env.local`
(`APP_ENV=prod`, a generated `APP_SECRET`, `ADMIN_HOST`, `CUSTOMER_HOST`, `DEFAULT_URI`, `MAILER_FROM`), migrates the database, runs
`app:verify-prod-env`, offers the cron line for the background worker, and offers to create the first **Tech Support** admin (it asks
for a password; Tech Support is the highest role). With no terminal it never prompts: it takes the defaults, so pass `--domain`.
An existing folder (the one your host made, with its own owner and mode) is used as it is; only an empty folder, or one holding just
folders, dot-files and `php.ini`, is accepted.

Afterwards, by hand: point the document root of both domains at `<app>/public`, enable HTTPS, and put a real `MAILER_DSN` in `.env.local`
(then delete `.env.local.php`, the compiled copy of it, which every update writes again).

### 3. Update (one command, or one click)

```bash
bash ~/maxemeauto/bin/rbx-install.sh update --dir ~/maxemeauto      # or just: bash bin/rbx-install.sh   (from inside the folder: --dir .)
```

Or open **System -> System Update** (`/admin/system/update`, Tech Support only) and click **Update Now**. **Check Update** only asks GitHub
whether there is a newer commit. The page shows the installed version and commit, the date and time of the last update (in the shop's
timezone), the status and the log of the run, which it follows while it runs.

What an update does: compares the installed commit with the latest and stops if they match; refuses if the checkout has local changes
(it lists them); fetches the new code into a fresh `temp-<random>` folder next to the app, **starting from a copy of the current
`vendor/`** so Composer downloads almost nothing, then `composer install --no-dev --optimize-autoloader`; **rehearses the new release on a copy of the database while the site
stays live**; and only if that passes switches maintenance mode on, stops the background worker, backs up the database (to
`var/backups/`, mode 700) and swaps the code in. If a migration or health check fails after the swap, it rolls itself back (code and
database) and lifts maintenance. It then clears and warms the Symfony cache, and the cron line restarts the worker.

**The app folder itself is never renamed, moved, deleted or recreated** (a new folder would lose its group and mode on our servers). The
swap moves the folder's *contents*: the folder, and `public/` inside it, keep their identity, so the web server keeps working.
Everything per-server stays put: `var/` (database, backups, deploy key, logs), `.env.local*`, `public/uploads/`, `config/secrets/prod`,
and the hosting panel's `php.ini`, `.user.ini`, `.htaccess`, `cgi-bin` and `.well-known`. A run killed in the middle is recovered by the
next run (a marker in `var/backups/.swap`).

### 4. Roll back

The previous code is kept in `<app>.previous`. Undo an update, code and database, with:

```bash
bash ~/maxemeauto/bin/rbx-install.sh rollback --dir ~/maxemeauto
```

(or the **Roll back** button on the System Update page, shown while `<app>.previous` exists). Data saved since the update is lost: the
database returns to its pre-update backup.

### Options

| Option | What it does |
| --- | --- |
| `--php PATH` | Pin the PHP binary (cPanel's default `php` is often too old: use e.g. `/opt/cpanel/ea-php83/root/usr/bin/php`). Recorded as `RBX_PHP` in `.env.local`; later runs and the cron line reuse it. Re-pin on any update with `--php`. cPanel `ea-php83` and newer are found automatically. Minimum is PHP 8.3. |
| `--dev` | Install Composer's dev packages too (recorded as `RBX_DEV=1`, so updates keep them). |
| `--force-dirty` | Update even though the checkout has local changes (they are not carried over; they stay in `<app>.previous`). Command line only: the admin page never passes it. |
| `--deploy-key PATH` | The key to use on `install` (copied to `var/.deploy_key`). |
| `--domain`, `--admin-domain` | Public and admin host names (install). |
| `--composer PATH`, `--no-cron` | Use this Composer; do not touch the crontab. |
| `check` instead of `update` | Writes whether a new commit exists to `var/update-check.json`; changes nothing else. |

### Where things are

- **Backups**: `var/backups/pre-<commit>-<time>/` (the database and `.env.local`; the last 3 are kept) and `rollback-<time>/`. `var/backups`
  and every folder in it are mode **700**, so other users on the same server cannot read them. The deploy key is mode 600, and the
  script refuses one that group or others can read.
- **Status and log** of the last run: `var/update-status.json`, `var/update.log`, `var/update-last.json`, `var/update-check.json` (written
  by the script itself).
- **Maintenance mode**: `var/maintenance.json` makes `public/index.php` answer 503 before the app boots; it expires by itself after 30 minutes.
- **Background worker**: the one cron line (`messenger:consume async`, under `flock`, skipped while the maintenance file exists) is
  written by the installer and refreshed by every update; the same line is documented in `config/packages/messenger.yaml`.
- **Launching from the page** is always exactly `exec("<command> >/dev/null 2>&1 &")`, with the command `bash <app>/bin/rbx-install.sh <mode> --dir <app>`.
  Only the command may be overridden, with `RBX_LAUNCH_COMMAND` (placeholders `{script}`, `{mode}`, `{dir}`; for example `/usr/bin/bash {script} {mode} --dir {dir}`).
  No `proc_open`, no Symfony Process, no `shell_exec`, no `setsid`/`nohup`/`bash -c`, no env assignment in front, no `--non-interactive`;
  `tests/Unit/Deploy/SystemUpdaterTest.php` guards it.

### Tests

`bin/phpunit` (unit and integration), `vendor/bin/codecept run Functional` (the admin page), and the installer end to end against a local
bare git repository (never GitHub): `bash tests/installer/e2e.sh`.

### Local development setup

For a developer machine only (a server uses the installer above).

#### Prerequisites

- PHP 8.2 or higher
- Composer
- SQLite (recommended for quick start) or MySQL / MariaDB
- A web server (Apache/WAMP, Nginx, or Symfony CLI)

#### Steps

1. **Clone the repository**:
   ```bash
   git clone <repository-url>
   cd e-commerce
   ```

2. **Install dependencies**:
   ```bash
   composer install
   ```

   This also points git at the repo's own hooks (`git config core.hooksPath .githooks`), unless you
   have already set `core.hooksPath` yourself — an existing value is never overwritten. The hooks
   are warning-only: after a pull or a branch switch they tell you if the database is behind the
   migration chain. They never run `migrate` and never block anything. To set it up by hand:

   ```bash
   git config core.hooksPath .githooks
   ```

3. **Configure Environment**:
   - Duplicate `.env` to `.env.local`:
     ```bash
     cp .env .env.local
     ```
   - Choose a database in `.env.local`:
     - **SQLite (quick start)**:
       ```env
       DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_%kernel.environment%.db"
       ```
     - **MySQL / MariaDB**:
       ```env
       DATABASE_URL="mysql://db_user:db_password@127.0.0.1:3306/db_name?serverVersion=8.0.32&charset=utf8mb4"
       ```
   - Configure `MAILER_DSN` for email functionality, and `MAILER_FROM` with the address all
     outbound mail should come from — it is set once and applies to every message.
   - Configure domains/hosts if needed:
     - `ADMIN_HOST` (default: `admin.localhost`)
     - `CUSTOMER_HOST` (default: `127.0.0.1`)

4. **Setup Database**:
   ```bash
   # For MySQL/MariaDB only:
   php bin/console doctrine:database:create
   php bin/console doctrine:migrations:migrate
   ```

   > The development database is intentionally **not** in version control — these two commands
   > build it from the migrations. Never commit `var/*.db`: a database file carries real
   > user rows and password hashes, and anyone who clones the repo gets working logins.

5. **Install Assets**:
   ```bash
   php bin/console assets:install public
   ```

6. **Create a Super Admin user**:
   - Create (or update) an admin user. Omit `--password` and the command prompts for it without
     echoing, so the credential stays out of your shell history:
     ```bash
     php bin/console app:create-admin --email='you@example.com'
     ```
   - Use `--update` to reset the password of an account that already exists. In CI or any other
     non-interactive context, pass `--password` explicitly and source it from your secret store —
     never commit it.

   > Choose your own password. This project intentionally ships no default credentials.

7. **Run the Application**:
   - If using Symfony CLI:
     ```bash
     symfony serve
     ```
   - Or configure your local web server (e.g., WAMP) to point to the `public/` directory.
   - Admin area is under `/admin` (host-restricted via `ADMIN_HOST`).

## Maxeme Auto

This installation runs the Maxeme Auto shop admin on top of the core. Shop code lives in
`src/Maxeme/`, templates in `templates/maxeme/`, and its configuration in `config/packages/maxeme.yaml`
(shop name, reset-link window, active modules, sidebar menu).

After migrating a fresh database:

```bash
php bin/console app:maxeme:setup            # shop name, reset window, switch off the B2B modules
php bin/console app:maxeme:import-legacy    # copy data from the legacy app (LEGACY_DATABASE_URL in .env.local)
php bin/console app:maxeme:import-legacy --only=clients,vehicles   # steps: users, clients, vehicles, parts, inventory-history, services, appointments, invoices, invoice-services, invoice-parts, reminders
```

Schedule `php bin/console app:maxeme:generate-reminders` daily (the Reminder page also runs it).
PDFs use dompdf; to print Chinese names put a TrueType CJK font (e.g. Noto Sans TC) at
`var/fonts/NotoSansTC-Regular.ttf` (`maxeme.pdf_font`).

Legacy ids are kept, and the legacy database's double-encoded text (most Chinese names and
notes) is repaired on the way in (`App\Maxeme\Legacy\LegacyText`).

Both are safe to re-run. Imported staff keep their legacy passwords: the first login verifies the
old FOSUserBundle hash and rehashes it. Staff tiers are `App\Maxeme\Security\StaffRole`
(Staff / Admin = `ROLE_MANAGER` / Super admin).

## Preparing this app for E2E testing

The [e2e-structured-b2b](https://github.com/axcelmediacorp/e2e-structured-b2b) suite drives this
app over real HTTP, as several personas, optionally several agents at once. Each agent needs its
**own** database so agents cannot corrupt each other's test data. This app supports that already
— it just needs switching on.

1. **Set `TEST_INSTANCE_KEY` in `.env.local`.** It's blank by default, which leaves the whole
   mechanism **off**:
   ```env
   TEST_INSTANCE_KEY=<a random string, 16+ characters>
   ```
   Generate one with `openssl rand -base64 32` or similar. Dev-only, gated in three separate
   places (`config/services_dev.yaml`, `TestInstanceConnectionFactory`), and refuses to serve a
   request under 16 characters — this is not something that can be accidentally left on in prod.

2. **Provision one SQLite database per agent:**
   ```bash
   php bin/console app:test-instance:provision --instance=sbx1
   ```
   Creates `var/db_sbx1.sqlite`, replays every migration into it, and seeds one admin + one
   customer login. **Refuses outright** if `TEST_INSTANCE_KEY` is unset or too short — it will
   not silently fall back to seeding the shared dev database.

3. **Seed it with a catalogue and orders.** Provisioning alone leaves a bare app with nothing to
   assert against. The e2e repo's `seed_demo.py` takes it the rest of the way — see its own
   README for the exact command.

4. **Clean up when an agent is done:**
   ```bash
   php bin/console app:test-instance:gc --instance=sbx1            # lists, deletes nothing
   php bin/console app:test-instance:gc --instance=sbx1 --force    # actually deletes
   php bin/console app:test-instance:gc --force                    # sweep anything untouched 24h+
   ```

Everything else — generating `personas.json`, running the suite, multiple agents, the coverage
panel — lives in the e2e repo. Start at its README's **"Preparing an app to be tested"** and
**"Running against a sandbox"** sections.

## Directory Structure

- `src/`: PHP source code (Controllers, Entities, Repositories).
- `templates/`: Twig templates (Admin dashboard, Email templates, etc.).
- `public/`: Publicly accessible files (Assets, index.php).
- `migrations/`: Database migration files.
- `config/`: Application configuration.

## Development

- **CSS**: Custom styles are located in `public/assets/css/app.css`.
- **JS**: Frontend logic is in `public/assets/js/app.js`.
- **Images**: Uploaded product images are stored in `public/uploads/products/`.

---
Built with ♥ by the Restobox (Axcel Media).
