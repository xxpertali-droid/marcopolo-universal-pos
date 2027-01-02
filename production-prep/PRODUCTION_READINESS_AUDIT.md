# MarcoPolo POS — Production Readiness Audit (Namecheap Stellar shared hosting)

**Date:** 2027-01-01 · **Branch:** `feat/system-reset-backend` · **Target:** Laravel 12 API + React 19/Vite SPA + MySQL, SSH deployment, no Redis, database-backed queue/cache/sessions.

**Scope:** verification of the 17 production-readiness items and preparation of the upload manifest / deployment runbook. **Nothing was uploaded or deployed to any server.** Host-specific facts that cannot be checked from this machine (PHP version selector, extension set, symlink support, `mysqldump` availability, AutoSSL) are marked **[verify at deploy]**.

**Deliverables:**
- `production-prep/UPLOAD_MANIFEST.md` — exact files to upload / exclude, server folder structure
- `production-prep/DEPLOYMENT_INSTRUCTIONS.md` — Phases 1–10 runbook (no live deployment)
- `production-prep/env/backend.env.production.example` — server `.env` template
- `production-prep/env/frontend.env.production.example` — build-time env template
- `production-prep/scripts/build-release.ps1` — builds + validates the two clean packages

---

## 1. Summary — the 17 verification items

| # | Item | Status | Short finding |
|---|------|--------|---------------|
| 1 | Production environment configuration | ⚠ Action at deploy | `.env.example` is dev-oriented (SQLite/local/debug). Production template created. Fresh `APP_KEY` on server. |
| 2 | Laravel production build requirements | ✅ Verified | PHP ^8.2 (local 8.3.37). `config:cache`, `route:cache`, `view:cache` all succeed. Production `vendor/` built with `--no-dev --optimize-autoloader`. |
| 3 | Frontend production build | 🔧 Fixed + ⚠ rebuild needed | Dec-31 `dist/` & zip baked `http://127.0.0.1:8001/api/v1` + `ws://127.0.0.1:6001`. Build guard added; must rebuild with the real domain. |
| 4 | Correct API base URL | 🔧 Fixed | `VITE_API_URL` is build-time. `.env.production` template + build fails on missing/localhost URL. |
| 5 | CORS | 🔧 Fixed + ✅ tested | Production now allows only `FRONTEND_URL`; loopback origins are non-production only. |
| 6 | HTTPS readiness | 🔧 Fixed | `FORCE_HTTPS=true` (config-backed → `URL::forceScheme('https')`), secure cookies, AutoSSL steps documented. |
| 7 | Storage symlink | ⚠ Action at deploy | Run `php artisan storage:link` on server. Never upload the Windows `public/storage` symlink (removed from package). |
| 8 | File permissions | ⚠ Action at deploy | `storage/` + `bootstrap/cache` writable, `.env` 600. Commands in runbook. |
| 9 | Database configuration | ⚠ Action at deploy | MySQL `utf8mb4`, `localhost` host, cPanel-prefixed DB/user. `migrate --force` only; never `migrate:fresh` on production. |
| 10 | Queue configuration | ✅ Verified | `QUEUE_CONNECTION=database`; tables exist; **no queued jobs in the codebase** → no worker needed. |
| 11 | Cron schedule | ✅ Verified + ⚠ set at deploy | 7 scheduled tasks (backups, cleanup, rates, reminders, alerts, closing, recurring). One cron line every minute. |
| 12 | Laravel cache configuration | ✅ Verified | Database cache/session (`cache`, `sessions` tables exist). `php artisan optimize` works. |
| 13 | Error logging | ✅ Verified | `daily` log channel in template, `APP_DEBUG=false`, logs under `storage/logs` (not web-accessible). |
| 14 | Public document root | ✅ Design verified | Main domain → `public_html` (SPA); `api` subdomain → `~/marcopolo/backend/public`. Source outside web root. |
| 15 | Asset paths | ✅ Verified | Vite `base: '/'`, hashed `/assets/*`; SPA `.htaccess` added to `public/` (copied into `dist/`). |
| 16 | Upload paths | ✅ Verified | Public disk `storage/app/public/{products,avatars,cake-orders,hotel-guests}` via `/storage` symlink; private prescriptions in `storage/app/private`; backups in `storage/app/backups`. |
| 17 | Deployment dependencies | ✅ Verified + ⚠ | Build locally (composer + Node not on server). PHP extensions list below. Node realtime server **not runnable** on shared hosting → disabled. |

