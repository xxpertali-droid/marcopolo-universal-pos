# Backup & Restore Guide

Complete backup and restore of MarcoPolo POS.

## Location

Administration → Management → **Backup & Restore** · route `/admin/backup-restore`.

## Capabilities

- **Scopes** — `full` (database + uploaded files + product images + documents),
  `database` only, `files` only.
- **Manual** backup at any time. Manual backups are **never** auto-deleted.
- **Scheduled** backups with retention:
  - **Daily** at 02:00 — keep latest 7 successful backups.
  - **Weekly** (Sunday) at 03:00 — keep latest 4 successful backups.
  - **Monthly** (1st) at 04:00 — keep latest 12 successful backups.
- **Download** any completed backup as a ZIP.
- **Upload & restore** a previously created ZIP archive (Super Owner only).
- **Full restoration** — database, products, customers, suppliers, inventory,
  transactions, settings, uploaded files, business configuration. The system
  returns to the backup's original state.
- **Backup history** with status (completed / failed) and size.
- **Integrity verification** — re-opens the archive and confirms the manifest,
  checksums and DB dump before a restore is allowed.
- **Retention cleanup** (prunes only routine scheduled backups).

## Default schedules

| Frequency | Time        | Keep |
| --------- | ----------- | ---- |
| Daily     | 02:00       | 7    |
| Weekly    | Sun 03:00   | 4    |
| Monthly   | 1st 04:00   | 12   |

Safety backups (created automatically before a restore / reset / business-type
change) have their **own** retention and are **never** deleted automatically
without an explicit administrator policy.

## Restore safety flow (mandatory)

1. Validate the archive.
2. Verify its integrity.
3. Check compatibility.
4. Display backup information.
5. Create a safety backup of the current system.
6. Require explicit confirmation.

Restore is **admin only**. Current data is **never** overwritten without a
verified safety backup. If any step fails the restore is aborted, and the
safety backup provides a recovery mechanism.

## API contract (backend must implement)

```
GET    /backups                    → list + stats + settings
POST   /backups { scope }          → create a backup (full|database|files)
GET    /backups/{id}/download      → download the ZIP
GET    /backups/{id}/verify        → integrity result { verified, checksum_ok, database_ok, files_ok, issues[] }
POST   /backups/{id}/restore       → restore (admin only; safety backup first)
POST   /backups/upload             → multipart { backup: file } — upload & restore a ZIP
DELETE /backups/{id}               → delete a backup (admin only)
PUT    /backups/settings           → { daily_enabled, daily_retention, weekly_enabled, weekly_retention, monthly_enabled, monthly_retention, scope }
POST   /backups/cleanup            → run retention cleanup
```

Scheduled backups require a cron entry running `php artisan schedule:run`
every minute (daily/weekly/monthly tasks).
