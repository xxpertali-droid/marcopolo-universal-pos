# Notification System Audit & Restore — MarcoPolo Universal POS

**Date:** 2026-12-17 (audited 2026-12-16/17)
**Branch:** `feat/system-reset-backend`
**Scope:** Complete audit + restore of the existing in-app notification system
(Laravel + React), without duplicating it, deleting history, or resetting the DB.

---

## 1. Verdict

The notification system was **already fully implemented and wired** since the initial
commit (`0e3183b`) — nothing was removed on this branch. It was **not broken**; the
restore work is therefore **verification + a focused set of additive restorations**:

- ✅ Backend notification pipeline works (18/18 tests pass).
- ✅ Frontend bell / dropdown / history / preferences render and are i18n-complete.
- ✅ Frontend build succeeds; full Vitest suite 194/194 passes.
- ✅ Added the one genuinely-dormant capability the spec calls out
  (**backup / system-status alerts**, filling the unused `system` preference).
- ✅ Added **event-driven realtime notification push** (instant bell update, no
  browser refresh) while keeping polling as the reliable fallback.
- ⚠️ No data was deleted, reset, or migrated destructively; existing records and
  preferences are preserved.

---

## 2. What the audit inspected (all present & wired)

### Backend — notification classes
| File | Role |
|---|---|
| `backend/app/Models/UserNotification.php` | Eloquent model (`user_notifications`); `isRead()`, `markRead()`, `unread` scope. |
| `backend/app/Services/NotificationService.php` | Central creation; `notify()` / `notifyRole()` / `notifyAdmins()`; per-user preference gating; per-type dedupe. |
| `backend/app/Listeners/NotificationSubscriber.php` | Maps 9 real business events → notifications. |
| `backend/app/Http/Controllers/Api/V1/NotificationController.php` | `index`, `unreadCount`, `markRead`, `markAllRead`, `destroy`, `clearAll`, `preferences`. |
| `backend/app/Jobs/PublishNotificationPulse.php` | **New** — queued, content-free realtime pulse (added in this session). |
| `backend/app/Services/RealtimeService.php` | Publish to the WebSocket fan-out; `publish()` (config) + `publishNotification()` (new). |

### Database tables
- `user_notifications` (migration `2026_11_30_000013`) — `user_id`, `type`, `title`,
  `message` (widened to TEXT in `2026_12_05_000010`), `data` JSON, `branch_id`,
  `priority`, `read_at`, timestamps; composite indexes
  `(user_id, read_at)` and `(user_id, created_at)`.
- `users.notification_prefs` (migration `2026_11_30_000014`) — JSON per-user prefs.
- No data was deleted; all existing notification rows and preferences are untouched.

### Backend API routes (`routes/api.php`, all under Sanctum auth)
```
GET    /api/v1/notifications                 → index (paginated, filters read/type)
GET    /api/v1/notifications/unread-count    → unreadCount
POST   /api/v1/notifications/read-all        → markAllRead
GET    /api/v1/notifications/preferences     → preferences
PUT    /api/v1/notifications/preferences     → preferences (save)
DELETE /api/v1/notifications                 → clearAll
PATCH  /api/v1/notifications/{id}/read       → markRead (owner-only)
DELETE /api/v1/notifications/{id}            → destroy   (owner-only)
```

### Event → notification wiring (all dispatched by real controllers)
| Event | Type | Dispatch site | Branch-scoped |
|---|---|---|---|
| `SaleCompleted` | `sale` | OrderController 225, 870 | yes |
| `RefundProcessed` | `refund` | OrderController 176 | yes |
| `ExpenseRecorded` | `expense` | ExpenseController 112 | yes |
| `PaymentReceived` | `payment` | CustomerController 234, SupplierController 172 | global |
| `PurchaseReceived` | `purchase` | PurchaseController 184, 274 | yes |
| `CashRegisterChanged` | `register` | CashRegisterController 60, 158 | yes |
| `LowStockDetected` | `low_stock` | Product model observer | global |
| `ProductExpiringDetected` | `expiry` | Product model observer | global |
| `UserAccountChanged` | `user` | UserController 54, 117 | yes |

