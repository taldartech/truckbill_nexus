# ULIP Developer Guide — Adding an API

A new provider API should require **adapter + registration + validation/mapping + workflow integration + tests**. Do not change the gateway, authentication, or audit services for ordinary API work.

## Steps

1. **Adapter** — implement `UlipApiAdapter` under `app/Domains/Ulip/Adapters/…`
    - `validate()`, `buildPayload()`, `endpointPath()`, `parseResponse()`
2. **Register** — add the adapter class in `UlipServiceProvider` (and catalogue seeder entry if new code).
3. **Catalogue** — ensure `ulip_apis` has code, category, `implementation_status=implemented`, `approved_purposes`, `is_enabled` policy.
4. **Permissions** — reuse existing RBAC (`PermissionCodes::INTERNAL_ULIP_*`) or introduce a focused permission when a customer-facing API needs one.
5. **Workflow** — wire the calling controller/service to `UlipGateway::execute()` with an approved purpose.
6. **Tests** — feature coverage for success, no-data, validation reject, purpose deny, disabled API; use testing mock transport or an explicit fake binding.

## Do not

- Add quota / commercial allowance tables.
- Add per-API permission tables for speculative future APIs.
- Store full ULIP response bodies or secrets in audit rows.
- Introduce runtime environment switches or force-mock flags.
- Enable production CRM MCA actions without `ULIP_MCA_CRM_PURPOSE_ENABLED`.

## Local verification

```bash
php artisan test --compact tests/Feature/Ulip tests/Unit/Ulip
```

Staging/live verification requires real credentials and approved IP allowlisting — do not claim it from mock runs.
