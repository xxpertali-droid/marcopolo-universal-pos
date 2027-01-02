# MarcoPolo POS — Security Audit & Remediation Report

**Date:** 2027-01-01
**Scope:** full-stack security audit and remediation of MarcoPolo POS (Laravel 12 API + React 19 SPA + Node realtime fan-out).
**Constraint compliance:** no commit or push was performed; no secret values are reproduced in this report; the live POS database (`marcopolo_pos`) was not modified.

> **Status of verification:** backend regression tests and frontend build are recorded in §9. Where a concurrent session was editing the same area, ownership was coordinated and the change is credited.

---

## 1. Method

Eight phases, executed in order:

| Phase | Area |
|---|---|
| 1 | Secrets & repository hygiene |
| 2 | Authentication & session security |
| 3 | Authorization & business/branch data isolation |
| 4 | File uploads & private/public file access |
| 5 | Transport, security headers, CORS, realtime fan-out |
| 6 | Rate limiting & sensitive-data exposure |
| 7 | Dependency vulnerabilities |
| 8 | Verification (tests) & this report |

Checks performed across all 20 requested areas: authentication, authorization, API security, SQL injection, XSS, CSRF, file upload validation, session security, password handling, rate limiting, sensitive information exposure, environment configuration, storage permissions, public file access, CORS, dependency vulnerabilities, debug mode exposure, Laravel security configuration, React frontend security, business/branch data isolation.

---

## 2. Findings summary

| # | Finding | Severity | Status |
|---|---|---|---|
| 1 | Provider API keys and gateway logs committed to git history (`litellm-config*.yaml`, `*.bak`, `litellm*.log`, `litellm-logs/`) | **CRITICAL** | Untracked + ignored now; **key rotation + history purge still required** |
| 2 | Unrelated corporate voter PII workbook (`KCCI_Corporate_Voters_*.xlsx`) committed | **HIGH** | Untracked + ignored now; history purge required |
| 3 | Hotel guest ID images (national ID / passport, sensitive PII) stored on the public disk and served by guessable `asset('storage/...')` URL without auth | **HIGH** | **FIXED** — private disk + short-lived signed URL |
| 4 | Public QR menu returned the catalog without a token; categories unscoped; QR endpoints served whatever vertical was active | **HIGH** | **FIXED** — valid token required, restaurant-only, scoped categories |
| 5 | Wholesale portal login had no per-account brute-force limit (only 60 req/min/IP) and allowed customers from other business types | **MEDIUM** | **FIXED** — 5 attempts / 5 min per IP+identifier, active-business scope |
| 6 | Realtime config channel authorisation accepted any authenticated user, including self-registered `customer`/`rider` | **MEDIUM** | **FIXED** — staff (`cashier`+) only |
| 7 | Realtime fan-out server used a well-known default secret (`change-me-in-prod`), bound to all interfaces, unbounded `/publish` body | **MEDIUM** | **FIXED** — refuses default secret in production, loopback bind by default, 1 MB body cap; backend refuses to publish with default secret in production |
| 8 | Sanctum bearer tokens never expired (`expiration => null`) | **MEDIUM** | **FIXED** — 30-day default (`SANCTUM_EXPIRATION`) |
| 9 | Changing a password did not revoke other sessions' tokens | **MEDIUM** | **FIXED** — all other tokens deleted on `PUT /auth/password` |
| 10 | No rate limit on `POST /auth/register` and `POST /devices/heartbeat` | **MEDIUM** | **FIXED** — `throttle:10,1` / `throttle:60,1` |
| 11 | No baseline security headers on API responses | **LOW** | **FIXED** — global `SecurityHeaders` middleware |
| 12 | Vulnerable Composer packages (91 advisories across 16 packages, incl. `laravel/framework` 12.69.2, `symfony/*`, `guzzlehttp/*`, `egulias/email-validator`) | **HIGH** | **FIXED** — updated; `composer audit` reports no advisories |
| 13 | Vulnerable `ws` 8.23.3 in `backend/server` (2 HIGH advisories) | **HIGH** | **FIXED** — `ws` 8.23.4; `npm audit` clean |
| 14 | Customer sub-resources (`history`, `loyalty`, `statement`, `recordPayment`) lacked active-business scope guard | **MEDIUM** | **FIXED** — `assertCustomerInActiveBusiness` added |
| 15 | Portal token stored in plaintext in DB and passed in URL path; no expiry/rotation UI | **LOW** | **ACCEPTED / documented** (design change required; see §10) |
| 16 | Dev artifacts under `backend/storage/` (`api_token.txt`, `login.json`, `_settings.json`) | **LOW** | Ignored via `.gitignore`; not web-accessible (outside `public/`); **recommend deleting** |
| 17 | `APP_DEBUG=true` in `backend/.env` (dev) and `.env.example` | **INFO** | Dev-only; production template (`production-prep/env/backend.env.production.example`) correctly sets `APP_DEBUG=false`, `APP_ENV=production`, `FORCE_HTTPS=true` |

