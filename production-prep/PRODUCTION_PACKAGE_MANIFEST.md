# MarcoPolo POS — Production Package Manifest (Phase 1)

> Created 2027-01-01 during the production-cleanup Phase 1 audit.
> This file defines the **only** files that belong in a production deployment.
> It supersedes the ad-hoc content of the existing zips in `production-prep/packages/`
> (which are stale and polluted — see §5). Rebuilding the zips is Phase 2.

## 1. Backend package (`backend-production.zip`)

**Source root:** `backend/` (Laravel 12 API). Upload outside `public_html`, e.g. `~/marcopolo/backend`.

### Include

| Path | Notes |
|------|-------|
| `app/` | All application code |
| `bootstrap/` | `app.php`, `providers.php` — **not** `bootstrap/cache/*` |
| `config/` | All config files |
| `database/migrations/` | All migrations |
| `database/seeders/` | Production seeders only: `SettingSeeder`, `PaymentMethodSeeder`, `UserSeeder`, `BranchSeeder`, `RegisterSeeder`, `CategorySeeder`, `ProductSeeder`, `InventorySeeder`, `CustomerGroupSeeder`, `SupplierGroupSeeder`, `ExpenseCategorySeeder`, `PosOrderSeeder`, `BusinessUnitSeeder`, `SuperOwnerSeeder`, `BusinessCatalogSeeder`, `DatabaseSeeder`, plus `database/seeders/data/business_catalog.php` (used by `BusinessCatalogSeeder`) |
| `lang/` | Validation messages (en / ur) |
| `public/` | `index.php`, `.htaccess`, `robots.txt`, `favicon.ico`. **No** `storage` symlink, **no** `hot`, **no** `build`, **no** `__vis_test` |
| `resources/` | `views/welcome.blade.php` (root route `/`) — `css/`, `js/` are unused dev scaffolding and may be omitted |
| `routes/` | `api.php`, `web.php`, `console.php` |
| `artisan` | Entry point |
| `composer.json`, `composer.lock` | For reference / `composer install` |
| `.env.example` | Template only — real `.env` is created **on the server** |
| `storage/` | Only the `.gitignore` skeleton + writable dirs (`app/public`, `app/private`, `framework/{cache,sessions,testing,views}`, `logs`) — **no** logs, backups, exports, dumps, audit sheets, or tokens |
| `vendor/` | Built on the build machine with `composer install --no-dev --optimize-autoloader` (**not** the dev `vendor/`) |
| `server/` | `realtime-server.mjs`, `package.json`, `package-lock.json` only (run `npm ci --omit=dev` on the server) |

### Exclude (never package)

- `.env`, `.env.testing`, `.env.production`, `.env.*` (except `.env.example`)
- `tests/`, `phpunit.xml`, `.phpunit.result.cache`, `.phpunit.cache/`
- Dev-only vendor packages: `phpunit/`, `fakerphp/`, `mockery/`, `nunomaduro/collision`, `laravel/pail`, `laravel/pint`, `laravel/sail` — removed automatically by `composer install --no-dev`
- All `*.md` development documentation in `backend/` (`DEVELOPMENT_STATUS.md`, `PROJECT_*`, `MODEL_INVENTORY.md`, `DEPLOYMENT_PLAN.md`, `CLAUDE.md`, …) — keep them in the repo, not on the server
- `backend/docs/`
- `backend/scripts/` (demo/image generation tooling, Python + PHP)
- `backend/_backend_routes.txt`, `backend/_routes.json`, `backend/or_escape_check.php`
- `backend/.audit-tmp/`
- `backend/server/node_modules/`, `backend/server/verify-realtime.mjs`, `backend/server/browser-verify-realtime.mjs`
- `backend/package.json`, `backend/vite.config.js` (Laravel Vite scaffolding; API-only app)
- `storage/logs/*`, `storage/backups/*`, `storage/framework/views/*.php`, `storage/framework/cache/*`, `storage/framework/sessions/*`
- `storage/app/audit/`, `storage/app/image_shards/`, `storage/app/*.json`, `storage/app/*.log`, `storage/app/*.sql`, `storage/app/*.txt`, `storage/app/diag_*.php`, `storage/app/fix_business_type.php`
- `storage/api_token.txt`, `storage/login.json`, `storage/backend_routes.txt`, `storage/crossref.py`, `storage/frontend_api_calls.txt`, `storage/vitest.log`
- `database/seeders/Demo/` (demo enrichment seeders: images/avatars/accounts) unless a demo install is explicitly wanted — they require the untracked manifests + `backend/scripts/`
- `database/seeders/data/demo_accounts.json`, `demo_accounts_verified.json` (**plaintext credentials — NEVER upload**)
- `database/seeders/data/demo_avatar_manifest.json`, `demo_data_report.json`, `demo_vertical_verification.json`, `product_image_manifest.json` (demo-only data; `Demo/` seeders excluded above)
- `backend/app/Console/Commands/EnrichDemoData.php` — keep only if `Demo/` seeders are included (it references `DemoEnrichmentSeeder`)
- `public/storage/` symlink and its target contents (`storage/app/public/products/`, `storage/app/public/avatars/`) — see §4

