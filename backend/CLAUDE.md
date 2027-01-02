# CLAUDE.md — MarcoPolo Universal POS & Business Management System

## Project layout

- **Backend:** `C:\Projects\backend` — Laravel 11 + Sanctum + MySQL (`marcopolo_pos` dev DB).
- **Frontend:** `C:\Projects\pos-dashboard` — React 18 + Vite + Tailwind + i18n (en / roman-ur / ur).
- This is a **single POS/business platform** for Pakistani businesses (retail, restaurant,
  bakery, pharmacy, wholesale, hotel, catering, grocery), evolving toward international
  markets. It is a live project — **never rebuild from scratch; extend it.**

## Source of truth

- `PROJECT_BACKLOG.md` — ranked, prioritized "what to build next" (the single source of
  truth). A task is done ONLY when it works end-to-end AND is tested.
- `PROJECT_AUDIT_REPORT.md` — module-by-module verdict (COMPLETE / PARTIAL / …).
- `PROJECT_CHANGELOG.md` — significant changes, newest first.
- `PROJECT_TEST_REPORT.md` — automated test results (backend + frontend).
- `MODEL_INVENTORY.md` — every model/table/migration/controller/routes/tests.
- `PROJECT_ARCHITECTURE.md`, `PROJECT_PROGRESS.md`, `DEVELOPMENT_STATUS.md` — architecture
  notes, phase status, and the running development log.

## Critical safety rules (do not break)

1. **Never touch the live POS database.** `php artisan test` MUST target `karachi_food_test`
   (see `.env.testing` and `phpunit.xml`). `DB_DATABASE=karachi_food_test` for tests, never
   `marcopolo_pos`. The test suite uses `RefreshDatabase`, so a wrong target wipes real data.
2. **Port 8000 belongs to Laravel.** A stray `python -m http.server` on 8000 breaks image
   uploads and POS API calls. If 8000 is taken, find/kill the non-Laravel process.
3. **No destructive DB operations** (drop/truncate/reset) without explicit authorization.
   Migrations are additive/backward-compatible; never rename `pos_orders`/`pos_order_items`/
   `branches`/`products` tables or columns that production code depends on.
4. **Preserve API/route/model compatibility.** Extend, don't replace. Add columns, not renames.
5. **No duplicate functionality** — improve an existing implementation before adding a new one.

## Workflow

1. Audit the relevant area before changing it (read the controller/model/tests).
2. Implement, then verify: run the affected backend tests, then the full suite, then the
   frontend `vitest` + `npm run build`. Fix failures before moving on.
3. Never claim a feature works without a passing automated test or a verified run.
4. Update `PROJECT_*` docs after each meaningful session (what changed, what's next, where
   you stopped).

## Commands

```bash
# Backend tests (isolated to karachi_food_test — see rule 1)
cd C:\Projects\backend
php artisan test                     # full suite
php artisan test --filter=SomeTest   # one file

# Frontend
cd C:\Projects\pos-dashboard
npx vitest run                       # unit/component tests
npm run build                        # production build
```

## Known constraints

- Browser automation **is** available: Playwright + Microsoft Edge headless (see
  `VERIFICATION_REPORT.md` §14). Physical printing, offline mode and realtime fan-out
  end-to-end remain build/test-verified only. (Earlier revisions wrongly said "No browser
  automation is available".)
- Frontend bundle ~904 KB exceeds the 500 KB Vite advisory (route-level code splitting is a
  tracked perf item; not blocking).
