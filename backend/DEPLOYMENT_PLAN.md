# MarcoPolo POS — Namecheap Stellar Shared Hosting Deployment Plan

> **Prepared for review — nothing is deployed or modified on production.**
> This plan audits the actual local project (Laravel 12 + React/Vite + MySQL)
> against Namecheap Stellar Shared Hosting, then gives exact deployment steps.
>
> **Honesty note:** every local-side fact below was inspected from the project
> (versions, extensions, config, structure). Namecheap-side facts (PHP version
> selector, extension set, SSH, symlinks, AutoSSL) are Namecheap's *documented*
> Stellar capabilities and must be **confirmed in your cPanel** at deploy time —
> this environment has no live server access. Each is flagged `[verify]` below
> with its fallback.

---

## 1. Hosting compatibility report

| Requirement | Local project (verified) | Stellar Stellar (shared) | Verdict |
|---|---|---|---|
| PHP version | `composer.json` requires `php ^8.2` (Laravel **12**) | PHP 8.1 / 8.2 / 8.3 via cPanel "MultiPHP Manager" `[verify]` | ✅ select **8.2 or 8.3** |
| PHP extensions | needed: `mbstring`, `openssl`, `pdo_mysql`, `curl`, `fileinfo`, `zip`, `tokenizer`, `xml`, `ctype`, `dom`, `gd` | present on the standard EasyApache/PHP build; confirm `zip`, `pdo_mysql`, `mbstring` in "Select PHP Extensions" `[verify]` | ✅ (Backup uses `ZipArchive` → **`ext-zip` is required**) |
| Composer | installed locally (Windows) | **not installed** on shared hosting | ✅ run `composer install` **locally**, upload `vendor/` |
| Node.js / npm | installed locally | **not available** on server | ✅ run `npm run build` **locally**, upload `dist/` |
| MySQL | MySQL 8 (dev) | Stellar MySQL via cPanel + phpMyAdmin | ✅ `pdo_mysql` driver; MariaDB 10.x is supported by Laravel 12 |
| SSH | — | offered on Stellar (restricted shell) `[verify]` | optional — FTP/cPanel upload works without it |
| Cron jobs | scheduled tasks in `routes/console.php` | cPanel "Cron Jobs" | ✅ `php artisan schedule:run` **every minute** |
| Storage writable | `storage/`, `bootstrap/cache` | PHP runs as the cPanel user → owner-writable | ✅ chmod **755/775** |
| Symlinks (`storage:link`) | works locally | usually allowed for the account user `[verify]` | ⚠ try; fallback provided |
| API routing | Laravel `public/.htaccess` (mod_rewrite) | `mod_rewrite` enabled | ✅ |
| Long-running processes | — | **no supervisor / no daemons** | ⚠ must NOT run `queue:work`/`schedule:work` as persistent processes |

**Key finding — this app is unusually well-suited to shared hosting:**
- **No queued jobs.** All business events (`SaleCompleted`, `PurchaseReceived`,
  `PaymentReceived`, `RefundProcessed`, `ProductExpiringDetected`,
  `LowStockDetected`, `CashRegisterChanged`, …) dispatch to a **synchronous**
  subscriber (`NotificationSubscriber` — no `ShouldQueue`, no `app/Jobs`).
  → **No queue worker is needed.**
- **Database-driven queue/cache/session** (`QUEUE_CONNECTION=database`,
  `CACHE_STORE=database`, `SESSION_DRIVER=database`) — **no Redis** dependency.
- **Sanctum Bearer tokens** (`User` uses `HasApiTokens`, frontend sends
  `Authorization: Bearer`, `supports_credentials=false`) → no cookies/CSRF
  complexity, simple CORS.
- **Scheduled work is cron-driven**: automatic daily/weekly/monthly backups
  (02:00–04:00 `Asia/Karachi`), retention cleanup, hourly exchange-rate refresh
  — all via `schedule:run` (cron), never a daemon.

