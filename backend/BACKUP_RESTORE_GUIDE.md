# MarcoPolo POS — Backup & Restore Guide

The Backup & Restore module protects both the **database** (a real `mysqldump`)
and the **public storage disk** (product images), packaged into a single ZIP.

## What a backup contains

| Scope | Contents |
|-------|----------|
| `database` | `database.sql` — full mysqldump (`--single-transaction --quick --routines --triggers --no-tablespaces`) |
| `files`    | `files.zip` — the whole `storage/app/public` disk (product images) |
| `full`     | Both of the above |

Every archive also carries a `manifest.json` (format + app/PHP version +
per-entry sha256 checksums), so integrity and compatibility can be validated
before a restore. Only the public disk + a DB dump are archived — the `.env`
file and app secrets are **never** included.

Each backup is stored at `storage/app/backups/backup-<type>-<YYYYmmdd_HHMMSS>.zip`
(not web-accessible; served only through the authenticated download route).

## Endpoints (admin-only, bearer token)

| Method | Path | Purpose |
|--------|------|---------|
| GET    | `/api/v1/backups` | History (latest 100) + settings + summary stats. Failed rows carry their `error` message — this doubles as the **error log**. |
| POST   | `/api/v1/backups` | Create a manual backup. Body: `{ "scope": "full" \| "database" \| "files" }` |
| GET    | `/api/v1/backups/{id}/download` | Download the ZIP archive. |
| GET    | `/api/v1/backups/{id}/verify` | Validate integrity (manifest, checksums, safe entries, DB dump) without writing anything. |
| POST   | `/api/v1/backups/upload` | Upload a `.zip` backup (multipart `backup`); it is verified before it is recorded. |
| POST   | `/api/v1/backups/{id}/restore` | Restore. Validates integrity, then **always creates a verified safety backup of the current state first**. |
| DELETE | `/api/v1/backups/{id}` | Delete a backup. |
| PUT    | `/api/v1/backups/settings` | Per-kind schedule settings (see below). |
| POST   | `/api/v1/backups/cleanup` | Apply the retention policy now. |

`PUT /api/v1/backups/settings` body:

```json
{
  "daily_enabled": true,   "daily_retention": 7,
  "weekly_enabled": true,  "weekly_retention": 4,
  "monthly_enabled": true, "monthly_retention": 12,
  "scope": "full"
}
```

The legacy single-select `schedule` key (`none`/`daily`/`weekly`/`monthly`) is
still accepted and mapped onto the matching kind's enabled flag.

## Safety guarantees

- **Restore is never blind.** Integrity is validated first, then a fresh *full*
  backup of the current state is created and verified before anything is
  touched. If the safety backup cannot be created **or does not verify**, the
  restore is **aborted** — data is never destroyed without a verified recovery
  copy.
- **Retention never deletes your only copy.** `cleanup()` prunes an enabled
  schedule's own routine backups beyond its count but **always keeps the single
  most recent successful backup**, and **never touches manual backups**.
- **Path traversal is blocked.** Every archive entry is validated (`..`,
  absolute paths, drive letters) before extraction, so a crafted ZIP can never
  write outside the backup/restore directory.
- **Restore reconnects cleanly.** After re-importing the schema, the app
  purges and reconnects its DB connection so the very next request hits the
  fresh database.
- **Failures are recorded.** A failed backup creates a `backups` row with
  `status=failed` and the error message, so the history is a truthful log.

## Scheduled backups (Asia/Karachi)

The scheduler is wired in `routes/console.php` and runs in the **Asia/Karachi**
timezone. Each cadence fires only when its own kind is enabled:

| Cadence  | Time (Asia/Karachi) | Successful backups retained |
|----------|---------------------|-----------------------------|
| Daily    | 02:00               | 7                           |
| Weekly   | Sunday 03:00        | 4                           |
| Monthly  | 1st of month 04:00  | 12                          |

| Setting | Values | Default |
|---------|--------|---------|
| `backup_daily_enabled`   | `0` / `1` | `0` |
| `backup_daily_retention` | 1–365      | `7` |
| `backup_weekly_enabled`  | `0` / `1`  | `0` |
| `backup_weekly_retention`| 1–52       | `4` |
| `backup_monthly_enabled` | `0` / `1`  | `0` |
| `backup_monthly_retention`| 1–24      | `12` |
| `backup_scope`           | `full` / `database` / `files` | `full` |

Manual and safety backups are **never** pruned. A scheduled backup is verified
the moment it is created; retention cleanup runs daily at 03:30 (Asia/Karachi).

```
php artisan schedule:run   # run every minute from cron / Task Scheduler
```

**Windows (Task Scheduler):** register a task to run the PHP CLI
`artisan schedule:run` every minute:

```
C:\Users\Admin\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.3_...\php.exe
artisan schedule:run
```

You can also trigger a refresh immediately with `php artisan schedule:run`, or
create a manual backup from the UI at any time.

## Requirements

- MySQL CLI tools (`mysqldump.exe`, `mysql.exe`). The service looks for them at
  `C:/Program Files/MySQL/MySQL Server 8.4/bin/` first, then on `PATH`.
- PHP `zip` extension (ZipArchive) — already enabled.
- The DB user needs `SELECT`, `DROP`, `CREATE` privileges on the database
  (`--no-tablespaces` avoids the extra `PROCESS` privilege).

## Restore caveat

Restore **replaces the current database** with the one inside the backup. It is
a destructive (but safety-backed) operation — only run it when you intend to
roll back to that point in time. A valid safety backup is always created first.
