# CLAUDE.md — MarcoPolo Universal POS & Business Management System (Session Continuity Manual)

This is the **root** operating manual for every Claude Code session on this repo.
It exists to guarantee **session continuity**: a new session can resume exactly where
the previous one stopped. Read it first, then follow the Session Start Protocol in
`SESSION_HANDOFF.md`.

## Repository layout

```
C:\Projects\                     ← git repo root (monorepo)
├── CLAUDE.md                    ← THIS file (root session manual — read first)
├── DEVELOPMENT_STATUS.md        ← verified current state of the whole project
├── SESSION_HANDOFF.md           ← session start/end protocol + last stopping point
├── TASK_TRACKER.md              ← granular task-by-task status
├── ARCHITECTURE.md              ← architecture overview (backend + frontend)
├── backend\                     ← Laravel 12 API (source of truth for backend work)
│   ├── CLAUDE.md                ← backend operating manual (safety rules + commands)
│   ├── DEVELOPMENT_STATUS.md    ← backend development log
│   └── PROJECT_BACKLOG.md       ← single source of truth for "what to build next"
├── pos-dashboard\               ← React 19 + Vite SPA (POS + admin)
│   ├── DEVELOPMENT_STATUS.md    ← frontend development log
│   └── src\                     ← application source
├── production-prep\             ← deployment staging (checklists; build zips gitignored)
├── restaurant_app\              ← legacy restaurant scaffold (preserved, unused)
├── server\                      ← Node realtime fan-out server (port 6001)
└── .github\workflows\           ← CI (backend tests + frontend build/test)
```

## Sub-project manuals (do not duplicate — read these too)

- **Backend:** `backend/CLAUDE.md` — critical safety rules, test commands, constraints.
- **Backend source of truth:** `backend/PROJECT_BACKLOG.md` (ranked "what to build next"),
  `backend/PROJECT_AUDIT_REPORT.md`, `backend/PROJECT_CHANGELOG.md`,
  `backend/PROJECT_TEST_REPORT.md`, `backend/MODEL_INVENTORY.md`,
  `backend/PROJECT_ARCHITECTURE.md`, `backend/PROJECT_PROGRESS.md`.
- **Frontend:** `pos-dashboard/DEVELOPMENT_STATUS.md`.

## Critical safety rules (do not break — copied from backend/CLAUDE.md)

1. **Never touch the live POS database.** `php artisan test` MUST target
   `karachi_food_test` (see `backend/.env.testing` and `backend/phpunit.xml`).
   `DB_DATABASE=karachi_food_test` for tests, **never** `marcopolo_pos`. The suite uses
   `RefreshDatabase`, so a wrong target wipes real data.
2. **Port 8000 belongs to Laravel.** A stray `python -m http.server` on 8000 breaks
   image uploads and POS API calls. If 8000 is taken, find/kill the non-Laravel process.
3. **No destructive DB operations** (drop/truncate/reset) without explicit authorization.
   Migrations are additive/backward-compatible; never rename tables/columns that
   production code depends on.
4. **Preserve API/route/model compatibility.** Extend, don't replace. Add columns, not renames.
5. **No duplicate functionality** — improve an existing implementation before adding a new one.
6. **Never delete existing user data. Never `migrate:fresh` or truncate production data.**
7. **Never overwrite existing working functionality**; follow existing architecture/conventions.
8. **Do not commit or push without authorization.** Do not claim a feature complete without
   verification (passing automated test or verified live run).

## Workflow (every session)

1. **Session Start** — read `SESSION_HANDOFF.md`, `DEVELOPMENT_STATUS.md`,
   `TASK_TRACKER.md`; check `git status` + current branch; verify the last stopping point;
   identify the next unfinished task. Never re-do verified work.
2. **Implement** — audit the relevant area first; follow TDD where it applies; run the
   affected tests, then the full suite, then frontend `vitest` + `npm run build`. Fix
   failures before moving on.
3. **Never claim a feature works** without a passing automated test or a verified live run.
4. **Session End** — update `DEVELOPMENT_STATUS.md`, `SESSION_HANDOFF.md`,
   `TASK_TRACKER.md`; record modified files, tests run + results, unresolved issues, and
   the exact next task.

## Commands (Windows PowerShell 5.1 compatible)

```powershell
# Backend tests (isolated to karachi_food_test — see rule 1)
cd C:\Projects\backend
php artisan test                     # full suite
php artisan test --filter=SomeTest   # one file

# Frontend
cd C:\Projects\pos-dashboard
npx vitest run                       # unit/component tests
npm run build                        # production build
```

Do **not** use Bash/WSL/Git Bash for project commands unless explicitly required;
PowerShell is the primary shell here.

## Known constraints (documented, not defects)

- Browser automation **is** available: Playwright 1.66.1 (from the npx cache) driving the
  installed Microsoft Edge headless (`channel: 'msedge'`) against the Vite dev server. It
  produced the 14-route and 44-page-load (11-type) passes in `VERIFICATION_REPORT.md`.
  Still **not** browser-verified: physical thermal/A4 printing, offline (IndexedDB) mode
  and realtime fan-out end-to-end — those remain build/test-verified only.
  (Earlier revisions of this file wrongly said "No browser automation is available".)
- Frontend bundle ~904 KB exceeds the 500 KB Vite advisory (route-level code splitting is a
  tracked perf item; not blocking).
- `server/realtime-server.mjs` (Node, port 6001) must be running for realtime config pushes.