The subscriber is registered in `AppServiceProvider::boot()` via
`Event::subscribe(NotificationSubscriber::class)`.

### Frontend — notification components / state
| File | Role |
|---|---|
| `pos-dashboard/src/components/notifications/NotificationBell.jsx` | Header bell + unread badge + dropdown. |
| `pos-dashboard/src/pages/admin/NotificationsPage.jsx` | Full history page (filters, preferences, list, pagination). |
| `pos-dashboard/src/hooks/useNotifications.js` | Live state: unread count, recent, prefs, mark-read/all, delete, clear, polling + realtime pulse. |
| `pos-dashboard/src/utils/notify.js` | Browser notification + beep + client prefs (localStorage). |
| `pos-dashboard/src/api/realtime.js` | WebSocket fan-out client + **new** notification pulse bus. |
| `pos-dashboard/src/context/AuthContext.jsx` | Current user (`user.id`) for pulse filtering. |
| `pos-dashboard/src/context/BusinessContext.jsx` | Owns the shared realtime client. |
| `pos-dashboard/src/i18n/dictionaries.js` | `notif.*` / `topbar.*` keys — complete in en / roman-ur / ur. |
| `pos-dashboard/src/App.jsx` | Route `admin/notifications` (lazy). |
| `pos-dashboard/src/components/admin/Topbar.jsx` | Mounts `<NotificationBell />`. |

### Real-time mechanism
- **Existing (before):** 30s polling of `/notifications/unread-count` (paused while
  the tab is hidden; refreshed on visibility change). A WebSocket fan-out
  (`backend/server/realtime-server.mjs`, port 6001) already pushed business-config
  snapshots on a single per-install `config.xxx` channel.
- **Added (this session):** `notifications.changed` **content-free pulse** on the same
  shared channel, delivered via a queued job so it never blocks the POS hot path. The
  pulse carries only `user_id`; each client re-fetches its own unread count only for
  its own user. Polling remains the reliable fallback.

### Queue workers / scheduled jobs
- `QUEUE_CONNECTION=database`; `jobs` table exists. The new `PublishNotificationPulse`
  is queued → a running worker delivers pulses; if none runs, polling covers it.
- `routes/console.php` schedules backup jobs (daily/weekly/monthly). **Added** system
  alerts on scheduled backup success/failure (`BackupService::runScheduledIfDue`).

---

## 3. Restoration / changes made this session

**Backend**
1. `RealtimeService::publishNotification(int $userId)` — content-free pulse. Refactored
   `publish()` into a shared private `push(event, data)` (behavior-preserving).
2. `NotificationService::notify()` — dispatches `PublishNotificationPulse` only after a
   real row is created (deduped/rejected notifications never pulse). Queued, so a sale
   never blocks on a synchronous fan-out HTTP call.
3. `BackupService::runScheduledIfDue()` — `system`-type notification to active admins on
   scheduled-backup success ("Backup completed") and failure ("Backup failed"). Fills
   the previously-dormant `system` preference key; no admins ⇒ no-op (safe in scheduler).

**Frontend**
4. `realtime.js` — module-level notification bus (`onNotification`), emits on
   `notifications.changed`, ignores it for `onConfig`. No change to config handling.
5. `useNotifications.js` — subscribes to the bus; refreshes (debounced 300ms) only when
   the pulse's `user_id` matches the signed-in user. Polling kept as fallback.

**Tests**
6. `NotificationTest` +3 tests (18 total): pulse job dispatched on notify; scheduled
   backup failure/success creates a `system` alert.
7. `realtime.test.js` +2 tests (8 total): pulse → bus; config snapshot does not leak to
   the notification bus.

---

## 4. Verification results

| Check | Result |
|---|---|
| Backend `NotificationTest` | **18/18 pass** (61 assertions) |
| Backup scheduled test (real mysqldump + notify) | **pass** |
| PHP lint on all changed files | clean |
| Frontend `vitest run` (full) | **29 files / 194 tests pass** |
| Frontend `npm run build` | **succeeds** (632 KB chunk warning = pre-existing documented constraint) |
| i18n keys (en / roman-ur / ur) | all `notif.*` / `topbar.*` / `common.*` present |
| DB target | `karachi_food_test` only (never `marcopolo_pos`) — confirmed |

