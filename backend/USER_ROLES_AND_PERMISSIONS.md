# MarcoPolo POS — User Roles & Permissions

## Hierarchy (ranked, `App\Support\RoleHierarchy`)

| Rank | Role | Typical scope |
|---|---|---|
| 7 | `super_owner` | Platform owner — backup/restore, business setup, system reset, all branches |
| 6 | `admin` | Business admin — full management, users, settings, reports, all branches |
| 5 | `manager` | Operations — inventory, purchases, reports, staff (no platform config) |
| 4 | `staff` | Warehouse/back-office — inventory, purchases, stock |
| 3 | `cashier` | POS only — sell, hold, refund (limited), own register |
| 2 | `restaurant_owner` | Restaurant vertical owner |
| 1 | `rider` | Delivery |
| 0 | `customer` | Storefront customer |

## Enforcement model

1. **Server-side only counts.** Frontend gating (`ProtectedRoute roles[]`, `visibleNav`) is a UI
   convenience. Every mutation is guarded by `role:admin` middleware or a `satisfies()` check;
   super-owner routes are wrapped in a `super_owner` server gate (e.g. backup-restore, setup,
   system-reset).
2. **Ranked comparison** via `RoleHierarchy::satisfies($role, $required)` lets a role satisfy any
   lower-ranked permission; `canAssign()` prevents privilege escalation (a manager cannot create
   an admin).
3. **Data isolation, not just role:** business-type scope (`products.business_type`), branch
   scope (`pos_orders.branch_id`, `branch_stock`, register `branch_id`), and per-user ownership
   (cashier only sees their own register/orders; a user only edits their own profile).
4. **Audit logging** (`AuditService` / `audit_logs`) records actor + timestamp + before/after for
   sensitive ops (login, product/price/stock changes, refunds, permission changes, settings,
   backups).

## Permission matrix (abridged, per role)

| Permission | Super Owner | Admin | Manager | Staff | Cashier |
|---|---|---|---|---|---|
| View products / inventory | ✅ | ✅ | ✅ | ✅ | ✅ |
| Create/edit/delete products | ✅ | ✅ | ✅ | 🟡 | ❌ |
| View cost price / profit | ✅ | ✅ | ✅ | ❌ | ❌ |
| Apply discount | ✅ | ✅ | ✅ | 🟡 | ✅ (limited) |
| Cancel sale / refund | ✅ | ✅ | ✅ | ❌ | 🟡 (own) |
| Adjust inventory / stock counts | ✅ | ✅ | ✅ | ✅ | ❌ |
| Manage purchases/suppliers | ✅ | ✅ | ✅ | ✅ | ❌ |
| View reports / export | ✅ | ✅ | ✅ | 🟡 | ❌ |
| Manage users / roles | ✅ | ✅ | 🟡 | ❌ | ❌ |
| Manage branches | ✅ | ✅ | ❌ | ❌ | ❌ |
| Manage settings / business type | ✅ | 🟡 | ❌ | ❌ | ❌ |
| Backup / restore / system reset | ✅ | ❌ | ❌ | ❌ | ❌ |
| Operate POS (`/pos`) | ✅ | ✅ | 🟡 | ❌ | ✅ |

## Tests
`RoleHierarchyTest` (assignment rules), `SecurityTest`, `AuthTest`, per-controller 403/401
assertions (cashier denied admin endpoints; guest 401; cross-branch/cross-business 403).
