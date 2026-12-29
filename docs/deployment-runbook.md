# Operations runbook

What to do when running Dot.Sheets in production at `https://sheets.infodot.co.za`. Production is one cPanel shared
host that also runs the other Dot apps: PHP 8.4, SQLite, the database queue and cache, no Redis, no Node, no
websocket server and no Supervisor. Cron runs `schedule:run` and `queue:work --stop-when-empty` every minute.

How a release is built and shipped is in [deployment-cpanel.md](deployment-cpanel.md). This page covers everything
after that: watching the app, reading its logs, rolling back, backups and the settings that only the owner can change.

Rewritten in EA-7 (2026-11-30). The old page described a Supervisor, Horizon and `git pull` setup that production has
never had; that material is in [archive](archive/).

## 1. Is it working?

| Question | Where to look | Who can read it |
|---|---|---|
| Does PHP answer? | `GET /up` (200) | anyone |
| Can the app do its job? | `GET /ready`: 200 and `"status":"ok"`, or 503 and `"fail"` with the failing check marked `"ok": false` | anyone gets the verdict; the detail (pending migrations, scheduler age, outbox lag) needs `Authorization: Bearer <GUARDIAN_TOKEN>` |
| Are the scheduler and queue worker running? | `GET /up/scheduler` (200 fresh, 503 stale), watched every 15 minutes by `scheduler-watchdog.yml`, which emails the owner when it fails | anyone |
| Error rate, queue backlog, worker | `GET /guardian/health` (`dot-guardian/v1`) | Guardian token only |
| What does the host have in its logs? | Run **Server Logs** (`server-logs.yml`): the last 120 lines of the newest `laravel*.log` | repository admins |

The watchdog fails about half its runs on the host firewall answering GitHub's runners with 403, not on a real outage
(audit O-05). Before acting on a watchdog email, open `/up/scheduler` from a normal browser.

The same firewall sometimes serves GitHub's runners one 200 page of about 12 KB for every path. Before 2026-11-30
that made the deploy's checks unreliable in both directions: the app-folder probe went red on a closed folder, and
the smoke check passed without seeing the site. Now both first request a path that cannot exist. If it answers 200,
the step fails with **UNVERIFIED** and says so; that means "check from outside", not "the site is broken". Check `/`,
`/login` (302 to `/sso/login`), `/up`, `/ready` and the app-folder paths from a normal connection. A real exposure, a
200 whose body differs from that page, is still reported as **EXPOSED**.

## 2. Logs

- Application log: `storage/logs/laravel-YYYY-MM-DD.log`, one file a day, 14 kept (`LOG_STACK=daily`,
  `LOG_DAILY_DAYS`). The deploy switches a host still on the stock `single` log to `daily` and compresses the old
  `laravel.log` aside as `laravel-before-daily-<time>.log.gz` (kept 90 days).
- Cron output: `storage/logs/cron-scheduler.log` and `cron-queue.log`, rewritten every minute.
- No error tracker is connected yet (audit O-06, owner): a spike in 500s is visible only in the log and in the
  Guardian error-rate check.

## 3. Rolling back

Every deploy writes a copy of the app folder (without `vendor/`, `node_modules/`, logs and the build) to
`~/dot-sheet-deploy-<time>.tgz` on the host and keeps the newest three. The deploy log names the copy.

- **The deploy failed before maintenance mode:** nothing changed; the site serves the previous release. Fix the cause
  and run the deploy again.
- **The deploy failed after maintenance mode:** the site is left down on purpose (it does not guess at an automatic
  rollback). Either fix the cause and deploy again, or, over SSH in the app folder (maintenance mode is still on,
  so nothing is writing): `tar xzf ~/dot-sheet-deploy-<time>.tgz`, then
  `composer install --no-dev --optimize-autoloader`, `php artisan route:cache`, `php artisan view:cache` and
  `php artisan up`. Do **not** run `config:cache`; see [deployment-cpanel.md](deployment-cpanel.md).
- **A bad release that deployed cleanly:** revert the merge on `main` through a pull request and deploy again. The
  deploy only ships commits that are on `main` and have passed the CI gate.

Migrations are forward-only in practice: the rollback copy includes the SQLite database file, so restoring it also
restores the data as it was at the start of that deploy. On MariaDB (rehearsed in `mariadb.yml`, not used in
production) the database is not in that copy: the deploy makes `~/dot-sheet-db-<mode>-<time>.sql.gz` as well, reads it
back and stops when it is not whole. Restore it into an empty database: `gunzip -c <copy> | mariadb <database>`. Anything written since is lost; say so before restoring. On MariaDB a change waits at most `DB_LOCK_WAIT` seconds (10) for its turn in a workbook before the person is told the sheet is busy.

## 4. Backups

- Nightly `ops:backup` copies the SQLite file (on MariaDB: a checked `database.sql.gz`) and `storage/app` to `storage/app/backups/<time>/`, keeping
  `BACKUP_RETENTION_DAYS` (14) days. It is **paused** while the ecosystem runs essential-only cron
  (`DOT_CRON_ESSENTIAL_ONLY`, owner order 2026-11-27). Until it resumes, the only copies are the three deploy rollback
  copies above.
- Backups never leave the host and are not encrypted (audit O-02, owner): an off-host destination and a passphrase are
  needed before they protect against losing the host.
- To check a restored copy: point a `restore` connection at it and run
  `php artisan sheet:verify-restore --connection=restore`.

## 5. Dependencies and advisories

- CI fails on any high or critical advisory in `composer.lock` or `package-lock.json`. Lower ones print as warnings.
- An advisory that cannot be fixed yet is accepted by its ID, with the reason, in `composer.json`
  (`config.audit.ignore`), never by switching the gate off.
- `.github/dependabot.yml` opens weekly grouped updates for Composer, npm and GitHub Actions. Dependabot **alerts and
  security updates** are a repository setting the owner turns on (audit O-07).

## 6. Settings only the owner changes

These live in the host `.env` or in GitHub settings, not in this repository. The deploy checks some before it starts
and refuses to continue when they are wrong (APP_URL's host, central sign-in, the mailer); it forces two
(`APP_DEBUG=false`, `APP_ENV=production`).

| Setting | Why | Audit |
|---|---|---|
| Off-host backup destination and passphrase; a restore drill | backups are on the same disk | O-02 |
| Sentry (or similar) DSN | nothing tells a person about a spike in errors | O-06 |
| Allowlist the watchdog at the host firewall | half the watchdog emails are false alarms | O-05 |
| Dependabot alerts and security updates | repository setting | O-07 |
| Delete `.env.bak-secrets`, `.env.before-*` and stray `error_log` files on the host | extra copies of secrets | O-03, O-13 |
| `GUARDIAN_TOKEN` | gates `/guardian/health` and the `/ready` detail; provisioned with `set-guardian-token.yml` | |

## 7. Reporting a vulnerability

`/.well-known/security.txt` names the contact (`privacy@infodot.co.za`) and the ecosystem policy on InfoDot. Its
`Expires` date is in `routes/web.php`; a test fails once it has passed, so move it forward a year before then.
