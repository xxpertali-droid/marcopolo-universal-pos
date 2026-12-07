# MarcoPolo — Universal POS & Business Management System

A single POS/business platform for Pakistani businesses — retail, restaurant, bakery,
pharmacy, wholesale, hotel, catering and grocery — evolving toward international markets.

## Stack

| Layer | Tech |
|---|---|
| **Backend** | Laravel 12 + PHP 8.3 + Sanctum (Bearer tokens) + MySQL |
| **Frontend** | React 19 + Vite + Tailwind + Vitest, i18n (en / roman-ur / ur) |
| **Auth** | Sanctum Bearer tokens, 8-role hierarchy (`super_owner > admin > manager > staff > cashier > restaurant_owner > rider > customer`) |
| **State** | Database-driven queue/cache/session (no Redis); events dispatch synchronously (no queue worker) |
| **Tests** | Backend 511 passed / 0 failed (isolated to `karachi_food_test`); frontend 115 passed + `npm run build` green |

## Repository layout

```
backend/            Laravel API (this is the source of truth for backend work)
  CLAUDE.md         Operating manual — read before backend changes
  DEPLOYMENT_PLAN.md  Namecheap Stellar shared-hosting deployment plan
  PROJECT_*.md      Backlog, audit, changelog, test report, model inventory, …
pos-dashboard/      React SPA (POS + admin)
production-prep/    Deployment staging (checklists; build zips are gitignored)
```

## Getting started (local)

```bash
# Backend — MySQL on 127.0.0.1:3306; dev DB marcopolo_pos; tests on karachi_food_test
cd backend
composer install
cp .env.example .env && php artisan key:generate
php artisan serve          # port 8000
php artisan test           # 511 tests, isolated to karachi_food_test

# Frontend
cd ../pos-dashboard
npm ci
npm run dev                # Vite dev server (port 5173)
npx vitest run             # 115 tests
npm run build              # production build -> dist/
```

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
