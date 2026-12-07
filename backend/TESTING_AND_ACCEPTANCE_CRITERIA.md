# TESTING AND ACCEPTANCE CRITERIA — MarcoPolo Universal POS

> Test scenarios and measurable conditions for declaring a feature complete.
> A feature is **complete only when** its backend + frontend + API + DB + tests
> all exist AND the production build passes. A page existing is not evidence.

## Command reference
```bash
cd C:\Projects\backend
php artisan test                          # MUST target karachi_food_test (never marcopolo_pos)
cd C:\Projects\pos-dashboard
npx vitest run                            # unit/component
npm run build                             # production build
```

## Current measured baseline (2026-12-06)
| Suite | Result |
|---|---|
| Backend `php artisan test` | **396 passed, 0 failed (2729 assertions)** |
| Frontend `npx vitest run` | green (14 files incl. i18n parity + StaffPage) |
| Frontend `npm run build` | green (189 modules); advisory only: chunk > 500 kB |

## Backend acceptance scenarios (must be automated + green)
- **Auth**: login/logout/me; register + login both work; rate limit 5/5min → 429.
- **RBAC**: `role:admin` gates 80+ routes; cashier can't mutate catalog;
  super_owner-only ops return 403 for admin; no privilege escalation in user
  create (`RoleHierarchyTest`).
- **Business isolation**: cross-business product/order access → 403/422; import
  can't re-tag another business's product (`BusinessTypeIsolationTest`).
- **Inventory**: sale validated against branch allocation; never negative;
  transfer conserves total; adjustment rolls back if any line goes negative;
  stock count variance → adjustment; movement report equals real stock.
- **Sales/payments**: order uniqueness; concurrent sales can't collide on
  invoice number; split-tender refund reverses per method; partial/split
  payments; loyalty accrual + redemption + refund reversal; held orders.
- **Purchases**: partial receiving (received ≤ ordered, stock only on receive);
  return reverses only received; invoice # / due date.
- **Verticals**: restaurant table code derivation + reservations (seat/cancel);
  KDS complete → served; hotel check-in/out → folio; catering advance/convert;
  bakery production; pharmacy batch/serial.
- **People**: employee roster/commission; attendance unique user+day; shift
  scheduling CRUD + end-after-start.
- **Reports**: P&L, tax (output/input/net), branch comparison (sums reconcile),
  customer/supplier reports; CSV/Excel/PDF export.
- **Backups**: verify/download/restore; corrupt archive rejected; safety backup
  before restore; retention.
- **Security**: SQLi (bound params), mass assignment (`$fillable`), upload
  validation rejects non-image, `APP_DEBUG=false` template, secrets never in
  backups.

## Frontend acceptance scenarios
- POS renders products/cart/checkout; currency symbol follows config; receipt
  honors 58/80mm width + business header + barcode + KOT.
- Every page with an automated test renders list/empty/error states.
- i18n: all `t()`/`loc()` keys exist in all three locales (static scan);
  en/roman-ur/ur parity.
- Build passes (no dead imports / syntax errors).

## Not testable here (documented, not hidden)
- Browser automation (real RTL rendering, print dialog, PWA offline flow) —
  build/test-verified only. This is an environment limitation, stated openly.

## Acceptance rules (never violate)
- Never claim a test passed without actual command output.
- Never mark a feature complete when its workflow is unimplemented or untested.
- Never hide a failing test; fix it.
- Never `migrate:fresh` / destructive reset.