---

## 3. Phase 1 — Secrets & repository hygiene

### What was done
- `.gitignore` gained a security block covering: `litellm-config*.yaml`, `litellm-config*.yaml.*`, `litellm-config*.bak`, `litellm*.log`, `litellm-logs/`, `claude-debug.log`, `KCCI_Corporate_Voters_*.xlsx`, `backend/storage/api_token.txt`, `backend/storage/login.json`, `backend/storage/_*.json`.
- Untracked (kept on disk) with `git rm --cached`:
  - `litellm-config-migrated-candidate.yaml`, `litellm-config-test-4001.yaml`, `litellm-config.yaml.backup`, `litellm-config.yaml.backup-20261218-003709`, `litellm-config.yaml.backup-20261219-010955`, `litellm-config.yaml.backup-20261229-135427`, `litellm-config.yaml.backup-20261229-142920`, `litellm-config.yaml.backup-20261229-144457`, `litellm-config.yaml.20261230-213618.bak`, `litellm-config.yaml.before-env-migration-20261218-011545.bak`
  - `litellm.log`, `litellm-debug.log`, `litellm-error.log`, `claude-debug.log`, `litellm-logs/*` (8 files)
  - `KCCI_Corporate_Voters_2026-2028.xlsx`

### Still required (cannot be done by editing the working tree)
1. **Rotate every provider key** that ever appeared in those LiteLLM config files / logs. Removing files from the index does not remove them from git history.
2. **Purge history** (e.g. `git filter-repo --path ... --invert-paths` on a mirror clone, then force-push after coordinating all clones) — or treat the repo as compromised and rotate keys regardless.
3. Delete the stray dev token/settings dumps under `backend/storage/` on the dev machine (they are untracked and not web-accessible, but contain live API tokens).

### Verified clean
- `backend/.env`, `backend/.env.testing`, `production-prep/env/*` are not tracked (`.env` is ignored).
- `backend/.env.example` contains no real credentials.
- No `APP_KEY`, DB password, or mail password is committed in tracked config/source files (spot-checked via tracked-file scan; values not printed).
- `.env.testing` sets `DB_DATABASE=karachi_food_test`; `phpunit.xml` also pins `DB_DATABASE=karachi_food_test`, `CACHE_STORE=array`, `SESSION_DRIVER=array`.

---

## 4. Phase 2 — Authentication & session security

### Verified good
- Login uses Sanctum bearer tokens; passwords hashed with bcrypt (`Hash::make` / `Hash::check`).
- Login has a per (IP + login) limiter: 5 failures / 300 s (`AuthController::MAX_LOGIN_ATTEMPTS`), cleared on success, 429 with `retry_after`; failed/successful logins audited.
- Registration always creates role `customer` (rank 0); business routes require `role:cashier` (rank ≥ 3), so self-registered users cannot reach POS/admin endpoints.
- Inactive accounts are rejected by the `active` middleware (403), even with an already-issued token.
- Password change requires the current password; password policy is min 8 + letter + number + confirmation.
- Forgot/reset-password endpoints exist, are throttled (`throttle:6,1`), always answer generically (no user enumeration), and revoke all tokens on reset.
- CSRF: API uses bearer tokens only (`supports_credentials` false, no stateful cookie middleware), so cookie-CSRF does not apply; the SPA stores the token in `localStorage` and clears it on 401.

