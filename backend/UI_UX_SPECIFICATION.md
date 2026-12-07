# UI/UX SPECIFICATION — MarcoPolo Universal POS

> Page structure, navigation, forms, dashboards and interaction requirements.
> Frontend = `C:\Projects\pos-dashboard` (React 18 + Vite + Tailwind +
> react-router + i18next-style `useLocale`). Routing + guards: `src/App.jsx`;
> sidebar: `src/components/admin/nav.js` + `Sidebar.jsx`; primitives:
> `src/components/ui.jsx`.

## Layout
- **Admin console**: `AdminLayout` → sidebar (nav groups Main / Vertical /
  Sales / Inventory / Contacts / Purchases / Finance / Reports / Management /
  Platform) + topbar (business type, branch, language, notifications, user).
  Vertical items are gated by `active_modules`; Platform items are
  super-owner-only (`superOnly`).
- **Cashier POS** (`/pos`): dedicated, distraction-free screen (product grid +
  cart + checkout + receipt). `ProtectedRoute roles=['cashier','admin']`.
- **Login**: branded, email-or-phone + password.

## Pages (all wired to real routes — no dead links, no Coming Soon)
- 3 top-level: `Dashboard`, `ProductsPage` (tabs: products/categories/history),
  `UsersPage`.
- 41 admin pages (Sales, Verticals, Inventory, Contacts, Purchases, Finance,
  Reports, Management) + `StaffPage` (added 2026-12-06: roster / shifts /
  attendance / commission tabs) + `TaxReportsPage` + `ComparisonReportsPage`.
- `RestaurantTablesPage` now has Floor + **Reservations** tabs (added 2026-12-06).

## Design system
- Light theme primary; Tailwind tokens (`navy`, `crimson`, `emerald`, `slate`).
- Cards, `PageHeader`, `EmptyState`, `PrimaryBtn`/`GhostBtn`, `inputCls`,
  `labelCls`; consistent tables with `divide-y`, striped headers; pagination.
- Every list has loading / empty / error states; every destructive action is
  confirmed; every mutating action shows a toast or inline error.
- Icons from a central `src/icons.jsx`.

## Localization
- `useLocale()` → `t(key)`; dictionaries in `src/i18n/dictionaries.js`
  (`en` source of truth, `romanUr` transliteration, `ur` script with RTL flip).
- **Guarantee**: every `t()`/`loc()` key used in source exists in all three
  locales — enforced by `src/test/i18n.test.js` (static key scan). This
  prevents "raw key on screen" regressions.
- `LocaleProvider` reads the signed-in user's `locale`; RTL applied for `ur`.

## Responsiveness
- Grid layouts collapse (`grid-cols-2 → lg:grid-cols-4/5`); tables scroll
  horizontally (`overflow-x-auto`); POS grid is touch-friendly.
- Honest note: no browser automation in this environment — responsive + RTL are
  build/test-verified only (documented limitation).

## Business-type-aware navigation
- The sidebar shows only the modules the active business type enables
  (`visibleNav(activeModules, superOwner)`), so a grocery store's nav differs
  from a restaurant's. POS base is always present.

## Interaction rules
- Every visible button performs its intended action (verified by page tests
  where automated coverage exists: `StockCountsPage.test.jsx`,
  `StaffPage.test.jsx`, `CartPanel`, `CheckoutModal`, `ProductGrid`,
  `ReceiptModal`, `SalesChart`, `ReceiptBarcode`).
- Keyboard: barcode scan → add to cart; quantity +/−; hold/resume.
