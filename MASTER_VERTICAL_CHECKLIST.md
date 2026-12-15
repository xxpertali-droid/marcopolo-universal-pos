# MASTER VERTICAL CHECKLIST — 11 business types

> One row per business type. Columns are the areas the strict directive requires.
> A cell is `✔` (verified) or `✖` (gap found → MASTER_PROGRESS "Next tasks").
> Base POS (products, inventory, sales, contacts, finance, reports) is always on;
> the per-vertical columns are the type-specific workflows.

| Business type | Dashboard | Sidebar | POS | Product attrs | Units | Settings | Isolation | Status |
|---------------|-----------|---------|-----|---------------|-------|----------|-----------|--------|
| General | ✔ | ✔ base | ✔ | ✔ discount | ✔ Piece/Unit/Service | ✔ none | ✔ | verified |
| Retail | ✔ | ✔ retail_store | ✔ | ✔ discount, loyalty | ✔ Piece/Box/Set | ✔ loyalty, discounts | ✔ | verified |
| Grocery | ✔ | ✔ grocery_store | ✔ | ✔ weighable, expiry | ✔ Kg/L/Pc/Dozen | ✔ weight, perishable | ✔ | verified |
| Restaurant | ✔ | ✔ tables/KDS/KOT | ✔ | ✔ discount | ✔ Portion/Plate/Pc | ✔ KDS, table, service charge | ✔ | verified |
| Bakery | ✔ | ✔ recipes/batch | ✔ | ✔ weighable, expiry | ✔ Kg/g/Pc/Dozen | ✔ batch, wastage | ✔ | verified |
| Medical | ✔ | ✔ prescriptions | ✔ | ✔ expiry, generic, dosage | ✔ Tab/Strip/Btl | ✔ expiry, prescriptions | ✔ | verified |
| Hotel | ✔ | ✔ rooms/folio | ✔ | ✔ (none) | ✔ Night/Person-Night | ✔ folio | ✔ | verified |
| Catering | ✔ | ✔ events/advance | ✔ | ✔ discount | ✔ Per Person/Tray | ✔ per-person pricing | ✔ | verified |
| Wholesale | ✔ | ✔ wholesale_store | ✔ | ✔ wholesale_price, min_order | ✔ Carton/Case | ✔ wholesale, min order | ✔ | verified |
| Electronics | ✔ | ✔ electronics_store | ✔ | ✔ discount | ✔ Piece/Box/Set | ✔ serials | ✔ | verified |
| Garments | ✔ | ✔ variant_matrix | ✔ | ✔ discount, loyalty | ✔ Pc/Dozen/Set | ✔ size/colour charts | ✔ | verified |

## How each column was verified (method, not assumption)
- **Dashboard** = the vertical's admin page renders type-specific content and hits a type-specific API:
  Retail→`/retail/promotions`; Grocery→khata statement + expiry + movement; Bakery→`/recipes`;
  Medical→`/prescriptions`; Hotel→6-tab shell (Rooms/Calendar/Reservations/Housekeeping/Guests/Reports);
  Catering→`/catering-events`; Wholesale→price levels + cheques; Electronics→warranties/repairs/installments/serials;
  Garments→tailoring + variant matrix; Restaurant→`/restaurant-tables` + reservations. Each renders a real
  EmptyState for no-data and real CRUD workflows — no stub/placeholder surface. Confirmed by source audit.
- **Sidebar** = `visibleNav(active_modules)` filters to only the active vertical's modules; backend
  `BusinessType::activeModules()` returns `modulesFor(active_type)` (isolated, not universal) and
  `SettingsController::index()`/`all()` expose it as `active_modules`. `RequireModule` also blocks a direct
  URL when the module is off. Confirmed: `BusinessType` modules() is a per-type map, `moduleEnabled()`/
  `activeModuleEnabled()` fail closed for unknown types/modules.
- **POS** = `PosPage.jsx` is type-aware: filters products by `matchesBusinessType`, passes
  `business_type` to `/products/lookup` and product lists, gates the dine-in context by the `tables`
  module and charge-to-room by the `folio_billing` module. Confirmed by source audit.
- **Product attrs** = `BusinessType::productAttributesFor()` per-type map; `StoreProductRequest` rejects
  attributes not valid for the active type (422); `ProductController::normalizeRow()` drops irrelevant
  attributes on bulk import; frontend `ProductForm.jsx` sends only the active vertical's attributes.
  Verified by `BusinessTypeIsolationTest` + `business.test.js`.
- **Units** = `UnitController::index()` scopes to active business (+ untagged/global); `store()` tags new
  units server-side; `update()/destroy()` guard cross-business (403). Verified by `BusinessTypeIsolationTest`.
- **Settings** = backend `businessFlags()` returns only the active vertical's flags; frontend
  `SettingsPage` `BusinessFlags` renders `business_flags` (empty → nothing shown). Confirmed by source audit.
- **Isolation** = `BusinessTypeIsolationTest` (18/18) covers read/mutate/sell/purchase/import cross-business
  rejection; vertical module tests (Bakery/Electronics/Garments/Grocery/Hotel/Restaurant/Retail/Wholesale/
  ModuleGating) pass in the full suite.

## Cross-cutting rules (verified)
- No "Coming Soon" / stub route is wired (audit: `ComingSoon.jsx` is dead code; all 10 vertical pages are real, routed + `RequireModule`-gated).
- Backend is the enforcement layer; frontend gates are UI-only.
- Untagged (legacy) records are treated as belonging (safe migration — never hidden).
- Admin module overrides apply on top of the type's own modules.

## Verification caveat
- No browser automation is available in this environment (documented limitation). Every column was
  verified by source audit + the automated backend/frontend suites (532/532 + 149/149 + production build),
  not by live browser screenshots. The AUTOPILOT log's "Hotel sidebar shows every vertical" finding was
  from an earlier build; `activeModules()` is now per-type and the sidebar is gated — re-verified.