---

## 5. Spec event-coverage matrix (VERIFY NOTIFICATION EVENTS)

| Spec event | Covered by | Notes |
|---|---|---|
| New sales | `sale` ✅ | branch-scoped |
| New purchases | `purchase` ✅ | branch-scoped |
| Low stock alerts | `low_stock` ✅ | global; deduped per unread |
| Out-of-stock alerts | `low_stock` ✅ | fires at 0 stock (below threshold); no duplicate type added |
| New orders | `sale` ✅ | order creation is the sale notification |
| Payment received | `payment` ✅ | customer + supplier |
| Pending payments | — ⚠️ | not a discrete event; surfaced by customer-udhaar reports, not a notification |
| Customer activities | `payment`/`sale` ✅ | credit sale + payment received cover customer events |
| Supplier activities | `payment`/`purchase` ✅ | supplier payment + purchase cover supplier events |
| Expense notifications | `expense` ✅ | branch-scoped |
| Branch activities | `register` ✅ | cash-register open/close is the branch activity; branch-scoped |
| Stock transfers | — ⚠️ | transfer tables exist; no transfer event/controller dispatches a notification (out of scope — no duplicate type created) |
| Employee activities | `user` ✅ | user created/updated |
| Important system alerts | `system` ✅ (**new**) | now produced by backup alerts |
| Backup / system status alerts | `system` ✅ (**new**) | scheduled backup success/failure |

> ⚠️ items are **documented, not implemented**: the spec's directive is to restore
> existing functionality without creating duplicate systems. Pending-payments and
> stock-transfers are report/domain concerns without a distinct notification event in
> the current architecture; adding them would introduce new (duplicative) types. They
> are listed here as recommendations, not gaps in the restored system.

---

## 6. Performance, security & correctness (audit findings)

- **Efficient queries:** notification reads use composite indexes `(user_id, read_at)`
  and `(user_id, created_at)`; the unread count is a single indexed COUNT. No N+1 in
  the list endpoint (paginated, serialized).
- **No blocking on the hot path:** the realtime pulse is **queued**, so creating a
  notification during a sale never waits on the fan-out HTTP call.
- **Tenant / branch isolation:** notifications are per-user rows; `notifyRole` scopes to
  a branch when given one; `authorizeOwn` returns 403 for another user's notification;
  `notifyAdmins` targets active `admin` users only. The pulse is content-free, so no
  sensitive title/message crosses the shared channel.
- **No duplicates:** dedupe is per (user, type, unread, `data.dedupe_key`); the pulse is
  emitted only for a genuinely new row.
- **No sensitive exposure:** the realtime pulse carries only `user_id`. The frontend
  re-fetches its own count; it never receives another user's notification content.
- **Language:** all notification UI strings are present in en / roman-ur / ur; no
  user-generated text is injected as HTML (React escapes by default).
- **Caching:** the unread count is not cached — deliberate: it is a cheap indexed COUNT
  and must be fresh; the realtime pulse makes it fresh on change, polling covers drift.

---

## 7. Pre-existing environmental note (not caused by this work)

The backend **full** suite has an intermittent failure: a test that globs the migrations
directory can transiently see a not-yet-fully-written migration file (a performance-
indexes migration was being added concurrently), surfacing as
`FileNotFoundException .../2026_12_16_000001_add_performance_indexes.php`. This is
documented in memory (`backend-full-suite-schema-instability`) and matches the
`audit_*.log` evidence. The dedicated `karachi_food_test` DB migrates cleanly via
`migrate:fresh`; the notification suite is unaffected. The full suite should be re-run
once no migration files are being added concurrently.

---

## 8. How to run / verify

```bash
# Backend notification suite (targets karachi_food_test only)
cd C:\Projects\backend
php artisan test --filter=NotificationTest

# Frontend
cd C:\Projects\pos-dashboard
npx vitest run
npm run build
```

Realtime fan-out (optional, for instant bell updates): `cd server && npm install && npm start`
(port 6001). If it is not running, or no queue worker is running, the 30s polling still
delivers updates — nothing is lost, only delayed.
