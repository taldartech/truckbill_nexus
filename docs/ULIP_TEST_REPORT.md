# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

```text
php artisan test --compact tests/Unit/Ulip
→ Unit ULIP coverage includes CIN/DIN/nullish, E-Challan envelope, and VAHAN/04 envelope helpers.
```

ECHALLAN_01 Feature coverage is in `tests/Feature/Ulip/UlipEchallanGatewayTest.php` with `Http::fake`. Workspace Fetch Details HTTP coverage, including saved challan upsert and failure retention, is in `tests/Feature/Ulip/UlipEchallanLookupTest.php`. Unit coverage for the official envelope, vehicle-number rule, and code `305` is in `tests/Unit/Ulip/EchallanResponseSupportTest.php`. VAHAN_04 Feature coverage is in `tests/Feature/Ulip/UlipVahanGatewayTest.php` and `tests/Feature/Ulip/UlipVahanLookupTest.php`. Truck Create document registration coverage is in `tests/Feature/Ulip/UlipVahanVehicleDocumentCreateTest.php`. Unit coverage for the official VAHAN/04 envelope, date mapping, and `NO_DATA_FOUND` is in `tests/Unit/Ulip/VahanResponseSupportTest.php`. Vehicle Documents Register remaps those dates in the React form when Document Type changes after fetch; that UI behaviour is not covered by Pest. The local Feature suite was not re-run in this environment because the PHP PostgreSQL driver is disabled and disposable test databases were not reachable.

Covered by the added cases: official 5–11 alphanumeric validation (including `KL150000`), `Pending_data` / `Disposed_data` mapping, official snake_case fields including `dl_no` and `court_address`, code `305` no-data, official invalid-format message, disabled API, provider timeout, 401/403 retry, workspace denial, and production purpose gate. Remaining pending catalogue APIs stay non-executable. Existing MCA_03/04/05 and GST_01 coverage remains.

## Not claimed

Full live staging certification for VAHAN_04, ECHALLAN_01, GST_01, or MCA. A local staging call of VAHAN_04 for `TN28AQ3165` returned the official RC payload through `UlipService`. That single call is not production certification. Mock/faked HTTP tests are not live ULIP certification.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Full application regression is recorded with the delivery commit after Pint, Larastan, Pest, frontend checks, Playwright, and dependency audits.
