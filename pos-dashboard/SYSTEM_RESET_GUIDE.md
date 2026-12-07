# System Reset Guide

Safe, audited, Super-Owner-only reset of MarcoPolo POS data.

## Location

Administration → System Management → **System Reset** · route `/admin/system-reset`.

Only the **Super Owner** can open this page or call its APIs. Any other role is
redirected away and the backend rejects the request.

## The three reset options

| Option | Key           | Deletes                                                                                      | Preserves |
| ------ | ------------- | -------------------------------------------------------------------------------------------- | --------- |
| A      | `transactions`| sales, purchases, returns, payments, expenses, stock movements, cash register, orders, reservations, business transactions | business config, users, roles, products, categories, settings |
| B      | `business`    | products, categories, customers, suppliers, inventory, warehouses, and all related transactions | Super Owner account, platform security config, core settings |
| C      | `complete`    | everything business (products, contacts, employees, inventory, warehouses, sales, purchases, finance, orders, reservations, documents, demo data, operational settings) | Super Owner account, core config, DB structure, auth, security, backup config |

Source code, database tables, migrations and application files are **never**
deleted. The only Super Owner account is **never** deleted.

## Safety flow (mandatory before any reset)

1. Show exactly what will be deleted (record counts).
2. Show the number of affected records.
3. Create an automatic **full safety backup**.
4. Verify the backup is valid.
5. Require explicit confirmation.
6. Require the administrator to type `RESET`.
7. Require Super Owner authentication.
8. Execute the reset safely (inside a DB transaction where possible).
9. Record the operation in the audit log.

If the backup creation or verification fails, the reset is **aborted** and no
data is touched. A reset is never performed silently.

## API contract (backend must implement)

```
GET  /admin/system-reset/preview
     → { data: {
         transactions: { sales: n, purchases: n, ... },
         business:     { products: n, categories: n, ... },
         complete:     { products: n, customers: n, ... },
         total: n
       } }

POST /admin/system-reset
     { option: 'transactions'|'business'|'complete', confirm: 'RESET' }
     → 200 { message, data: { safety_backup_id, deleted: {...} } }
     → 403 if not Super Owner · 422 if confirm !== 'RESET' · 500 aborted if safety backup failed
```

## Recovery

Every reset leaves a verified safety backup in the Backup & Restore module, so
the pre-reset state can always be restored.