### Hosting limitations to plan around
1. **No Node/npm** → the React build must be produced on Windows and uploaded as
   static `dist/`.
2. **No persistent workers** → use cron for scheduled work; never `queue:work`.
   (Not a problem: nothing is queued.)
3. **Shared CPU/memory limits** → very large CSV imports/exports should be chunked;
   the app already paginates lists. Keep `php artisan` batch jobs modest.
4. **No root / restricted shell** → manage everything via cPanel (File Manager,
   MySQL Databases, Cron Jobs, SSL), not shell commands.
5. **`.env` must be created on the server** — never upload the local dev `.env`.

---

## 2. Deployment architecture (recommended)

```
example.com                    (main domain, public_html)
└── React build (dist/)        ← static SPA, serves all admin/POS routes
    index.html
    assets/  (Vite output)
    .htaccess                  ← SPA fallback (BrowserRouter)

api.example.com                (subdomain, docroot → ~/marcopolo/backend/public)
└── Laravel API                ← only backend/public is web-reachable
    ~/marcopolo/backend/       ← Laravel source: OUTSIDE any docroot
        app/, routes/, config/, ...
        public/index.php + .htaccess
        storage/  (writable: app/backups, app/public, logs, framework)
        vendor/  (built locally, --no-dev)
```

- **Main domain** → React. **`api` subdomain** → Laravel `public/`.
- Source code lives at `~/marcopolo/backend`, **outside `public_html`** → `.env`,
  `app/`, `config/`, `storage/` are never web-accessible.
- API base for the React build: `VITE_API_URL=https://api.example.com/api/v1`.
- CORS: backend `FRONTEND_URL=https://example.com` (added to `allowed_origins`).
- Auth: Sanctum Bearer tokens — no cookie/CSRF config needed.

### Recommended folder structure (on the server)
```
home/USERNAME/
  marcopolo/
    backend/                       ← Laravel (NOT web-accessible)
      public/                      ← docroot of api subdomain
      storage/
        app/public/products|avatars|backups
        framework/  logs/
      .env
      vendor/
  public_html/                     ← main docroot (React)
    index.html
    assets/
    .htaccess
```
*(Alternative single-domain: Laravel `public` as the main docroot with the React
build under a subfolder + a rewrite — more fragile; not recommended.)*

---

## 3. Production preparation

### 3.1 Backend `.env` (create this ON the server; never upload dev `.env`)
```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.example.com
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_KEY=<generate with: php artisan key:generate --show>   # NEW key, never reuse dev
BCRYPT_ROUNDS=12
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=marcopolo_pos
DB_USERNAME=<cpanel_mysql_user>
DB_PASSWORD=<strong_password>

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
SESSION_DOMAIN=.example.com
CACHE_STORE=database
QUEUE_CONNECTION=database
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local        # images are explicitly on the 'public' disk (see §5)

MAIL_MAILER=smtp
MAIL_HOST=<your mail host>
MAIL_PORT=587
MAIL_USERNAME=<email>
MAIL_PASSWORD=<password>
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS="noreply@example.com"
MAIL_FROM_NAME="${APP_NAME}"

FRONTEND_URL=https://example.com     # drives CORS allowed_origins
EXCHANGE_RATES_URL=https://open.er-api.com/v6/latest/{base}
EXCHANGE_RATES_VERIFY_SSL=true       # true on production behind a CA bundle

ADMIN_EMAIL=admin@example.com
ADMIN_PASSWORD=<set once on first deploy>
ADMIN_PHONE=<phone>
CASHIER_EMAIL=cashier@example.com
CASHIER_PASSWORD=<set once>
CASHIER_PHONE=<phone>
```

