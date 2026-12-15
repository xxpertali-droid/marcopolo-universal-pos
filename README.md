# MarcoPolo — Universal POS & Business Management System

![CI](https://github.com/xxpertali-droid/marcopolo-universal-pos/actions/workflows/ci.yml/badge.svg)

A single POS/business platform for Pakistani businesses — retail, restaurant, bakery,
pharmacy, wholesale, hotel, catering, grocery and more — evolving toward international markets.

## Stack

| Layer | Tech |
|---|---|
| **Backend** | Laravel 12 + PHP 8.3 + Sanctum (Bearer tokens) + MySQL |
| **Frontend** | React 19 + Vite + Tailwind + Vitest, i18n (en / roman-ur / ur) |
| **Auth** | Sanctum Bearer tokens, 8-role hierarchy (`super_owner > admin > manager > staff > cashier > restaurant_owner > rider > customer`) |
| **State** | Database-driven queue/cache/session (no Redis); events dispatch synchronously (no queue worker) |
| **CI** | GitHub Actions — backend tests + frontend build/test on every push/PR to `main` |
| **Tests** | Backend **594 passed / 0 failed** (isolated to `karachi_food_test`); frontend **186 passed / 28 files** + `npm run build` green |

## Repository layout

```
backend/            Laravel API (this is the source of truth for backend work)
  CLAUDE.md         Operating manual — read before backend changes
  DEPLOYMENT_PLAN.md  Namecheap Stellar shared-hosting deployment plan
  PROJECT_*.md      Backlog, audit, changelog, test report, model inventory, …
pos-dashboard/      React SPA (POS + admin)
production-prep/    Deployment staging (checklists; build zips are gitignored)
.github/workflows/  CI pipeline (backend tests + frontend build/test)
```

## Prerequisites

- **PHP** 8.2+ (8.3 recommended)
- **Composer** 2.x
- **Node.js** 20+ (22 recommended) + npm
- **MySQL** 8.x running on `127.0.0.1:3306`

## Getting started (local)

```bash
# Backend — dev DB marcopolo_pos; tests on karachi_food_test (never the live POS DB)
cd backend
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --force   # set up dev schema
php artisan serve             # port 8000
php artisan test              # 594 tests, isolated to karachi_food_test

# Frontend
cd ../pos-dashboard
npm ci
npm run dev                   # Vite dev server (port 5173)
npm run test                  # 186 tests (Vitest)
npm run build                 # production build -> dist/
```

## Continuous Integration

`.github/workflows/ci.yml` runs two jobs on every push to `main` and on pull requests:

- **Backend** — PHP 8.3 + MySQL service, `composer install`, migrations, `php artisan test`
- **Frontend** — Node 22, `npm ci`, Vitest, `vite build`

Both must pass before a PR to `main` is mergeable. Watch runs with:
`gh run list` / `gh run watch <run-id>`.

## Safety rules (see `backend/CLAUDE.md`)

1. **Never touch the live POS DB.** Tests must target `karachi_food_test` (`phpunit.xml`),
   never `marcopolo_pos` — `RefreshDatabase` wipes real data on a wrong target.
2. **Port 8000 belongs to Laravel** — a stray `python -m http.server` there breaks
   image uploads and POS API calls.
3. **No destructive DB operations** without explicit authorization; migrations are
   additive/backward-compatible.
4. **No duplicate functionality** — improve an existing implementation before adding.

## Deployment

See `backend/DEPLOYMENT_PLAN.md` (Namecheap Stellar shared hosting) and
`production-prep/packages/DEPLOYMENT_CHECKLIST.md` for the exact steps:
build `vendor/` locally with `--no-dev`, build the React `dist/` locally, upload
Laravel source **outside** `public_html`, point an `api` subdomain at `backend/public`,
create `.env` **on the server** (never upload dev `.env`), `migrate --force` + idempotent
seeders, cron `schedule:run`, enable AutoSSL.

## Security note

`.env*` (including `.env.testing`) and DB backup zips are gitignored. Create `.env`
on the server with a **fresh** `APP_KEY`; never commit or upload dev credentials.
Secrets are never pushed to GitHub — only `.env.example` templates are tracked.
