# MarcoPolo POS — Production Deployment Instructions (Namecheap Stellar)

**Status: NOTHING HAS BEEN DEPLOYED.** This runbook ends at Phase 10. Execute it only when you have server access and the real domain. Replace every `YOURDOMAIN.com` / `CPANELUSER` placeholder.

**Safety rules (read first)**
- Never run `migrate:fresh`, `migrate:refresh`, `db:wipe`, or truncate data on production.
- Never upload the local `.env`, `.git/`, `node_modules/`, DB dumps, tests, or dev scratch files — use the packages from `build-release.ps1`.
- Never run `queue:work` / `schedule:work` as persistent processes on shared hosting.
- Never point the API at `localhost` in a production build (the build guard enforces this).

---

## Phase 1 — Host prerequisites (cPanel / SSH)

| Check | Action |
|---|---|
| PHP | MultiPHP Manager → select **PHP 8.2 or 8.3** for the main domain and `api` subdomain **[verify]** |
| Extensions | Select PHP Extensions / MultiPHP INI: `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `dom`, `ctype`, `fileinfo`, `curl`, `bcmath`, `zip` **[verify]** |
| Upload limits | MultiPHP INI Editor: `upload_max_filesize = 10M`, `post_max_size = 12M` |
| MySQL | cPanel → MySQL Databases: create database + user (e.g. `CPANELUSER_marcopolo`), **ALL PRIVILEGES** |
| Subdomain | cPanel → Subdomains: `api.YOURDOMAIN.com` → document root `/home/CPANELUSER/marcopolo/backend/public` **[verify]** |
| SSH | Enable SSH access (cPanel → SSH Access); test `ssh CPANELUSER@YOURDOMAIN.com` **[verify]** |
| SSL | cPanel → SSL/TLS Status → AutoSSL for `YOURDOMAIN.com` **and** `api.YOURDOMAIN.com` **[verify]** |
| PHP CLI | `which php` over SSH (or cPanel → Cron Jobs) — note the absolute path for Phase 8 |

## Phase 2 — Build the packages locally (Windows)

```powershell
cd C:\Projects
powershell -NoProfile -ExecutionPolicy Bypass -File production-prep\scripts\build-release.ps1 `
    -ApiDomain api.YOURDOMAIN.com -AppDomain YOURDOMAIN.com
```

Confirm the output: `production-prep/packages/backend-production.zip` and `frontend-production.zip`, both validated. (If the script reports a forbidden file or a bundle still containing localhost, stop and fix before uploading.)

## Phase 3 — Upload the backend

```bash
# On the server
mkdir -p ~/marcopolo
cd ~/marcopolo
# Upload backend-production.zip via SFTP/SCP to ~/marcopolo/ then:
unzip -q backend-production.zip -d backend
rm backend-production.zip
ls backend   # app bootstrap config database lang public resources routes storage vendor artisan composer.json composer.lock
```

Alternative: cPanel File Manager upload + Extract.

> The package has no `.env`, no `public/storage` symlink, no `tests/`, no docs, no demo data.

## Phase 4 — Create the server `.env`

```bash
cd ~/marcopolo/backend
cp /path/to/production-prep/env/backend.env.production.example .env   # or create via File Manager
nano .env
```

Fill in: `APP_URL=https://api.YOURDOMAIN.com`, `FRONTEND_URL=https://YOURDOMAIN.com`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `ADMIN_EMAIL`, `ADMIN_PASSWORD`, `ADMIN_PHONE`, `CASHIER_EMAIL`, `CASHIER_PASSWORD`, `CASHIER_PHONE`. Keep `APP_ENV=production`, `APP_DEBUG=false`, `FORCE_HTTPS=true`, `REALTIME_ENABLED=false`, `SESSION_SECURE_COOKIE=true`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`.

```bash
php artisan key:generate --force      # writes a fresh APP_KEY into .env (never reuse the dev key)
chmod 600 .env
php artisan about --only=environment   # confirm production + no debug
```

## Phase 5 — Database migrate + first-run seed (BEFORE cache optimization)

```bash
cd ~/marcopolo/backend
php artisan migrate --force
php artisan migrate:status            # all migrations "Ran"

# Idempotent base configuration only. Do NOT run `php artisan db:seed` (DatabaseSeeder)
# and do NOT run any Demo* seeder in production.
php artisan db:seed --class=SettingSeeder        --force
php artisan db:seed --class=PaymentMethodSeeder  --force
php artisan db:seed --class=UserSeeder           --force
php artisan db:seed --class=SuperOwnerSeeder     --force
php artisan db:seed --class=BranchSeeder         --force
php artisan db:seed --class=RegisterSeeder       --force
php artisan db:seed --class=ExpenseCategorySeeder --force
php artisan db:seed --class=BusinessUnitSeeder   --force
# Optional starter catalog (only if you want seeded products):
# php artisan db:seed --class=BusinessCatalogSeeder --force
```

> Seeders read `ADMIN_*`/`CASHIER_*` via `env()`. Run them **before** `php artisan optimize`; after config caching, `env()` is no longer read from `.env` and the weak fallback credentials would be used.

## Phase 6 — Storage symlink + permissions

```bash
cd ~/marcopolo/backend
php artisan storage:link              # public/storage -> storage/app/public
ls -la public/storage                 # symlink present