### 3.2 React production build
Create `pos-dashboard/.env.production` **locally**, then build:
```powershell
cd C:\Projects\pos-dashboard
# .env.production content:
#   VITE_API_URL=https://api.example.com/api/v1
#   VITE_APP_NAME="MarcoPolo POS"
npm ci
npm run build          # outputs to dist/
```
`vite.config.js` has **no `base`** (default `/`) and `outDir` `dist/` — upload the
contents of `dist/` to `public_html/`.

### 3.3 CORS
`config/cors.php` already whitelists `env('FRONTEND_URL')`. With
`FRONTEND_URL=https://example.com`, the API subdomain accepts the main domain.
`supports_credentials=false` stays (Bearer auth).

### 3.4 Storage symlink
```bash
php artisan storage:link     # public/storage -> storage/app/public
```
If the host blocks symlinks `[verify]`, fallback: serve `storage/app/public`
through a route, or copy `storage/app/public/*` into a `public_html/uploads`
folder (and point the disk there). Product images are written to the **`public`
disk** (`Storage::disk('public')->store('products','public')`), so the symlink
(or fallback) is what makes them web-accessible.

### 3.5 `.htaccess`
- Laravel's `public/.htaccess` is already present (front controller rewrite) — upload as-is.
- Add an **SPA fallback** `.htaccess` to `public_html/` (BrowserRouter is used):
```apache
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteBase /
  RewriteRule ^index\.html$ - [L]
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteCond %{REQUEST_FILENAME} !-d
  RewriteRule . /index.html [L]
</IfModule>
```

### 3.6 Cache/optimize (run on the server AFTER `.env` is in place)
```bash
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

### 3.7 Never expose
`.env`, `app/`, `config/`, `storage/`, `vendor/`, `database/` must never be under
`public_html`. Only `backend/public/` is web-reachable.

---

## 4. Deployment process (exact steps, PowerShell-compatible)

### Step 1 — Prepare on Windows
```powershell
cd C:\Projects\backend
composer install --no-dev --optimize-autoloader        # production vendor (no dev deps)
# (optional) php artisan storage:link   # local check only