### Fixed
- **`AuthController::changePassword`** now deletes every token except the current one (`$user->tokens()->when($currentTokenId, ...)->delete()`), so a stolen token on another device dies on password change.
- **`config/sanctum.php`** — `expiration` is now `env('SANCTUM_EXPIRATION', 43200)` (30 days) instead of `null`.
- **`routes/api.php`** — `POST /auth/register` → `throttle:10,1`; `POST /devices/heartbeat` → `throttle:60,1`.

### Recommended (not done — file owned by a concurrent session)
- Revoke all tokens when an **admin resets another user's password** (`UserController::update` / bulk actions). Reported to the RBAC session; belongs to `UserController` which that session owns.

---

## 5. Phase 3 — Authorization & business/branch isolation

### Fixed by this audit
- **`CustomerController`** — `history()`, `loyalty()`, `statement()`, `recordPayment()` now call `assertCustomerInActiveBusiness($customer)` (matching `show/update/destroy`).
- **`QrMenuController`**
  - `menu()` now requires a valid, active, unexpired QR token (`resolveToken(..., required: true)`).
  - `menu()` categories are filtered with `Setting::activeBusinessScope()`.
  - `menu()`, `placeOrder()`, `submitFeedback()` call `assertRestaurantBusiness()` — QR ordering is refused when the active vertical is not `restaurant`.
  - `submitFeedback()` validates that `pos_order_id` belongs to the active business and (for table tokens) to that same table.
- **`WholesalePortalController`**
  - `login()` — 5 attempts / 5 min limiter per IP + identifier (`portal-login:` key), returns 429; customer lookup restricted to `Setting::activeBusinessScope()`.
  - Cross-business product ordering was already blocked by `WholesaleDistributionService::createOrder()` (`belongsToActiveBusiness` on customer and each product).
- **`RealtimeController::authorize`** — returns 403 for non-staff roles (`! $user->isCashier()`).
- **`WastageController`, `DeliveryController`, `BakeryController`, `UserController::update/destroy`, `CashRegisterController::expensesFor`** — gaps were identified and handed to the sessions that own those files (Laravel backend / RBAC); this audit did not edit them to avoid clobbering concurrent work.

### Verified good
- `RoleMiddleware` / `RoleHierarchy` enforce minimum rank; admin routes use `role:admin`, destructive/reset routes use `role:super_owner`.
- Settings `all()` exposes only writable keys; no secrets in snapshots; business-type change restricted to `super_owner`.
- Product import forces active `business_type` and refuses cross-business SKUs.
- Prescription attachments live on the private disk; download route is authenticated and business-scoped.
- `Setting::activeBusinessScope()` is the single enforcement point for business-type scoping (NULL = shared, documented behaviour).

---

## 6. Phase 4 — File uploads & file access

