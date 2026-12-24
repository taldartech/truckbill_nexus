# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

Targeted ULIP coverage for this merge is recorded in `docs/PRs/24.md`. ECHALLAN_01 Feature coverage is in `tests/Feature/Ulip/UlipEchallanGatewayTest.php` with `Http::fake`. Workspace Fetch Details HTTP coverage, including saved challan upsert and failure retention, is in `tests/Feature/Ulip/UlipEchallanLookupTest.php`. Unit coverage for the official envelope, vehicle-number rule, and code `305` is in `tests/Unit/Ulip/EchallanResponseSupportTest.php`. VAHAN_04 and VAHAN_05 Feature coverage is in `tests/Feature/Ulip/UlipVahanGatewayTest.php` and `tests/Feature/Ulip/UlipVahanLookupTest.php`. TGVAHAN_01 Feature coverage is in `tests/Feature/Ulip/UlipTgvahanGatewayTest.php` and `tests/Feature/Ulip/UlipTgvahanLookupTest.php`.

Covered: MCA_03/04/05, GST_01, EWAYBILL_01, SARATHI_01/02, TGSARATHI_01, UDYAM_01, ECHALLAN_01, VAHAN_04/05, TGVAHAN_01, token cache reuse, provider errors and no-data, validation, disabled/unimplemented APIs, production purpose gates, RBAC denial, and ULIP feature visibility. Remaining pending catalogue APIs stay non-executable.

## Not claimed

Full live staging certification for TGVAHAN_01, VAHAN_04, VAHAN_05, ECHALLAN_01, GST_01, or MCA. A local staging call of VAHAN_04 for `TN28AQ3165` returned the official RC payload through `UlipService`. That single call is not production certification. Mock/faked HTTP tests are not live ULIP certification.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Local browser QA with `ULIP_ENABLED=true` and a seeded catalogue showed Driver, Party, quick-create, bilty E-Way Bill, and company Udyam lookup controls. Live fetches returned the configured-proxy error because the local SSH tunnel was not running. Form dates and company fields were left unchanged.
- Local Pint, Larastan, frontend check/types/build, npm audit, and Composer audit passed after the merge corrections. GitHub Actions timing for the optimized workflow is pending Product Owner publication of `development`.