---

## 2. Detailed findings

### 2.1 Production environment configuration — ⚠ action at deploy
- `backend/.env.example` defaults: `APP_ENV=local`, `APP_DEBUG=true`, `DB_CONNECTION=sqlite`, `LOG_LEVEL=debug`, `REALTIME_ENABLED=true`. None of these are acceptable in production.
- Created `production-prep/env/backend.env.production.example` with production values (MySQL, `APP_ENV=production`, `APP_DEBUG=false`, `LOG_STACK=daily`, `FORCE_HTTPS=true`, `FRONTEND_URL`, `REALTIME_ENABLED=false`, `SESSION_SECURE_COOKIE=true`, seeder credentials).
- `.env.example` updated to document `FORCE_HTTPS`, `FRONTEND_URL`, and the realtime note.
- **Config-cache gotcha:** seeders read `ADMIN_*`/`CASHIER_*` via `env()`. Once `php artisan optimize` (config cache) has run, `.env` is no longer read by application code. **Run seeders before `optimize`**, and re-run `optimize` after any `.env` change.
- Local dev `.env` files are never uploaded (manifest excludes `.env*`).

### 2.2 Laravel production build requirements — ✅ verified
- `composer.json`: `php: ^8.2`; `laravel/framework v12.69.2`.
- `composer check-platform-reqs --no-dev`: `dom`, `fileinfo`, `filter`, `hash`, `iconv`, `json`, `libxml`, `openssl`, `pcre`, `session`, `tokenizer` (mbstring/ctype via polyfills). **App-level runtime requirements:** `pdo_mysql` (database), `ext-bcmath` (`UnitConversionService` uses `bcadd`/`bcdiv`/`bcmul`), `ext-zip` (`BackupService` uses `ZipArchive`), `ext-curl` (outbound HTTP for exchange rates), `ext-fileinfo` (uploads). `gd`/`intl` are **not** used by application code.
- Verified locally: `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` all succeed (closure routes `/` and `/login` serialize fine on Laravel 12).
- No `env()` calls exist outside `config/` in app code, so config caching is safe.
- `vendor/` is built on the build machine with `composer install --no-dev --optimize-autoloader` (composer 2.11.3 available locally; **not** on the server). The package's `bootstrap/cache/packages.php` + `services.php` are generated during that install.

### 2.3 Frontend production build — 🔧 fixed, rebuild required
- **Critical:** the current `pos-dashboard/dist` and the previous `production-prep/packages/frontend-production.zip` were built with the local dev API URL baked in (`http://127.0.0.1:8001/api/v1`) and the realtime fallback `ws://127.0.0.1:6001`. Uploading that build would make every browser call a localhost API.
- Fixes:
  - `pos-dashboard/vite.config.js` — production builds now **fail** if `VITE_API_URL` is missing or points at localhost/127.0.0.1 (verified: build without `.env.production` errors with the localhost message).
  - `pos-dashboard/.env.production` — created with `VITE_API_URL=https://api.YOURDOMAIN.com/api/v1` placeholder and empty `VITE_REALTIME_WS_URL`; replace the domain before building (or let `build-release.ps1` write it).
  - `pos-dashboard/src/api/client.js` — localhost fallback is dev-only (`import.meta.env.DEV`), so production bundles contain no localhost URL.
  - `pos-dashboard/src/api/realtime.js` — an empty `VITE_REALTIME_WS_URL` now **disables** realtime (no localhost fallback / no reconnect loop). Dev keeps `ws://127.0.0.1:6001` in `.env.development`.
  - `pos-dashboard/public/.htaccess` — SPA fallback + cache policy; Vite copies it into `dist/`.
  - `pos-dashboard/public/sw.js` — service worker no longer caches cross-origin API JSON (it would have served stale API data when the API is on `api.example.com`); only cross-origin `/storage/` images are cached. Cache version bumped.
  - `pos-dashboard/public/__vis_test.html` — test artifact is gone from `public/` (was already deleted on disk; no longer copied to `dist/`).
- Verified: `npm run build` succeeds (placeholder domain), bundle contains the configured API URL and **zero** `127.0.0.1`/`localhost` references.

