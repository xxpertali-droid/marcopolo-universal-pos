# production-prep — Production deployment preparation (Namecheap Stellar)

**Status:** prepared, **not deployed**. Start with `PRODUCTION_READINESS_AUDIT.md`.

| File | Purpose |
|---|---|
| `PRODUCTION_READINESS_AUDIT.md` | Verification of the 17 production-readiness items, findings, fixes, test results |
| `UPLOAD_MANIFEST.md` | Exact include/exclude manifest + final server folder structure |
| `DEPLOYMENT_INSTRUCTIONS.md` | Phases 1–10 runbook (ends at Phase 10; nothing deployed) |
| `env/backend.env.production.example` | Server `.env` template (fill in on the server) |
| `env/frontend.env.production.example` | Build-time env template (`.env.production`) |
| `scripts/build-release.ps1` | Builds + validates `backend-production.zip` and `frontend-production.zip` |
| `packages/RELEASE_INFO.txt` | What is in `packages/` right now |

## Packages currently in `packages/`

- `backend-production.zip` — **clean, validated** production build (domain-independent).
- `frontend-production.STALE-localhost-URL.zip` — **DO NOT UPLOAD** (Dec-31 build with `127.0.0.1:8001` baked in).
- Run `scripts/build-release.ps1 -ApiDomain api.YOURDOMAIN.com -AppDomain YOURDOMAIN.com`
  to build the real frontend package (it overwrites both packages with fresh validated builds).

## Older / draft files (superseded)

- `PRODUCTION_PACKAGE_MANIFEST.md` — Phase-1 draft manifest (same day). It is superseded
  by `UPLOAD_MANIFEST.md`; differences: the final manifest excludes `backend/server/`
  (the Node realtime server cannot run on shared hosting — realtime is disabled),
  excludes `backend/.env.example` (template lives in `env/`), and excludes
  `app/Console/Commands/EnrichDemoData.php` (it references the excluded Demo seeders).
- `backend/DEPLOYMENT_PLAN.md` (Dec 6), `packages/DEPLOYMENT_CHECKLIST.md` (Dec 6) —
  kept for history; prefer the documents in this folder. The Dec-5/6 staging snapshots
  (`production-prep/backend/`, `production-prep/frontend/`) were removed.
