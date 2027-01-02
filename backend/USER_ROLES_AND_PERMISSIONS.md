# MarcoPolo POS — User Roles & Permissions

## Hierarchy (ranked, `App\Support\RoleHierarchy`)

| Rank | Role | Typical scope |
|---|---|---|
| 7 | `super_owner` | Platform owner — backup settings, business setup, system reset, all branches |
| 6 | `admin` | Business admin — full management, users, settings, reports; all branches unless pinned to a branch (`users.branch_id`) |
| 5 | `manager` | Operations — inventory, purchases, reports, staff (no platform config) |
| 4 | `staff` | Warehouse/back-office — inventory, purchases, stock |
| 3 | `cashier` | POS only — sell, hold, refund (limited), own register |
| 2 | `restaurant_owner` | Restaurant vertical owner (no POS/admin access → `/no-access`) |
| 1 | `rider` | Delivery (no POS/admin access → `/no-access`) |
| 0 | `customer` | Storefront customer (no POS/admin access → `/no-access`) |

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
4. **Branch scope (`App\Models\Concerns\ScopesToUserBranch` + `User::scopedBranchId()`):**
   - A user assigned to a branch (`users.branch_id` set) is restricted to that branch on every
     branch-tagged model: orders, cash registers, stock adjustments, stock counts, stock
     transfers (from OR to), inventory. They cannot widen the scope with `?branch_id=…`.
   - "All Branches" access is only for the Super Owner and users with `branch_id = NULL`
     (legacy / head-office accounts). Mirrored on the frontend by `canAccessAllBranches()`.
   - A branch-restricted admin only sees/updates their own branch, manages users of their own
     branch, and can only run stock counts/transfers out of their own branch. Creating/deleting
     branches and bulk branch actions are all-branches only.
   - Cross-branch single-record access is hidden (404 via route-model binding) or rejected (403).
5. **Audit logging** (`AuditService` / `audit_logs`) records actor + timestamp + before/after for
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
| Manage branches | ✅ (all) | ✅ (all, or own branch if pinned) | ❌ | ❌ | ❌ |
| Manage settings / business type | ✅ | 🟡 (business settings; business type is super owner only) | ❌ | ❌ | ❌ |
| Backup / restore business data | ✅ | ✅ | ❌ | ❌ | ❌ |
| Backup settings / business type / rate refresh / demo data / system reset | ✅ | ❌ | ❌ | ❌ | ❌ |
| Operate POS (`/pos`) | ✅ | ✅ | ✅ | ✅ | ✅ |

## Tests
`RoleHierarchyTest` (assignment rules), `RbacBranchIsolationTest` (role gate, business isolation,
branch isolation, All Branches, platform settings), `SecurityTest`, `AuthTest`, `BranchTest`,
per-controller 403/401 assertions (cashier denied admin endpoints; guest 401;
cross-branch/cross-business 403).