chmod -R 755 storage bootstrap/cache  # use 775 if PHP runs under a different group [verify]
find storage bootstrap/cache -type f -exec chmod 644 {} \;
chmod 600 .env
```

If symlinks are blocked **[verify]**: fall back to a route serving `storage/app/public`, or copy uploads into `public_html` (not preferred).

## Phase 7 — Upload the frontend

Upload the **contents** of `frontend-production.zip` into `public_html/` (not a `dist/` subfolder):

```bash
cd ~/public_html
# remove the default placeholder files first (index.html etc.) if present
unzip -o -q ~/frontend-production.zip
ls -la   # .htaccess assets/ icon.svg index.html manifest.webmanifest sw.js
chmod -R 755 assets; find . -type f -exec chmod 644 {} \;
```

cPanel → Domains / SSL/TLS Status: enable **Force HTTPS Redirect** for `YOURDOMAIN.com` and `api.YOURDOMAIN.com` once AutoSSL is active.

## Phase 8 — Cache + cron

```bash
cd ~/marcopolo/backend
php artisan optimize                  # config + events + routes + views cache
php artisan route:list --path=api/v1 | head   # sanity check
```

cPanel → Cron Jobs — one entry, every minute (use the PHP path from Phase 1):

```
* * * * * /usr/local/bin/php /home/CPANELUSER/marcopolo/backend/artisan schedule:run >> /dev/null 2>&1
```

To change `.env` later: `php artisan optimize:clear` → edit `.env` → `php artisan optimize`.

## Phase 9 — Post-deploy verification (do all of these)

**API**
- [ ] `curl -i https://api.YOURDOMAIN.com/up` → 200
- [ ] `curl -s https://api.YOURDOMAIN.com/api/v1/settings` → 200 JSON
- [ ] CORS: `curl -i -H "Origin: https://YOURDOMAIN.com" https://api.YOURDOMAIN.com/api/v1/settings` → `Access-Control-Allow-Origin: https://YOURDOMAIN.com`
- [ ] CORS negative: `curl -i -H "Origin: http://localhost:5173" https://api.YOURDOMAIN.com/api/v1/settings` → **no** `Access-Control-Allow-Origin`
- [ ] `https://api.YOURDOMAIN.com/.env` → 404/403 (never served)
- [ ] `https://YOURDOMAIN.com/.env` → 404

**App**
- [ ] `https://YOURDOMAIN.com` loads; deep link `/admin/settings` refreshes correctly (SPA `.htaccess`)
- [ ] Browser devtools: bundle requests go to `https://api.YOURDOMAIN.com/api/v1`; **no** `127.0.0.1` / `ws://` requests; no mixed-content warnings
- [ ] Login as the super owner → token issued; business type shows
- [ ] Login as cashier → POS loads products; create a sale → distinct invoice number; second sale → no collision
- [ ] Upload a product image → loads from `https://api.YOURDOMAIN.com/storage/products/...`
- [ ] Prescription attachment download (private disk) works when authenticated
- [ ] Service worker registers; `sw.js` served with `Cache-Control: no-cache`
- [ ] HTTPS padlock on both domains; HTTP redirects to HTTPS

**Operations**
- [ ] `php artisan migrate:status` → all "Ran"
- [ ] Manual backup from admin UI → file appears in `storage/app/backups/` (if DB dump fails, set `MYSQL_BIN_DIR=/usr/bin` in `.env`, `php artisan optimize:clear && php artisan optimize`, retry)
- [ ] `storage/logs/laravel-*.log` created on first error; `APP_DEBUG=false` returns JSON errors
- [ ] Cron ran at least once (`storage/logs` or cPanel cron mail)

## Phase 10 — Rollback + handoff (STOP here)

- **Before any change:** take a cPanel full account backup (Files + MySQL).
- **Migration rollback:** `php artisan migrate:rollback --step=1` (only for the last additive migration), then fix and re-run `migrate`.
- **Frontend rollback:** keep the previous `dist` zip; re-upload to `public_html/`. Bump `VERSION` in `pos-dashboard/public/sw.js` and rebuild for the next release so clients drop the old cached shell.
- **Code rollback:** re-upload the previous `backend-production.zip` (never overwrite `storage/` or `.env`).
- **DB restore:** use the app's Restore flow (super owner) or cPanel MySQL import from a verified backup.

**STOP after Phase 10.** No further deployment action has been taken from this machine: nothing was uploaded, no live database was touched, no server credentials were used.