### 2.4 API base URL — 🔧 fixed
- API URL is compiled into the bundle at build time (`VITE_API_URL`). Recommended: `https://api.<yourdomain>/api/v1`.
- Backend-generated image URLs use `asset('storage/...')` → derived from `APP_URL`/request host; with `APP_URL=https://api.<yourdomain>` and `FORCE_HTTPS=true` they are `https://api.<yourdomain>/storage/...` (no mixed content).
- The alternative single-domain layout (SPA + API under one host) is possible but not recommended; the existing deployment plan and this manifest use the `api` subdomain.

### 2.5 CORS — 🔧 fixed + tested
- Old `config/cors.php` allowed `http://localhost:5173`, `http://127.0.0.1:5173` and a regex for **any** localhost port in every environment.
- Now: in production `allowed_origins` = `[FRONTEND_URL]` only (trailing slash stripped) and `allowed_origins_patterns = []`; loopback origins/pattern are only added when `APP_ENV !== production`. `supports_credentials=false` (Sanctum bearer tokens).
- `config/cors.php` reads `APP_ENV` via `env()` because config files load before the container's `env` binding exists.
- Tested by `tests/Feature/ProductionConfigTest.php` (4 passed): production excludes localhost; non-production keeps dev origins.
- Deploy action: set `FRONTEND_URL=https://<yourdomain>`.

