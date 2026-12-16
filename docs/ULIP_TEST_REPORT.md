# ULIP Test Report

**Date:** 2026-12-17  
**Transport:** Mock (`ULIP_FORCE_MOCK` / testing)  
**Live staging:** Not executed (ULIP-CRED)

## Automated

| Suite                                    | Result                                                                                                                                                                  |
| ---------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `tests/Unit/Ulip` + `tests/Feature/Ulip` | **18 passed** (63 assertions) — verified 2026-12-17                                                                                                                     |
| Covered                                  | Normalizers, gateway success/no-data/validation/disabled/unimplemented/quota, admin MCA search, Owner/branch rejection, add-to-lead, production CRM gate, duplicate CIN |

## Browser (mock transport, Super Admin)

| Surface                         | Result                          | Evidence                                  |
| ------------------------------- | ------------------------------- | ----------------------------------------- |
| `/admin/ulip` dashboard         | Pass — 16 APIs / 3 enabled      | `docs/assets/ulip-dashboard.png`          |
| MCA Search MCA_03 company       | Pass — mock company returned    | `docs/assets/ulip-mca-search-company.png` |
| API Catalogue                   | Pass — all 16 codes; MCA On     | Observed 2026-12-17                       |
| Lead Verify CIN / directors DIN | Feature-tested; show UI present | —                                         |

## Certification levels

| Level                                     | Status                                        |
| ----------------------------------------- | --------------------------------------------- |
| Implementation verified (automated, mock) | **Yes**                                       |
| Browser verified (mock)                   | **Yes** (dashboard, MCA_03 search, catalogue) |
| Live staging verified                     | **No** (credentials/IP)                       |
| Production authorized                     | **No**                                        |
| Production deployment verified            | **No**                                        |

Do not elevate certification without corresponding evidence.