### Fixed
- **`HotelReservationController`**
  - `uploadGuestId()` now stores the ID image on the **`local` (private) disk** under `hotel-guests/`, not the public disk; old files are deleted from both disks.
  - New route `GET /api/v1/hotel-reservations/{hotelReservation}/guest/id/image` (`hotel.guest.id.image`) with `signed` + `throttle:60,1`; `guestIdImage()` streams the file with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`, falling back to the legacy public-disk path for pre-existing rows.
  - `present()` and the upload response return a **15-minute signed URL** instead of a public `asset('storage/...')` URL.
- The frontend `GuestProfileModal` keeps working unchanged because it already consumes `id_image_url` / `data.url`.

### Verified good
- Avatar upload: `image|mimes:jpg,jpeg,png,webp|max:2048`.
- Product image upload: `image|mimes:jpeg,png,webp,gif|max:2048`.
- Product CSV import: `file|mimes:csv,txt|max:5120`.
- Prescription attachment: private disk, `jpg/jpeg/png/webp/pdf`, max 5 MB, authenticated download.
- Backup upload: `.zip` only, verified before restore; backup routes are admin-only.
- `local` disk has `'serve' => true` → Laravel's `storage/{path}` route requires a valid signature; private files are not directly browsable.
- Public disk contains only `avatars/` and `products/` (non-sensitive by design).

### Verified no SQL injection / XSS
- 162 raw-SQL usages reviewed; all static strings except one integer column expression (`HotelRateService.php:37`), safe.
- No `dangerouslySetInnerHTML`, `innerHTML` or `eval` in `pos-dashboard/src`.
- `CustomerReportController` sort column is whitelisted and direction validated.
- Frontend demo credentials in `Login.jsx` render only when `isDev`.

---

## 7. Phase 5 — Transport, headers, CORS, realtime

### Fixed
- **`app/Http/Middleware/SecurityHeaders.php`** (new, registered globally in `bootstrap/app.php`): `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy: camera=(), microphone=(), geolocation=()`; JSON/API responses additionally get `Content-Security-Policy: default-src 'none'; frame-ancestors 'none'`.
- **`backend/server/realtime-server.mjs`**
  - Refuses to start in production (`NODE_ENV=production`) when `REALTIME_WS_SECRET` is unset or still the default; warns in dev.
  - Binds to `REALTIME_HOST` (default `127.0.0.1`) instead of all interfaces. Production package already disables realtime (`REALTIME_ENABLED=false`, empty `VITE_REALTIME_WS_URL`), and the dev frontend connects from the same machine, so this does not break documented deployments. Set `REALTIME_HOST=0.0.0.0` only if browsers connect to port 6001 directly.
  - `/publish` body is capped at 1 MB (413).
- **`app/Services/RealtimeService.php`** — refuses to sign publishes with the default/blank secret in production (reports instead of sending).
- **`backend/.env.example`** — documented `REALTIME_WS_SECRET` requirement and `REALTIME_HOST`, plus `SANCTUM_EXPIRATION`.

### Already handled by a concurrent session (not duplicated)
- `config/cors.php`: production allows only `FRONTEND_URL`; localhost origins/patterns only outside production.
- `config/app.php` + `AppServiceProvider`: `FORCE_HTTPS` → `URL::forceScheme('https')`; `frontend_url` for reset links.
- `ProductionConfigTest` covers those.

---

## 8. Phase 7 — Dependency vulnerabilities

### Backend (Composer)
Before: 91 advisories / 16 packages (prod: `laravel/framework` 12.69.2, `symfony/http-foundation|http-kernel|mime|mailer|routing|error-handler` 7.4.x, `guzzlehttp/guzzle` 7.15.5, `egulias/email-validator` 4.0.4, `guzzlehttp/psr7`, `league/commonmark`, `nesbot/carbon`, `nette/utils`, `vlucas/phpdotenv`; dev: `laravel/pint`, `symfony/yaml`).

Action: targeted `composer update ... --with-dependencies` within the existing constraints. Result: `laravel/framework` 12.78.0, Symfony 7.4.28, Guzzle updated, etc. `composer audit` now reports **No security vulnerability advisories found.**

### Realtime server (npm)
Before: `ws` 8.23.3 (2 HIGH). After: `ws` 8.23.4; `npm audit --omit=dev` → **0 vulnerabilities**.

### Frontend (`pos-dashboard`)
`npm audit`: 0 vulnerabilities (272 dependencies). No frontend dependency changes.

---

## 9. Phase 8 — Verification

### Backend — new security regression suite
`backend/tests/Feature/SecurityAuditTest.php` (11 tests, 54 assertions) — all pass:

- QR menu requires a valid token; QR endpoints refused outside the `restaurant` vertical
- QR feedback rejects an order from another table
- Wholesale portal login rate-limited after 5 failures; other-business customers ignored
- Realtime authorize rejects `customer`, allows `cashier`
- Guest ID image stored on the private disk (absent from public disk), served only via signed URL, unsigned path returns 403
- Password change revokes other tokens while keeping the current session
- Register endpoint throttled (11th request → 429)
- Sanctum token expiry is configured and finite
- Security headers present on API responses

### Backend — related existing suites
`RestaurantCompletionTest | WholesaleFinalisationTest | WholesaleExpansionTest | HotelAuditTest | HotelModuleTest | RealtimeConfigTest | AuthTest | SecurityTest | DeviceHubTest` → **123 passed, 617 assertions** (0 failures).

### Backend — full suite
`php artisan test` → **1241 passed, 1 failed, 21069 assertions**.

- The single failure is `PerformanceBudgetTest > hot endpoints stay within query budgets` — "Checkout query count regressed: 64 vs budget 60". That test file, `OrderController.php` and `PosOrder.php` are uncommitted work from concurrent sessions (not modified by this audit); the regression is not attributable to this audit's changes.
- Earlier runs during the audit showed transient schema errors because concurrent sessions were running full-suite tests and `migrate` against the shared `karachi_food_test` database at the same time; a clean re-run of the affected suites passed.

### Frontend
- `npx vitest run` — 3 of 416 tests timed out under concurrent load (`PasswordReset.test.jsx`, `MedicalBatchesVerification.test.jsx`, `StockCountsPage.test.jsx`). Re-run in isolation: **13/13 pass**. No frontend source was changed by this audit, so these are load-related flakes, not regressions.
- `npm run build` — **succeeded** (built in ~19 s; output in ignored `dist/`).
- `npm audit` — 0 vulnerabilities (272 dependencies); `backend/server` `npm audit --omit=dev` — 0 vulnerabilities; `composer audit` — no advisories.

---

## 10. Residual risks & recommended follow-ups

1. **Rotate leaked provider keys and purge git history** (finding #1/#2) — highest priority; untracking is not sufficient.
2. **Admin password reset should revoke the target user's tokens** — owner: RBAC session (`UserController`).
3. **Wholesale portal tokens**: stored plaintext in `customers.portal_token`, long-lived, carried in the URL path (appears in access logs/referrers). Recommend hashing at rest (like device tokens) + expiry + "regenerate" action; requires a data migration and portal API change, so not done in this pass.
4. **Branch-level scoping** is being implemented by the RBAC session (`ScopesToUserBranch`, `User::scopedBranchId()`); this audit did not duplicate it.
5. **Frontend static hosting headers**: API headers are now set by Laravel; add equivalent headers (`X-Content-Type-Options`, `X-Frame-Options`/CSP `frame-ancestors`, `Referrer-Policy`, HSTS) at the web server / CDN level for the SPA and built assets (e.g. nginx config in deployment docs). Not done here.
6. **Production secrets checklist**: `APP_KEY` (unique per install), `REALTIME_WS_SECRET` (required if realtime enabled), `SANCTUM_EXPIRATION`, `FRONTEND_URL`, `FORCE_HTTPS=true`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`. Production template already sets all except the realtime secret (realtime disabled there).
7. **Dev artifacts**: delete `backend/storage/api_token.txt`, `backend/storage/login.json`, `backend/storage/_settings.json` and similar dumps on developer machines.
8. **Live database note**: a concurrent session ran a reset against the live `marcopolo_pos` database during this audit window (not performed by this audit). Do not rely on the live DB state; re-seed/re-verify when resuming normal work.

