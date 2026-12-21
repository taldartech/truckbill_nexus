# ULIP Simplification — Test Report

**Transport under test:** Faked ULIP HTTP (`Http::fake`) in Pest. Production `UlipService` never returns mock provider data.  
**Code:** `app/Domains/Ulip/UlipService.php`

## Automated results

```text
NEXUS_TEST_DB_PORT=5433 php artisan test --parallel tests/Feature/Ulip
→ 139 passed, 656 assertions

NEXUS_TEST_DB_PORT=5433 php artisan test --parallel tests/Unit/Ulip
→ 13 passed, 65 assertions
```

The earlier incoming-branch report recorded 117 passed and 1 failed because an Inertia SSR request was treated as a stray ULIP HTTP call. `UlipAdminMcaTest` now disables SSR for that page check.

Covered: MCA_03/04/05, GST_01, EWAYBILL_01, SARATHI_01/02, TGSARATHI_01 XML mapping and Telangana licence lookup, UDYAM_01, E-Way Bill bilty lookup, Driver Master and Party Master driving-licence lookup, Udyam company and party lookup, token cache reuse, expired/missing token refresh, invalid credentials, provider errors and no-data, validation, disabled/unimplemented APIs, purpose fail-closed, dispatch uncertain/timeout, auth audit without secrets, retention archive floor, catalogue-only APIs remaining non-executable, catalogue toggle, MCA Search + CRM add-to-lead + duplicate CIN, production CRM/GST/E-Way Bill/SARATHI/Udyam gates, RBAC denial, missing credentials, production transport gate, host/endpoint allowlist, SOCKS5 proxy success and failure without direct fallback, ULIP feature visibility.

Full application Pest after the merge corrections:

```text
NEXUS_TEST_DB_PORT=5433 php artisan test --parallel --exclude-group=concurrency --compact
→ 2515 passed, 3 skipped, 27120 assertions

NEXUS_TEST_DB_PORT=5433 php artisan test --group=concurrency --compact
→ 19 passed, 136 assertions
```

## Not claimed

Live staging/production ULIP provider calls. Mock/faked HTTP tests are not live ULIP certification. Live sandbox verification requires authorized credentials and the whitelisted AWS connection.

## Environmental notes

- Automated tests do not require an SSH tunnel.
- Local browser QA with `ULIP_ENABLED=true` and a seeded catalogue showed Driver, Party, quick-create, bilty E-Way Bill, and company Udyam lookup controls. Live fetches returned the configured-proxy error because the local SSH tunnel was not running. Form dates and company fields were left unchanged.
- Local Pint, Larastan, frontend check/types/build, npm audit, and Composer audit passed after the merge corrections. GitHub Actions timing for the optimized workflow is pending Product Owner publication of `development`.