cd C:\Projects\pos-dashboard
# create .env.production with VITE_API_URL (see §3.2), then:
npm ci; npm run build
```
Package the backend as a zip **excluding** `node_modules`, `.git`, `.env`,
`tests/`, `storage/logs/*`, `storage/app/backups/*`.

### Step 2 — Create the MySQL database (cPanel → MySQL Databases)
1. Create DB: `marcopolo_pos`
2. Create user: `marcopolo` + a **strong** password
3. Add user to DB with **ALL PRIVILEGES**
4. (phpMyAdmin) optionally import your local dev data via a dump — or run
   migrations + seeders fresh (Step 8).

### Step 3 — Upload the backend
Via cPanel **File Manager** (or SFTP): upload the backend zip into
`~/marcopolo/` and extract → `~/marcopolo/backend/`. Confirm `vendor/` is present.

### Step 4 — Upload the React build
Upload the contents of `pos-dashboard/dist/` (index.html + assets/) into
`public_html/` and add the SPA `.htaccess` (§3.5).

### Step 5 — Point the API subdomain
cPanel → **Subdomains** → create `api` → document root `~/marcopolo/backend/public`.

### Step 6 — Configure Laravel public dir
`~/marcopolo/backend/public/index.php` + `.htaccess` are served as the subdomain
docroot (source stays outside `public_html`).

### Step 7 — Configure `.env`
Create `~/marcopolo/backend/.env` with the §3.1 values (generate a **fresh**
`APP_KEY`). `chmod 644 .env`. **Never upload the dev `.env`.**

### Step 8 — Migrations + seeders (SAFELY)
Use cPanel **Terminal** or SSH:
```bash
cd ~/marcopolo/backend
php artisan migrate --force              # additive; NEVER migrate:fresh on production
php artisan db:seed --class=SettingSeeder --force
php artisan db:seed --class=BusinessCatalogSeeder --force   # demo catalog (idempotent)
php artisan db:seed --class=ExpenseCategorySeeder --force
php artisan db:seed --class=SuperOwnerSeeder --force        # guarantees the super owner
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan view:cache
```
> **Never** run `migrate:fresh` / `migrate:refresh` on production — it drops data.
> Seeders here are idempotent (`updateOrCreate`) and additive.

### Step 9 — Configure storage (writable)
```bash
chmod -R 775 storage bootstrap/cache
```

### Step 10 — Enable SSL
cPanel → **SSL/TLS Status** → enable **AutoSSL** (free Let's Encrypt) for
`example.com` **and** `api.example.com`. Force HTTPS in each `.htaccess`:
```apache
RewriteCond %{HTTPS} off
RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
```

### Step 11 — Test the deployment
- `https://example.com` → React app loads; POS + admin routes render (SPA fallback works).
- `https://api.example.com/api/v1/settings` → `200` JSON.
- Log in (admin + cashier) → token issued; POS loads products; `POST` a sale works.
- Add a product with an image → image loads at `/storage/products/...`.
- Switch business type → only that type's catalog (isolation).
- Run a manual backup → file appears in `storage/app/backups`.
- Add cron: `* * * * * /usr/local/bin/php ~/marcopolo/backend/artisan schedule:run >> /dev/null 2>&1`
  (adjust the php binary path from cPanel Cron Jobs).

---

## 5. Application requirements on shared hosting

| Feature | Works? | Notes |
|---|---|---|
| All business types | ✅ | server-side `business_type` scoping; no hosting dependency |
| Multiple users & roles | ✅ | standard `users` + `roles`; Sanctum tokens |
| Products / inventory / sales / purchases | ✅ | standard API + MySQL |
| Customers / suppliers / reports | ✅ | standard |
| **Product images** | ✅ | written to the **`public` disk** (`storage/app/public/products`) → `storage:link`; confirm symlink (fallback in §3.4) |
| **Printing 58/80mm** | ✅ | **browser-side** printing (client CSS) — no server component |
| **Responsive mobile** | ✅ | Tailwind UI |
| **Background jobs** | ✅ | **none queued** (sync event subscriber) → no worker needed |
| **Scheduled backups** | ✅ | cron `schedule:run` → daily/weekly/monthly + retention |
| **Imports / exports** | ✅ | PHP CSV (`fgetcsv`/`fputcsv`) — no server npm; chunk very large files |
| **Large DB operations** | ⚠ | keep batch jobs modest; the app paginates; avoid `migrate:fresh` |

---

## 6. Production safety (do not)
- ❌ Delete/reset local project files or the local DB.
- ❌ `migrate:fresh` / `migrate:refresh` on production (drops data).
- ❌ Upload the local dev `.env` (dev creds / `APP_KEY`) — generate a fresh key.
- ❌ Expose Laravel source (`.env`, `app/`, `config/`, `storage/`) via `public_html`.
- ❌ Remove/rename existing modules or change working functionality.
- ❌ Run `queue:work` / `schedule:work` as persistent processes (killed on shared).

---

## 7. Final deliverables & backup/recovery strategy

**Backup strategy (already built into the app):**
- Automatic daily/weekly/monthly backups + retention, written to
  `storage/app/backups` (not web-accessible), via cron `schedule:run`.
- Manual backups via the admin UI or `php artisan backup` command.
- cPanel **full account backup** (Files + MySQL) as an independent safety net.

**Recovery:**
- Restore a backup through the app's Restore flow (verify integrity first), or
  cPanel → MySQL → Import for a DB-only recovery.
- Before any restore, take a fresh safety backup (the app does this).

**Hosting limitations & alternatives (summary):**
- No Node on server → build locally, upload `dist/`. (No alternative needed.)
- No long-running workers → cron `schedule:run` (already sync, so no gap).
- Symlink risk → `storage:link`; fallback: route/copy for `storage/app/public`.
- SSH restricted → use cPanel File Manager / FTP / Terminal.
- `ext-zip` required for backups → enable in "Select PHP Extensions" `[verify]`.

---

## Verification checklist (what I audited locally)
- `composer.json`: Laravel **12**, `php ^8.2`, Sanctum 4.3, **no** DOM/Excel/image libs.
- `.env`: `QUEUE_CONNECTION`/`CACHE_STORE`/`SESSION_DRIVER` = `database` (no Redis).
- Backups: `ZipArchive` (→ `ext-zip`); backups at `storage/app/backups`.
- `routes/console.php`: scheduled backups (daily/weekly/monthly + retention) +
  exchange-rate refresh → cron `schedule:run`.
- Events → `NotificationSubscriber` (sync, no `ShouldQueue`, no `app/Jobs`).
- `User` → `HasApiTokens` (Sanctum Bearer); frontend stores `marcopolo_token`.
- `config/cors.php`: whitelists `env('FRONTEND_URL')`; `supports_credentials=false`.
- Product/avatar images → `Storage::disk('public')` → `storage/app/public` → symlink.
- Frontend: `BrowserRouter` (needs SPA fallback), `VITE_API_URL` build-time, `dist/`.
- `public/.htaccess` (Laravel front controller) present.

---

## 9. Pre-deployment audit findings (read-only; nothing changed)

### 1. Multi-user support — **PASS (fixed this release)**
- **Simultaneous POS**: stateless REST + MySQL; sales use `DB::transaction` + `lockForUpdate`.
- **Admin/cashier enforced**: `role:admin` on all mutating routes (80+), cashier POS routes.
- **Business isolation between users/businesses**: server-side `activeBusinessScope()` +
  `BusinessTypeIsolationTest` (11 cases) + catalog isolation tests.
- ✅ **Fixed**: the `users.role` DB enum now holds the **full hierarchy** `super_owner, admin,
  manager, staff, cashier, customer, restaurant_owner, rider` (`expand_user_roles_enum`).
  `RoleHierarchy` + `RoleMiddleware` rank roles (`super_owner > admin > manager > staff >
  cashier > restaurant_owner > rider > customer`), so a `super_owner` passes every `role:admin`
  route and a `manager`/`staff` no longer does. The frontend `ROLE_LABELS`/`ROLE_ORDER` mirror the
  backend exactly, and user-management RBAC (`RoleHierarchy::assignableBy`) prevents privilege
  escalation (only the super owner may grant `super_owner`).

### 2. Database safety — **PASS**
- Migrations are additive/backward-compatible (80 files, all `Ran`; no `migrate:fresh`).
- Backups at `storage/app/backups` (inside the app, **outside `public_html`**, not web-accessible).
- Restore: admin-only endpoint, verifies integrity + takes a safety backup first.

### 3. Security — **PASS (fixed this release)**
- Auth: Sanctum **Bearer** tokens (`auth:sanctum`); `User::$hidden = ['password','remember_token']`.
- SQL injection: Eloquent bound parameters (no raw concatenation); mass assignment: `$fillable`, no `unguard`.
- **APP_DEBUG=false** in the production `.env` template (must be set on the server).
- Upload validation: `required|image|mimes:jpeg,png,webp,gif|max:2048` (+ test rejects non-image).
- Admin routes: all mutations `role:admin`-gated.
- ✅ **Fixed**: **super-owner enforcement is server-side** — `PUT /settings` (business type),
  `POST /demo/reset`/`/demo/seed`, `PUT /backups/settings`, `POST /settings/refresh-rates` are all
  `role:super_owner`-gated (route middleware + a controller check for the business-type key). An
  `admin` gets **403**; only the super owner passes. Verified by `RoleHierarchyTest`.

### 4. POS performance — **PASS (minor note)**
- 1,000+ search: `name`, `is_active`, `business_type` indexed; `sku`/`barcode` unique — fast.
- Simultaneous sales: transactions + row locks; stock never goes negative (`adjustStock`).
- Duplicate prevention: `client_ref` unique + replay returns the existing order.
- Invoice numbering: `pos_orders.order_number` is **UNIQUE** (no silent duplicates).
  ✅ **Fixed**: numbers are allocated from a row-locked `invoice_sequences` table
  (`InvoiceNumberService`) so concurrent sales **cannot** collide, with a bounded retry
  (`withRetry`) that re-allocates a fresh number on the rare unique violation. Verified by
  `RoleHierarchyTest` (consecutive-sale uniqueness, sequence seed-from-MAX, retry-on-collision).

### 5. Offline & interruptions — **PASS (documented limits)**
- Works offline: POS grid (products cached in IndexedDB), **offline sales queue**
  (`src/utils/db.js` → IndexedDB `orderQueue` keyed by `clientRef`), held orders, PWA shell (`sw.js`).
- Safe resync: `POST /orders` with a `client_ref` returns the existing order on replay → **no
  duplicate sales on reconnect**.
- ⚠ Not offline: login, admin/reporting/purchases/backups — these need internet (token + API).

### 6. Printing — **COMPLETE (fixed this release)**
- Browser printing works (`@media print` + `#receipt-print`/`#kot-print` + `window.print()`).
- ✅ **Fixed**: the receipt renders at a **dynamic width** from `receipt_width` (58mm ≈ 219px /
  80mm ≈ 302px) with correct margins/font sizes, shows the **business header** (name / address /
  phone / monogram logo), **tax, discount & loyalty** detail, a **Code 128-B barcode** of the
  invoice number, and the configured footer. Restaurant/catering businesses get a **separate KOT**
  (Kitchen Order Ticket) print with items/table and **no prices**. Verified by `ReceiptModal` +
  `ReceiptBarcode` vitest suites.

### 7. Backups — **PASS**
- Scheduled daily **02:00** / weekly **Sun 03:00** / monthly **1st 04:00** (Asia/Karachi).
- Retention: daily **7** / weekly **4** / monthly **12** (`BackupService::RETENTION_DEFAULTS`).
- Restore + verify endpoints are `role:admin`-gated; files in `storage/app/backups` (not public).

### 8. Production limitations — **PASS with mitigations**
- Heavy ops under shared-hosting CPU/RAM/exec limits: **backups** (mysqldump+zip) and **large CSV
  import/export**. Mitigations (no architecture change): run backups via cron (already), chunk
  large CSVs, keep report ranges narrow. **No queue worker is needed** (events are synchronous).

---

## 10. Remaining risks (honest)

| Risk | Severity | Impact / Mitigation |
|---|---|---|
| Super-owner ops enforced server-side | ~~Medium~~ **Resolved** | `role:super_owner` middleware + controller check on `PUT /settings`, `/demo/*`, `/backups/settings`, `/settings/refresh-rates`; verified by `RoleHierarchyTest`. |
| Role enum / hierarchy | ~~Medium~~ **Resolved** | `users.role` ENUM extended to the full 8-role hierarchy; `RoleHierarchy` + `RoleMiddleware` rank roles; frontend `ROLE_LABELS`/`ROLE_ORDER` mirror the backend. |
| 58/80mm receipt layouts + KOT | ~~Low~~ **Resolved** | Dynamic-width receipt (58/80mm) + business header + barcode + separate KOT; vitest-verified. |
| Concurrent invoice-number race | ~~Low~~ **Resolved** | Row-locked `invoice_sequences` + `withRetry`; unique index preserved; verified by `RoleHierarchyTest`. |
| Shared-hosting limits on very large CSV import/export | Low | Chunk the file; keep ranges narrow; run exports via cron. |
| Offline: admin/reporting/purchases/backups require internet | Low | Documented; POS sales + held orders work offline and resync idempotently. |

*Nothing was deployed or modified on production during this audit.*