---

## 11. Files changed by this audit

**Repository hygiene**
- `.gitignore` (security block)
- `git rm --cached` on 22 secret/log/PII files (files remain on disk)

**Backend — security fixes**
- `backend/app/Http/Controllers/Api/V1/CustomerController.php` — business-scope guards on 4 sub-resource methods
- `backend/app/Http/Controllers/Api/V1/QrMenuController.php` — token gate, restaurant-only, scoped categories, feedback order scoping
- `backend/app/Http/Controllers/Api/V1/WholesalePortalController.php` — portal login limiter + active-business lookup
- `backend/app/Http/Controllers/Api/V1/RealtimeController.php` — staff-only channel authorization
- `backend/app/Http/Controllers/Api/V1/HotelReservationController.php` — private disk + signed URL for guest ID images
- `backend/app/Http/Controllers/Api/V1/AuthController.php` — revoke other tokens on password change
- `backend/app/Http/Middleware/SecurityHeaders.php` (new) + `backend/bootstrap/app.php` (register)
- `backend/app/Services/RealtimeService.php` — refuse default secret in production
- `backend/config/sanctum.php` — 30-day token expiry
- `backend/routes/api.php` — signed guest-ID image route; register + heartbeat throttles
- `backend/server/realtime-server.mjs` — secret guard, loopback bind, publish body cap
- `backend/.env.example` — documented `REALTIME_WS_SECRET`, `REALTIME_HOST`, `SANCTUM_EXPIRATION`
- `backend/composer.lock` / `backend/vendor` — dependency updates
- `backend/server/package.json` / `package-lock.json` / `node_modules` — `ws` 8.23.4
- `backend/tests/Feature/SecurityAuditTest.php` (new)

**No commit or push was performed.**