### Vendor handling

`composer` is available on the build machine (`C:\Users\Admin\composer.bat`).
Build the production vendor in a clean copy:

```bash
composer install --no-dev --optimize-autoloader --no-interaction
```

Verify afterwards that `vendor/phpunit`, `vendor/fakerphp`, `vendor/mockery` are absent.

## 2. Frontend package (`frontend-production.zip`)

**Source:** `pos-dashboard/dist/` **only** (production build of `pos-dashboard/src`).

### Include

- `index.html`
- `assets/*.js`, `assets/*.css` (hashed chunks; 96 files currently)
- `icon.svg`
- `manifest.webmanifest`
- `sw.js`

### Exclude

- `__vis_test.html` (test artifact — also removed from `pos-dashboard/public/` and `dist/` in Phase 1)
- `node_modules/`, `src/`, `scripts/`, `package.json`, `package-lock.json`, `vite.config.js`, `.env*`, `*.log`, `*.pdf`, `*.backup*`, `tmpframes/`
- Source maps (the current build emits none; keep it that way — `sourcemap` is not enabled)

No `.env` values are baked in: production API URL is supplied at build time via `VITE_API_URL`.

## 3. Realtime server

- `backend/server/realtime-server.mjs` + `package.json` + `package-lock.json`
- Install with `npm ci --omit=dev` (single dependency: `ws`)
- Exclude `node_modules/` from the package
- `verify-realtime.mjs` / `browser-verify-realtime.mjs` are dev tools — exclude

## 4. Storage & media

- `storage/app/public/products/` (1,338 files, ~74 MB) and `storage/app/public/avatars/` (190 files, ~4 MB)
  are **runtime data**, not source. They are gitignored and must be backed up separately.
- Decision needed before Phase 2: include them in the deployment (so a freshly seeded
  catalog shows images immediately) or regenerate on the server via
  `php artisan demo:enrich --only=images,avatars` (requires `Demo/` seeders + manifests).
- `php artisan storage:link` on the server creates `public/storage`.

## 5. Status of the existing zips (do NOT deploy as-is)

| Zip | Built | Issue |
|-----|-------|-------|
| `production-prep/packages/backend-production.zip` | 2026-12-31 21:58 | **Stale** (source changed after: `AppServiceProvider`, `PharmacyReportController`, `PurchaseController`, `StockAdjustmentController`, `StockCountController`, `WholesaleReturnController`, `UnitConversionService`, `routes/api.php`, `BusinessTypeDemoSeeder`, `config/app.php`, `EnrichDemoData`, `Demo/` seeders, manifests). **Polluted:** dev vendor (phpunit/faker/mockery/collision/pail/pint/sail — 9,308 files / 73.9 MB uncompressed), `storage/api_token.txt`, `storage/login.json`, `_routes.json`, `_backend_routes.txt`, `or_escape_check.php`, `phpunit.xml`, dev docs, `docs/`, `server/verify*.mjs`, `storage/*.json` probe dumps, `storage/vitest.log`, `storage/app/diag_*.php`, `storage/app/catalog_backup_*.sql` |
| `production-prep/packages/frontend-production.zip` | 2026-12-31 23:36 | **Stale** (`BusinessContext.jsx`, `i18n/*`, tests changed after; `dist/` rebuilt 2027-01-01 12:21). Contains `__vis_test.html`. Otherwise correct (dist only, no maps). |

The two stale staging copies `production-prep/backend/` and `production-prep/frontend/`
(Dec 5–6, 6,588 + 6,169 files incl. vendor/node_modules) were removed in Phase 1.

## 6. Never upload (anywhere)

- `.env*` (real env files), `backend/.env.testing`
- `backups/` (SQL dumps), `backend/storage/backups/`
- `deliverables/` (client materials, demo-credentials workbook, QA screenshots, `_build`)
- `branding/`, `docs/`, `restaurant_app/` (legacy scaffold), `litellm*`, `claude-debug.log`
- `KCCI_Corporate_Voters_2026-2028.xlsx` (user document)
- `.git/`, `.claude/`, `.vscode/`, `.windsurf/`, `.github/`
- `node_modules/` (root, frontend, backend/server), dev `vendor/`
- Any `*.log`, `*.sql`, `*.zip` backup, `*.pdf` test render (`pos-dashboard/latin.pdf`, `urdu.pdf`)
- `backend/database/seeders/data/demo_accounts*.json`, `deliverables/MarcoPolo_Demo_Accounts_Verified.xlsx`
