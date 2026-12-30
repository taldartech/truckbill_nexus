# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

Targeted ULIP coverage for this merge is recorded in `docs/PRs/24.md`. On 24 December 2026 the targeted parallel Pest files listed there passed, including ECHALLAN_01 gateway 10/40, lookup 6/48, and response-support unit 3/22. ECHALLAN_01 Feature coverage is in `tests/Feature/Ulip/UlipEchallanGatewayTest.php` with `Http::fake`. Workspace Fetch Details HTTP coverage, including saved challan upsert, failure retention, mismatch, and cross-company isolation, is in `tests/Feature/Ulip/UlipEchallanLookupTest.php`. Unit coverage for the official envelope, vehicle-number rule, and code `305` is in `tests/Unit/Ulip/EchallanResponseSupportTest.php`. VAHAN_04 and VAHAN_05 Feature coverage is in `tests/Feature/Ulip/UlipVahanGatewayTest.php` and `tests/Feature/Ulip/UlipVahanLookupTest.php`. TGVAHAN_01 Feature coverage is in `tests/Feature/Ulip/UlipTgvahanGatewayTest.php` and `tests/Feature/Ulip/UlipTgvahanLookupTest.php`.

Covered: MCA_03/04/05, GST_01, EWAYBILL_01, SARATHI_01/02, TGSARATHI_01, UDYAM_01, ECHALLAN_01, VAHAN_04/05, TGVAHAN_01, token cache reuse, provider errors and no-data, validation, disabled/unimplemented APIs, production purpose gates, RBAC denial, and ULIP feature visibility. FASTAG_01, FASTAG_02 and TOLL_01 coverage is recorded in `docs/ULIP_FASTAG_TOLL_INTEGRATION.md`. Unimplemented catalogue APIs stay non-executable.

## Not claimed

Full live staging certification for TGVAHAN_01, VAHAN_04, VAHAN_05, ECHALLAN_01, GST_01, or MCA. A local staging call of VAHAN_04 for `TN28AQ3165` returned the official RC payload through `UlipService`. That single call is not production certification. Mock/faked HTTP tests are not live ULIP certification.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Local browser QA with `ULIP_ENABLED=true` and a seeded catalogue showed Driver, Party, quick-create, bilty E-Way Bill, and company Udyam lookup controls. Live fetches returned the configured-proxy error because the local SSH tunnel was not running. Form dates and company fields were left unchanged.
- Local browser QA on 24 December 2026 opened Truck Master for `MH12MP2611` in Demo Logistics Alpha / Mumbai HO. The E-Challan card showed Fetch Details, an empty saved-record state, and later saved pending/disposed tables. Live E-Challan Fetch Details was not clicked.
- Local Pint, Larastan, frontend check/types/build, npm audit, and Composer audit passed after the merge corrections. GitHub Actions timing for the optimized workflow is pending Product Owner publication of `development`.
