# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

```text
php artisan test --compact tests/Feature/Ulip/UlipTgsarathiGatewayTest.php tests/Feature/Ulip/UlipSarathiLookupTest.php tests/Feature/Ulip/UlipSarathiGatewayTest.php tests/Feature/Ulip/UlipFeatureVisibilityTest.php tests/Unit/Ulip/UlipNormalizersTest.php
→ 47 passed, 283 assertions

php artisan test --compact tests/Feature/Ulip tests/Unit/Ulip
→ 117 passed, 1 failed
```

One existing Inertia page test failed in this local run because `Http::preventStrayRequests()` blocked an SSR request to `http://127.0.0.1:5173/__inertia_ssr`. That failure is unrelated to TGSARATHI_01.

Covered: MCA_03/04/05, GST_01, EWAYBILL_01, SARATHI_01/02, TGSARATHI_01 XML mapping and Telangana licence lookup, UDYAM_01, E-Way Bill bilty lookup, Driver Master and Party Master driving-licence lookup, Udyam company and party lookup, token cache reuse, expired/missing token refresh, invalid credentials, provider errors and no-data, validation, disabled/unimplemented APIs, purpose fail-closed, dispatch uncertain/timeout, auth audit without secrets, retention archive floor, catalogue-only APIs remaining non-executable, catalogue toggle, MCA Search + CRM add-to-lead + duplicate CIN, production CRM/GST/E-Way Bill/SARATHI/Udyam gates, RBAC denial, missing credentials, production transport gate, host/endpoint allowlist, SOCKS5 proxy success and failure without direct fallback, ULIP feature visibility.

## Not claimed

Live staging/production ULIP provider calls. Mock/faked HTTP tests are not live ULIP certification. Live sandbox verification requires authorized credentials and the whitelisted AWS connection.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Full application regression is recorded with the delivery commit after Pint, Larastan, Pest, frontend checks, Playwright, and dependency audits.
