# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

```text
php artisan test --compact tests/Unit/Ulip
→ 10 passed
```

ECHALLAN_01 Feature coverage is in `tests/Feature/Ulip/UlipEchallanGatewayTest.php` with `Http::fake`. Workspace Fetch Details HTTP coverage, including saved challan upsert and failure retention, is in `tests/Feature/Ulip/UlipEchallanLookupTest.php`. Unit coverage for the official envelope, vehicle-number rule, and code `305` is in `tests/Unit/Ulip/EchallanResponseSupportTest.php`. The local Feature suite was not re-run in this environment because the PHP PostgreSQL driver is disabled and disposable test databases were not reachable.

Covered by the added cases: official 5–11 alphanumeric validation (including `KL150000`), `Pending_data` / `Disposed_data` mapping, official snake_case fields including `dl_no` and `court_address`, code `305` no-data, official invalid-format message, disabled API, provider timeout, 401/403 retry, workspace denial, and production purpose gate. Remaining pending catalogue APIs stay non-executable. Existing MCA_03/04/05 and GST_01 coverage remains.

## Not claimed

Live staging/production ULIP provider calls, including ECHALLAN_01. Mock/faked HTTP tests are not live ULIP certification. Live sandbox verification requires authorized credentials and the whitelisted AWS connection.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Full application regression is recorded with the delivery commit after Pint, Larastan, Pest, frontend checks, Playwright, and dependency audits.
