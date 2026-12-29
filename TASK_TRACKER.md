# TASK_TRACKER.md — Granular task-by-task status

> Root CLAUDE.md lists this as part of the session-continuity manual. It did not
> exist in the repo; created 2026-12-29. Tracked work is the Universal Module
> Registration & Activation assignment. Status: COMPLETE / PARTIALLY COMPLETE /
> BLOCKED / NOT IMPLEMENTED.

## Universal module registration & activation (2026-12-29) — COMPLETE

| # | Task | Status | Notes |
|---|------|--------|-------|
| 1 | Sync backend `BusinessType` and frontend `BUSINESS_MODULES` definitions | COMPLETE | grocery gained `batches/wastage/expiry_alerts/delivery`; restaurant gained `wastage`; dead `warranty` label removed |
| 2 | Module activation interface in Settings UI | COMPLETE | `BusinessModules` panel, checkbox per catalog module, immediate `reload()` |
| 3 | Use existing `module_overrides` mechanism | COMPLETE | validated, business-scoped merge; fixed "Array to string conversion" bug |
| 4 | Activation updates sidebar, routes, backend API, module visibility, config snapshot, realtime | COMPLETE | `module_catalog` in snapshot; `module_overrides` flows through `SettingObserver` → realtime fan-out |
| 5 | Fix missing Grocery/Restaurant module-map entries | COMPLETE | maps synced both sides |
| 6 | `advance_orders`, `bulk_menus`, `expiry_alerts` functional integrations | COMPLETE | advance gated + button gated; bulk_menus full CRUD + nav + route; expiry_alerts wired in `SendVerticalAlerts` |
| 7 | Warranty registration + Electronics implementation | COMPLETE | dead `warranty` label removed; `electronics_store` covers warranties (no standalone module needed) |
| 8 | Protect batch APIs with correct module middleware, preserve Medical batch functionality | COMPLETE | 6 routes `module:batches`; Medical 201 / restaurant 403 test |
| 9 | Module activation business-specific, no cross-vertical leakage | COMPLETE | overrides keyed by active type; unknown keys rejected |
| 10 | Wizard + BusinessTypeSelector use the same authoritative module config | COMPLETE | both read `module_catalog` from the snapshot |
| T | Backend tests | COMPLETE | ModuleGatingTest 11/53; BatchSerialTest 6/21; full suite 983/9921 |
| T | Frontend tests | COMPLETE | 365 passed (59 files); `moduleActivation.test.jsx` 2/2, 5/5 deterministic after root-causing a query-scope flake |
| T | Production build | COMPLETE | green (`index-DhCAhX5y.js` 566.50 kB) |

## Known limitations / open (not blocking)

- `variant_matrix` remains garments-scoped by design (Retail uses the per-product
  variant editor).
- `advance_orders` depends on the `events` module (an event is what gets advanced).
- No migration added — the module system reuses `settings` JSON columns.
