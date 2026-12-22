# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

```text
php artisan test --compact tests/Unit/Ulip
→ Unit ULIP coverage includes CIN/DIN/nullish, E-Challan envelope, VAHAN/04 envelope helpers, VAHAN/05 chassis and engine formats, and TGVAHAN/01 XML helpers.
```

ECHALLAN_01 Feature coverage is in `tests/Feature/Ulip/UlipEchallanGatewayTest.php` with `Http::fake`. Workspace Fetch Details HTTP coverage, including saved challan upsert and failure retention, is in `tests/Feature/Ulip/UlipEchallanLookupTest.php`. Unit coverage for the official envelope, vehicle-number rule, and code `305` is in `tests/Unit/Ulip/EchallanResponseSupportTest.php`. VAHAN_04 and VAHAN_05 Feature coverage is in `tests/Feature/Ulip/UlipVahanGatewayTest.php` and `tests/Feature/Ulip/UlipVahanLookupTest.php`. Truck Create document registration coverage, including VAHAN/05 chassis lookup save, is in `tests/Feature/Ulip/UlipVahanVehicleDocumentCreateTest.php`. Unit coverage for the official VAHAN/04 envelope, date mapping, and `NO_DATA_FOUND` is in `tests/Unit/Ulip/VahanResponseSupportTest.php`. TGVAHAN_01 Feature coverage is in `tests/Feature/Ulip/UlipTgvahanGatewayTest.php` and `tests/Feature/Ulip/UlipTgvahanLookupTest.php`. Truck Create Telangana document registration coverage is in `tests/Feature/Ulip/UlipTgvahanVehicleDocumentCreateTest.php`. Unit coverage for the official TGVAHAN/01 XML envelope, date mapping, and `No data found` is in `tests/Unit/Ulip/TgvahanResponseSupportTest.php`. Truck Create Fetch Details routing by `TG` prefix, automatic truck-field fill, document selection, and truck-number reset are React UI behaviour and are not covered by Pest. Vehicle Documents Register remaps those dates in the React form when Document Type changes after fetch; that UI behaviour is not covered by Pest. The local Feature suite may still depend on a reachable disposable test database.

Covered by the added cases: official 5–11 alphanumeric validation (including `KL150000`), `Pending_data` / `Disposed_data` mapping, official snake_case fields including `dl_no` and `court_address`, code `305` no-data, official invalid-format message, disabled API, provider timeout, 401/403 retry, workspace denial, and production purpose gate. Remaining pending catalogue APIs stay non-executable. Existing MCA_03/04/05 and GST_01 coverage remains.

## Not claimed

Full live staging certification for TGVAHAN_01, VAHAN_04, VAHAN_05, ECHALLAN_01, GST_01, or MCA. A local staging call of VAHAN_04 for `TN28AQ3165` returned the official RC payload through `UlipService`. That single call is not production certification. Mock/faked HTTP tests are not live ULIP certification.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Full application regression is recorded with the delivery commit after Pint, Larastan, Pest, frontend checks, Playwright, and dependency audits.
