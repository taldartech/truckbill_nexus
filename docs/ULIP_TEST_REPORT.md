# ULIP Test Report

**Date:** 2026-12-17  
**Transport:** Mock (`ULIP_FORCE_MOCK` / testing)  
**Live staging:** Not executed (ULIP-CRED)  
**Hardening review of commits:** `c8eb6ef0` → `0e177063`, fixes through `8898c8f7`

## Automated

| Suite / command                                                                   | Result                                                                                                                                                        |
| --------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `php artisan test --compact tests/Feature/Ulip tests/Unit/Ulip`                   | **29 passed** (94 assertions)                                                                                                                                 |
| `php artisan test --compact tests/Feature/Ulip tests/Unit/Ulip tests/Feature/Crm` | **31 passed** (139 assertions)                                                                                                                                |
| PHPStan on hardened ULIP paths                                                    | **0 errors**                                                                                                                                                  |
| Full-app PHPStan                                                                  | Pre-existing non-ULIP errors remain                                                                                                                           |
| `npm run check` / `types:check` / `build`                                         | Pass (1 pre-existing eslint unused-import warning)                                                                                                            |
| `vendor/bin/pest --compact --parallel`                                            | Failed — shared `nexus_test` TRUNCATE privilege conflicts under workers (not ULIP-specific)                                                                   |
| Full sequential Pest (~2.2k)                                                      | Not finished in local hardening window — rely on CI for complete app gate                                                                                     |
| Playwright favicon smoke                                                          | Failed local demo login (password env mismatch; unrelated to ULIP)                                                                                            |
| Covered ULIP                                                                      | Dispatch uncertain/timeout, purpose deny-by-default, API-specific deny, mid-period quota, upsert, retention, synthetic handover, transport isolation, MCA/CRM |

## Browser (mock transport, Super Admin) — hardening pass

| Surface                 | Result                                     | Evidence                                       |
| ----------------------- | ------------------------------------------ | ---------------------------------------------- |
| `/admin/ulip` dashboard | Pass — metrics + recent requests           | `docs/assets/ulip-hardening-dashboard.png`     |
| API Catalogue           | Pass — 16 APIs; MCA On; others Off         | `docs/assets/ulip-hardening-catalogue.png`     |
| Access & Limits         | Pass — per-API allow + limit fields        | `docs/assets/ulip-hardening-access.png`        |
| API Usage               | Pass — filters + dispatched/success counts | `docs/assets/ulip-hardening-usage.png`         |
| Request Logs            | Pass — pagination; masked CIN              | `docs/assets/ulip-hardening-logs.png`          |
| Settings                | Pass — no credentials; purpose labels      | `docs/assets/ulip-hardening-settings.png`      |
| Staging Probe           | Pass — MCA_03 success                      | `docs/assets/ulip-hardening-probe.png`         |
| MCA Company Search      | Pass — company + Add to Lead control       | `docs/assets/ulip-hardening-mca-company.png`   |
| MCA Company Directors   | Pass — directors list                      | `docs/assets/ulip-hardening-mca-directors.png` |
| MCA Director Search     | Pass — director result                     | `docs/assets/ulip-hardening-mca-director.png`  |

## Requirement compliance matrix (foundation)

| Requirement                          | Status            | Notes                                                     |
| ------------------------------------ | ----------------- | --------------------------------------------------------- |
| Gateway lifecycle                    | Compliant         | Dispatch initiation before transport; uncertain retained  |
| API adapters MCA_03/04/05            | Mock-verified     | Live staging Pending                                      |
| Authentication + token lock          | Compliant         | Lock ≥ HTTP timeout; token validated before success audit |
| Access control (RBAC + API-specific) | Compliant         | Category + per-API allow flags                            |
| Purpose authorization                | Compliant         | Fail-closed; no substring CRM matching                    |
| Quota reservation + mid-period       | Compliant         | Always-increment; durable seed; PG upsert                 |
| Usage counters                       | Compliant         | Concurrent-safe upsert                                    |
| API request audit                    | Compliant         | `dispatch_state`, correlation, masked ids                 |
| Retention ≥ 1 year                   | Compliant         | Config clamp + scheduled archive                          |
| Transport isolation                  | Compliant         | HTTPS allowlist; mock≠production                          |
| Internal Admin pages                 | Browser-pass      | All implemented pages exercised                           |
| CRM CIN / add-to-lead                | Mock-verified     | Production purpose gate tested                            |
| Developer handover (synthetic)       | Compliant         | `SYNTH_01` adapter without gateway changes                |
| Live staging / production            | **Not certified** | ULIP-CRED / IP whitelist                                  |

## Certification levels

| Level                                     | Status                                                 |
| ----------------------------------------- | ------------------------------------------------------ |
| Implementation verified (automated, mock) | **Yes**                                                |
| Browser verified (mock)                   | **Yes** (all implemented ULIP pages)                   |
| Live staging verified                     | **No** (credentials/IP)                                |
| Production authorized                     | **No**                                                 |
| Production deployment verified            | **No**                                                 |
| Ready for remaining-13 adapter handover   | **Yes** (mock foundation hardened; live still Pending) |

Do not elevate staging/production certification without corresponding evidence.
