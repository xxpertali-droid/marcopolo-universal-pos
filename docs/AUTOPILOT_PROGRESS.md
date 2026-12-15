# AUTOPILOT PROGRESS — QA loop

> RESUME POINT: **SETUP** — demo DB + `app:reset-demo-data` + Playwright (fallback: API/component tests).
> Servers up: backend 127.0.0.1:8000 (PID 8764), Vite http://localhost:5173 (PID 12996).
> DB rules: never touch `marcopolo_pos`; tests on `karachi_food_test`; demo data on separate DB.

## Loop
Repeat per business type (10), then once across all, until a full pass has zero new findings
or 6 cycles. Areas: connection, isolation, money, language, design, security.

## Cycle log
| Cycle | Business type | Area | Finding | File | Status |
|-------|---------------|------|---------|------|--------|
| 1 | Hotel | isolation | Sidebar shows EVERY vertical (Restaurant Tables, Bakery, Medical, Garments…) for a Hotel business — modules are universal, not isolated | src/components/admin/nav.js, src/App.jsx, backend/app/Support/BusinessType.php | found |
| 1 | Hotel | connection | "Failed to load settings" transient (seen during migrate); app now renders (Urdu RTL, Hotel page, 0 rooms) | app/Http/Controllers/Api/V1/SettingsController.php | found |
| 1 | Hotel | connection | Hotel vertical has 0 rooms — demo data not seeded | — | found |

## Assumptions
- No browser automation in this env (documented limitation) → Playwright falls back to API-level +
  component tests; stated here and in the final report.
- `app:reset-demo-data` does not exist yet → must be built in SETUP (refuse outside local/testing,
  require `--force-i-have-a-backup`, `--dry-run`, backup first, keep users/settings/currencies).
- Never edit a test just to make it pass; never delete a feature to remove an error.
- Suites green after every cycle: `php artisan test` (backend), `npx vitest run` (frontend), `npm run build`.

## Notes
- Screenshot (Urdu/RTL, Hotel) confirms language switcher + RTL work; all-verticals-in-Hotel-sidebar
  is the first isolation finding.
