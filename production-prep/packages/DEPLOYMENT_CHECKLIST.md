# MarcoPolo POS — Deployment Checklist (migrations & seeding)

> Run on the server inside `~/marcopolo/backend` via cPanel Terminal / SSH.
> **Never** use `migrate:fresh` / `migrate:refresh` on production — they drop data.

## 0. Before migrating
- [ ] MySQL DB + user created in cPanel (ALL PRIVILEGES on the DB).
- [ ] `.env` created with the production `DB_*` values (fresh `APP_KEY`).
- [ ] Backend uploaded to `~/marcopolo/backend` (source + `vendor/`), NOT under `public_html`.
- [ ] `php` binary path noted (cPanel → Cron Jobs shows the interpreter).

## 1. Migrate (additive only)
```bash
cd ~/marcopolo/backend
php artisan migrate --force
php artisan migrate:status          # confirm all rows "Ran"
```

## 2. Seed (idempotent; safe to re-run)
```bash
php artisan db:seed --class=SettingSeeder        --force
php artisan db:seed --class=PaymentMethodSeeder  --force
php artisan db:seed --class=UserSeeder           --force
php artisan db:seed --class=BranchSeeder         --force
php artisan db:seed --class=RegisterSeeder       --force
php artisan db:seed --class=CategorySeeder       --force
php artisan db:seed --class=ProductSeeder        --force
php artisan db:seed --class=InventorySeeder      --force
php artisan db:seed --class=CustomerGroupSeeder  --force
php artisan db:seed --class=SupplierGroupSeeder  --force
php artisan db:seed --class=ExpenseCategorySeeder --force
php artisan db:seed --class=PosOrderSeeder       --force
php artisan db:seed --class=BusinessUnitSeeder   --force
# Guarantees exactly one super_owner (promotes the seeded admin, or creates one).
# Safe/idempotent: never demotes or removes an existing super owner.
php artisan db:seed --class=SuperOwnerSeeder     --force
# Demo catalog for all 9 business types (10 categories × 10 products each):
php artisan db:seed --class=BusinessCatalogSeeder --force
# OPTIONAL full demo dataset (orders/purchases/customers) — gated by demo_seeded:
# php artisan db:seed --class=DemoDataSeeder       --force
```

> **Super Owner & role hierarchy (new in this release):** the `users.role` ENUM now
> holds the full hierarchy `super_owner > admin > manager > staff > cashier >
> restaurant_owner > rider > customer`. `SuperOwnerSeeder` promotes the seeded
> `ADMIN_EMAIL` account to `super_owner` (or creates one). Only the super owner
> may change the global business type, reset demo data, change backup config and
> refresh exchange rates — enforced server-side (`RoleMiddleware` + controller
> checks), never by UI visibility alone.

## 3. Storage & cache
```bash
chmod -R 775 storage bootstrap/cache
php artisan storage:link            # public/storage -> storage/app/public (product images)
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## 4. Scheduled jobs (cPanel → Cron Jobs)
```
* * * * * /usr/local/bin/php /home/USERNAME/marcopolo/backend/artisan schedule:run >> /dev/null 2>&1
```
(Runs automatic daily/weekly/monthly backups, retention cleanup, exchange-rate refresh.)

## 5. Verify
- [ ] `php artisan migrate:status` → all "Ran".
- [ ] `php artisan tinker --execute="echo \App\Models\Setting::value('business_type');"` → a type.
- [ ] `php artisan tinker --execute="echo \App\Models\User::where('role','super_owner')->count();"` → `1`.
- [ ] `https://api.example.com/api/v1/settings` → 200 JSON.
- [ ] Log in as admin + cashier → token issued; POS loads; a sale saves.
- [ ] Two quick sales → distinct invoice numbers (`order_number` unique, no collision).
- [ ] Print a receipt at 58mm and 80mm → correct width; a restaurant/catering sale offers a KOT.
- [ ] Upload a product image → loads at `/storage/products/...`.
- [ ] Switch business type (super owner only) → only that type's catalog; an admin gets 403.
- [ ] Run a manual backup → file in `storage/app/backups`.

## 6. Rollback safety
- A failed migration can be rolled back one step with `php artisan migrate:rollback --step=1`
  (then fix and re-run `migrate`). Backups are always safe to re-run (idempotent).
- Before any manual intervention, take a cPanel full backup + an app backup.
