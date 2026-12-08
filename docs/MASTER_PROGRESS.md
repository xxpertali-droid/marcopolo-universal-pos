# MASTER PROGRESS — one complete correctness/security/localization/multi-currency/design pass

> Resume point: **STAGE 1 (full A-to-Z audit, no code changes)** — in progress.
> Read this file first each session and continue from the resume point.

## Mission
Make the Laravel POS (backend) + React (frontend) app correct, isolated, secure,
localized (en / roman-ur / ur), multi-currency (PKR base, any display currency) and
good-looking, then verify it end-to-end with realistic Pakistani dummy data on autopilot.

10 business types: Grocery, Retail, Wholesale, Restaurant, Bakery, Pharmacy, Electronics,
Garments, Hotel, Catering. Module/feature-flag system exists. Currency + i18n utilities exist.

## Assumptions (decided, not asked)
- No git/gh/deployment work this pass (per instruction); checkpoint commit was taken before
  starting and is the last git action.
- DB backup taken: `C:\Backups\marcopolo_pos.sql` (616 KB, before any data reset).
- Dev DB is `marcopolo_pos`; tests MUST stay on `karachi_food_test` (RefreshDatabase).
- "Never edit a test just to make it pass" — a failing test is a real bug until proven otherwise.
- Suites must be green after every stage: backend `php artisan test`, frontend `npm test` (`npx vitest run`), `npm run build`.
- The `app:reset-demo-data` command (Stage 6) must refuse outside local/testing, require
  `--force-i-have-a-backup`, support `--dry-run`, write a backup first, keep users/settings/
  currencies, and seed realistic 2026 Pakistani-market data per business type.

## Stage status
| Stage | Status |
|-------|--------|
| 1. Full A-to-Z audit | IN PROGRESS |
| 2. Strict business-type isolation | |
| 3. Security hardening | |
| 4. i18n everywhere | |
| 5. Currency (PKR base, display any) | |
| 6. Dummy-data reset (autopilot) | |
| 7. Autopilot end-to-end verification | |
| 8. Design improvement | |

## Stage 1 findings (audit, no code changes)
<!-- Findings table appended below as the audit progresses. -->