### 2.6 HTTPS readiness — 🔧 fixed
- New `FORCE_HTTPS` flag in `config/app.php` (`force_https`) → `AppServiceProvider::boot()` calls `URL::forceScheme('https')` when true. Config-backed, so it survives `config:cache`.
- Template sets `SESSION_SECURE_COOKIE=true` (sessions are DB-backed but the cookie should still be secure-only).
- AutoSSL (Let's Encrypt) must be active for both the main domain and `api.` subdomain before enforcing HTTPS; use cPanel's Force HTTPS Redirect. Frontend `public/.htaccess` intentionally does **not** force HTTPS so the first upload works before SSL is issued.
- External resources (Google Fonts) are https; service worker caches only same-origin assets + `/storage/` images.

### 2.7 Storage symlink — ⚠ action at deploy
- `config/filesystems.php`: `public` disk root `storage/app/public`, URL `APP_URL/storage`; `links` maps `public/storage → storage/app/public`.
- The local `backend/public/storage` is a **Windows absolute symlink**; the manifest/package **excludes** it (and the old package wrongly contained its target files).
- On the server: `cd ~/marcopolo/backend && php artisan storage:link`. If the host blocks symlinks **[verify]**: fallback is a route serving `storage/app/public` or copying uploads under `public_html` (not preferred).

### 2.8 File permissions — ⚠ action at deploy
- Directories `storage/` and `bootstrap/cache/` must be writable by the cPanel user; `.env` must not be world-readable.
- Commands: `chmod -R 755 storage bootstrap/cache` (or `775` if the host runs PHP under a different group), `chmod 600 .env`, files under `public_html` 644 / dirs 755.

### 2.9 Database configuration — ⚠ action at deploy
- `DB_CONNECTION=mysql`, `DB_HOST=localhost` (cPanel MySQL on the same host), `DB_PORT=3306`, `DB_DATABASE`/`DB_USERNAME` prefixed with the cPanel user, `utf8mb4` / `utf8mb4_unicode_ci`, `strict=true` (Laravel defaults in `config/database.php`).
- 188 migrations exist. Run `php artisan migrate --force` (additive). **Never** `migrate:fresh` / `migrate:refresh` / `db:wipe` on production.
- Infrastructure tables created by migrations: `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `personal_access_tokens` (verified present in the test schema).
- Seeders use `env()` → run seeding **before** `php artisan optimize`.

### 2.10 Queue configuration — ✅ verified
- `QUEUE_CONNECTION=database`; `jobs`/`failed_jobs`/`job_batches` tables exist.
- Codebase scan: no `ShouldQueue`, no `app/Jobs`, no `dispatch()` of queued jobs — business events dispatch to a **synchronous** subscriber. **No queue worker is required.**
- If queued jobs are ever added on shared hosting, use cron `queue:work --stop-when-empty` every minute (never a persistent daemon).

### 2.11 Cron schedule — ✅ verified + ⚠ set at deploy
`routes/console.php` registers (all idempotent):
| Task | Schedule |
|---|---|
| Scheduled backup (daily / weekly / monthly) | 02:00 daily, Sun 03:00, 1st 04:00 `Asia/Karachi` |
| Backup retention cleanup | daily 03:30 `Asia/Karachi` |
| `currency:refresh` | hourly |
| `reminders:overdue` | hourly |
| `alerts:vertical` | daily 08:00 `Asia/Karachi` |
| `closing:daily` | daily 22:00 `Asia/Karachi` |
| `recurring:run` | hourly |

One cPanel cron line every minute (use the PHP path shown in cPanel → Cron Jobs):
`* * * * * /usr/local/bin/php /home/CPANELUSER/marcopolo/backend/artisan schedule:run >> /dev/null 2>&1`

### 2.12 Laravel cache configuration — ✅ verified
- `CACHE_STORE=database` (cache table), `SESSION_DRIVER=database` (sessions table), no Redis/Memcached required.
- `php artisan optimize` caches config + events + routes + views (all three cache commands tested individually and succeed). After any `.env`/route/config change: `php artisan optimize:clear && php artisan optimize`.
- `bootstrap/cache` must be writable.

### 2.13 Error logging — ✅ verified
- Template: `LOG_CHANNEL=stack`, `LOG_STACK=daily`, `LOG_DAILY_DAYS=14`, `LOG_LEVEL=warning`, `APP_DEBUG=false`, `LOG_DEPRECATIONS_CHANNEL=null`.
- Logs go to `storage/logs/laravel-YYYY-MM-DD.log` — outside the web root; the package ships an empty `storage/logs` (no local logs).
- API errors are rendered as JSON (`bootstrap/app.php`), so `APP_DEBUG=false` returns clean JSON errors.
- The realtime publisher uses `report()` on failure — with `REALTIME_ENABLED=false` it never runs.

### 2.14 Public document root — ✅ design verified
```
/home/CPANELUSER/
├── marcopolo/backend/        ← Laravel source (NOT web-accessible)
│   ├── .env                  ← created on server only
│   ├── public/               ← docroot of api.YOURDOMAIN.com
│   └── storage/ vendor/ ...
└── public_html/              ← docroot of YOURDOMAIN.com (contents of dist/)
    ├── index.html
    ├── assets/
    ├── .htaccess
    ├── sw.js  manifest.webmanifest  icon.svg
```
- `backend/public/.htaccess` (front controller + Authorization header) ships in the package.
- The old staging folders `production-prep/backend/` and `production-prep/frontend/` are stale snapshots (Dec 5–6) — **do not upload them**.

### 2.15 Asset paths — ✅ verified
- Vite default `base: '/'`; `index.html` references `/assets/<hash>.js|css`, `/icon.svg`, `/manifest.webmanifest`, `/sw.js`. Upload the **contents of `dist/`** to `public_html/` (not `dist/` itself).
- `public/.htaccess` gives SPA fallback (`/index.html`) for client routes and long-cache headers for hashed assets, `no-cache` for `index.html`, `sw.js`, `manifest.webmanifest`.

### 2.16 Upload paths — ✅ verified
| Upload | Disk | Path | Served via |
|---|---|---|---|
| Product image (≤2 MB, jpeg/png/webp/gif) | `public` | `storage/app/public/products/` | `https://api.DOMAIN/storage/products/...` (symlink) |
| User avatar | `public` | `storage/app/public/avatars/` | `/storage/avatars/...` |
| Cake order reference photo | `public` | `storage/app/public/cake-orders/` | `/storage/cake-orders/...` |
| Hotel guest ID image | `public` | `storage/app/public/hotel-guests/` | `/storage/hotel-guests/...` |
| Prescription attachment (private) | `local` | `storage/app/private/prescriptions/{id}/` | authenticated API download only |
| Backups | — | `storage/app/backups/` | admin API only (never public) |

- Recommend `upload_max_filesize=10M`, `post_max_size=12M` in cPanel MultiPHP INI Editor (product image validation caps at 2048 KB).
- `storage/app/public` is shipped empty — demo images are **not** uploaded.

### 2.17 Deployment dependencies — ✅ verified + ⚠ host checks
- **Build machine (Windows):** PHP 8.3 + composer (phar) + Node 26/npm 11. Neither composer nor Node is required on the server.
- **Server:** PHP 8.2 or 8.3 (cPanel MultiPHP Manager) with `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`/`dom`, `ctype`, `fileinfo`, `curl`, `bcmath`, `zip`; MySQL database + user; SSH/SFTP; AutoSSL; cron.
- **No Redis, no Node fan-out server.** The realtime WebSocket server (`backend/server/realtime-server.mjs`, port 6001) cannot run as a persistent process on shared hosting → `REALTIME_ENABLED=false` on the server and `VITE_REALTIME_WS_URL` empty in the build. Config changes arrive on the next page load / `GET /settings`.
- **Backups:** `BackupService` shells out to `mysqldump`/`mysql` via `proc_open` (array command). New optional `MYSQL_BIN_DIR` (config `backup.mysql_bin_dir`) lets you point at `/usr/bin` if PHP's PATH lacks them. **[verify at deploy]** by running a manual backup; if `proc_open` is disabled by the host, database backups will fail (file backups still work) — fall back to cPanel backups.
- **PWA:** after each deploy that changes assets, bump `VERSION` in `pos-dashboard/public/sw.js` and rebuild so clients refresh their cached shell.

---

## 3. Changes made in this pass

| File | Change |
|---|---|
| `pos-dashboard/vite.config.js` | Production build guard: requires `VITE_API_URL`, rejects localhost URLs |
| `pos-dashboard/src/api/realtime.js` | Empty/absent `VITE_REALTIME_WS_URL` disables realtime (no localhost fallback) |
| `pos-dashboard/src/api/client.js` | Localhost API fallback is dev-only |
| `pos-dashboard/public/sw.js` | Never cache cross-origin API responses; only same-origin + `/storage/` images; cache version bumped |
| `pos-dashboard/public/.htaccess` | New: SPA fallback + cache headers |
| `pos-dashboard/.env.production` | New (gitignored): placeholder production API URL, realtime disabled |
| `pos-dashboard/.env.example` | New: documented build/dev env template |
| `pos-dashboard/.env.development` | Added dev realtime URL `ws://127.0.0.1:6001` |
| `pos-dashboard/src/test/realtime.test.js` | Tests for "no endpoint → offline, no socket" + URL assertion |
| `backend/config/cors.php` | Production allowlist = `FRONTEND_URL` only; loopback only outside production |
| `backend/config/app.php` | New `force_https` config flag |
| `backend/app/Providers/AppServiceProvider.php` | `URL::forceScheme('https')` when `force_https` is on |
| `backend/config/backup.php` | New: optional `MYSQL_BIN_DIR` override |
| `backend/app/Services/BackupService.php` | `bin()` honours `backup.mysql_bin_dir` |
| `backend/.env.example` | Documents `FORCE_HTTPS`, `FRONTEND_URL`, realtime note |
| `backend/tests/Feature/ProductionConfigTest.php` | New: 4 tests for production CORS / force_https / backup config |

## 4. Verification run (this pass)

- Backend: `ProductionConfigTest` **4 passed (8 assertions)**; `RealtimeConfigTest` **7 passed (14 assertions)** (first test took 298 s waiting on a DB lock held by a concurrent session).
- Backend: `BackupTest` **16 failed / 8 passed** on the first attempt — **not attributable to production-prep changes**. Every failure was interference from another session's concurrent `php artisan test` on the shared `karachi_food_test` database: `Unknown table 'karachi_food_test.account_transactions,…'`, `Table 'users' already exists`, `Table 'karachi_food_test.migrations' doesn't exist` (parallel `RefreshDatabase` schema churn), plus `ZipArchive::close(): Renaming temporary file failed: Permission denied` / `No such file or directory` (concurrent cleanup of `storage/`). The only `BackupService` change in this pass is `bin()` mysql-binary resolution (`MYSQL_BIN_DIR`), which none of the failing paths exercise. An isolated re-run is queued for when the shared DB is free (result in the final report).
- Frontend: `npx vitest run` **405 passed (67 files)**; `npm run build` succeeds with the placeholder domain; build without `.env.production` fails with the localhost guard (as intended).
- Packaging dry-run with `api.example.invalid`: both zips validated by `build-release.ps1` (no forbidden entries, Linux-safe forward-slash entries, bundle contains the API domain and no localhost).
- `php artisan config:cache` / `route:cache` / `view:cache` verified locally (then cleared).

## 5. Open items that need the live server (not possible from here)

1. Confirm PHP 8.2/8.3 + required extensions in cPanel **[verify]**.
2. Confirm `storage:link` symlinks work **[verify]**.
3. Confirm `mysqldump`/`mysql` are callable via `proc_open` for DB backups **[verify]**.
4. Issue AutoSSL for the main domain + `api` subdomain, then enable Force HTTPS **[verify]**.
5. Real-domain frontend build + upload + smoke test (Phases 2–9 of the runbook).
