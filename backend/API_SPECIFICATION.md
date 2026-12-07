# API SPECIFICATION — MarcoPolo Universal POS

> REST surface. Base: `/api/v1` (see `routes/api.php`). Auth: **Sanctum bearer
> tokens** (`Authorization: Bearer <token>`); the frontend stores
> `marcopolo_token`. `supports_credentials=false` → no cookie/CSRF complexity.
> Every endpoint returns `{ success, message, data }`; errors are
> `{ success:false, message, errors? }` with HTTP 401/403/404/422/429/500.
> Response `data` is either a bare object/array or a paginated
> `{ items, meta:{ current_page, last_page, per_page, total } }`.

## Public
- `POST /auth/login` (email or phone + password; rate-limited 5/5min → 429)
- `POST /auth/register`
- `GET /login` → clean 401 JSON (Sanctum redirect target)

## Authenticated (cashier+)
- `POST /auth/logout`, `GET /auth/me`, `PUT /auth/preferences`,
  `PUT /auth/profile`, `PUT /auth/password` (min 8 + letter + number),
  `POST /auth/avatar`
- Reads: `settings`, `categories`, `brands`, `units`, `products` (+ export /
  low-stock / lookup / variants / batches / serials), `orders` (index/store/
  show), `quotations` (full CRUD + status + convert), `cash-registers`
  (current/open/index/show/cash-in/cash-out/close), `stats`, `customers`
  (index/store/show/history/statement/loyalty/payments), `customer-groups`,
  `supplier-groups`, `expense-categories`, `payments` (index/methods/
  forOrder/store/customerUdhaar), `payment-methods`, `registers`,
  `attendance/check-in|check-out`, `inventory` (index/low-stock/valuation),
  `held-orders` (CRUD), vertical reads (`restaurant-tables`,
  `restaurant-reservations`, `kitchen/tickets` (+ complete), `recipes`,
  `prescriptions`, `hotel-rooms`, `hotel-reservations`, `catering-events`),
  `notifications` (index/unread-count/read-all/preferences/clear-all/read/
  destroy)

## Admin-only (`role:admin` middleware)
- `settings/all`, `PUT settings`, `POST settings/refresh-rates`
  (**super_owner**), `reports/profit-loss`, `reports/cashiers`,
  `reports/purchases`, **`reports/tax`, `reports/comparison`** (added
  2026-12-06)
- Catalog mutations: products (+ import/variants/batches/serials/image),
  categories, brands, units; inventory update/adjust/movements; stock transfers;
  stock adjustments (+ batch); stock counts (full lifecycle); purchases (index/
  store/show/receive/return); expenses (+ categories); suppliers (+ groups/
  statement/payments/purchases); customer mutations (+ groups)
- Returns: `POST orders/{order}/refund`
- People: `employees` (index/update/commission), `attendance` index,
  **`employee-shifts` (index/store/update/status/destroy — added 2026-12-06)**
- Finance: `accounts` (+ transfer/trial-balance/income-statement/balance-sheet/
  cash-flow/statement), `journal-entries`, `fiscal-periods`
- Branches (CRUD + stock + report), registers, payment-methods
- Users (CRUD — RBAC `canAssign`), backups (index/store/upload/settings
  [super_owner]/download/verify/restore/destroy/cleanup), audit-logs
- Vertical mutations: restaurant-tables (+ status), **restaurant-reservations
  (store/update/seat/cancel/destroy)**, recipes (+ productions), prescriptions,
  hotel-rooms, hotel-reservations (+ check-in/out), catering-events (+ advance/
  convert)
- Reports: `reports/customers/{overview,performance,top,outstanding,inactive}`,
  `reports/customer-udhaar`, `reports/supplier-payables`

## Super-owner-only (extra `role:super_owner` middleware + controller check)
- `POST /demo/seed`, `POST /demo/reset`, `PUT /backups/settings`,
  `POST /settings/refresh-rates`, and the `business_type` key on `PUT /settings`.
  An admin receives **403** on all of these.

## Validation & safety
- Eloquent bound parameters everywhere (no raw SQL concatenation → no SQLi).
- `Request::validate` per endpoint (422 on failure).
- Upload validation: `required|image|mimes:jpeg,png,webp,gif|max:2048`.
- `$fillable` on all models; no `unguard()` (→ no mass assignment).
- Cross-business access rejected 403/422 (`activeBusinessScope`).
