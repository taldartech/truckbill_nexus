# ULIP Simplification — Test Report

**Date:** 2026-12-17  
**Transport under test:** Mock for Pest (`APP_ENV=testing`); local browser against live app (`APP_ENV` local → staging label)  
**Code baseline:** `46361349` … `2adbc4c7` (+ docs commit)

## Automated results

```text
php artisan test --compact tests/Feature/Ulip tests/Unit/Ulip
→ 26 passed
```

Also verified: `npm run types:check`, `npm run build`, `vendor/bin/pint --dirty`, migration `2026_12_17_060000_drop_ulip_quota_and_permission_tables`.

Covered: MCA_03/04/05, no-data, validation, disabled/unimplemented, purpose fail-closed, dispatch uncertain/timeout, auth audit without secrets, retention archive floor, synthetic adapter, catalogue toggle, MCA Search + CRM add-to-lead + duplicate CIN, production CRM gate, RBAC denial, missing-credentials unavailable outside mock, production transport gate.

## Browser verification (local Internal Team)

| Check                   | Result                                                                                    |
| ----------------------- | ----------------------------------------------------------------------------------------- |
| ULIP sidebar items      | MCA Search, API Catalogue, Request Logs only                                              |
| `/admin/ulip` redirect  | → `/admin/ulip/mca`                                                                       |
| `/admin/ulip/access`    | 404 (removed)                                                                             |
| MCA Search layout       | Company + Director search; no staging probe link                                          |
| MCA without credentials | Clear `authentication_failed` / “credentials are not configured”                          |
| API Catalogue           | All 16 codes; MCA enable/disable; pending APIs non-toggleable                             |
| Request Logs            | Totals + filters + sanitized register (screenshot `docs/assets/ulip-simplified-logs.png`) |

## Not claimed

Live staging/production ULIP provider calls (no local credentials / allowlisted IP in this pass).

## Environmental blockers

- Local `.env` had no `ULIP_USERNAME`/`ULIP_PASSWORD` — browser MCA happy-path against provider blocked; Pest mock coverage remains the automated substitute.
- Full application regression suite and Larastan not re-run end-to-end in this pass (ULIP-focused verification only).
- Unrelated Partload/docs working-tree changes left uncommitted.
