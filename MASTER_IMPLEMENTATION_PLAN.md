# MASTER IMPLEMENTATION PLAN — MarcoPolo Universal POS

> Grounded in an audit of the actual codebase (git status, `backend/app`, `backend/tests`,
> `pos-dashboard/src`). Plan only for what is genuinely missing; never re-do verified work.

## Audit findings
- All 11 business types are defined (backend `BusinessType`, frontend `business.js`).
- Sidebar (`src/components/admin/nav.js`): every vertical item is gated by a real `module` flag and
  resolves to a real route; no `path: null` (Coming Soon) items. `ComingSoon.jsx` is **dead code** (not imported).
- All 10 vertical admin pages exist as real components (Bakery, Catering, Electronics, Garments, Grocery,
  Hotel, Medical, RestaurantTables, Retail, Wholesale), each routed in `App.jsx` behind `RequireModule`.
  HotelPage is a 6-tab shell backed by `pages/admin/hotel/*` (Rooms, Calendar, Reservations,
  Housekeeping, Guests, Reports) + Hotel* API controllers — substantive, not a stub.
- Business-type isolation is enforced server-side: products, categories, units, orders, reservations,
  held orders, quotations, catering events all carry `business_type`; `Setting::activeBusinessScope()`
  is the canonical scope; cross-business mutation/sell/purchase/import is rejected (18/18 tests pass).
- Per-business-type product attributes + unit scoping: **completed this session** (see MASTER_PROGRESS).
- Modules + flags are isolated per vertical (not universal) in both backend and frontend.

## Remaining work (ordered)
1. **Review the full backend test suite** output and fix any regression (running now).
2. **Per-vertical audit** against `MASTER_VERTICAL_CHECKLIST.md` — verify dashboard, POS workflow, settings
   render, and report surfaces for each of the 11 types; fill each `?` with a verified `✔` or log a `✖`.
3. **Fix any gap found in the audit** (e.g. a vertical page that renders an empty/placeholder surface or a
   POS that does not surface the type's pricing workflow). Each fix is backend + frontend + test.
4. **Confirm record isolation** for the vertical record types (orders, reservations, quotations, events,
   held orders) end-to-end via the existing vertical module tests.
5. **Final gates**: full `php artisan test` green, `npx vitest run` green, `npm run build` green,
   no console.log in changed files.

## Done (this session, verified)
- per-business-type PRODUCT_ATTRIBUTES (frontend + backend)
- business-type-specific unit scoping
- product-category business-type validation in bulk operations and imports
- 4 new backend isolation tests + 1 rewritten frontend module test

## Do-not-do
- Never edit a test just to make it pass; never delete a feature to remove an error.
- Never reset/overwrite existing work.
- Never touch `marcopolo_pos`; tests on `karachi_food_test`.
