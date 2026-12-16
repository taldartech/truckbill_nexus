# ULIP Developer Guide

**Audience:** Developers implementing the remaining ULIP API adapters  
**Foundation hardening baseline:** commits `6fe449e2` … `81201b28` (post-`0e177063`)

## Adding an API adapter (checklist)

Adding a new API must **not** require changes to `UlipGateway`, authentication, quota, or audit services.

1. **Catalogue registration** — add/update row in `UlipApiCatalogueSeeder` (`implementation_status=implemented`, `is_enabled` only for authorized envs, explicit `approved_purposes` list — never empty).
2. **Adapter class** — implement `App\Domains\Ulip\Contracts\UlipApiAdapter`.
3. **Register adapter** — append class to `UlipServiceProvider` registry `registerAdapters([...])`.
4. **Request validation** — normalize identifiers; throw `InvalidArgumentException` for bad input (gateway maps to non-dispatched reject).
5. **Response normalization** — return `UlipAdapterResult`; filter via `permittedResponseFields()`.
6. **Permissions / purposes** — configure catalogue purposes + optional `ulip_api_permissions` rows; do not rely on category MCA permission alone for non-MCA APIs.
7. **Tests** — unit/feature coverage for validation, no-data, success, purpose deny, quota, and gateway path.
8. **Business UI** — only when Product Owner authorizes the surface; gateway remains shared.

### Worked example (synthetic — tests only)

`tests/Unit/Ulip/SyntheticHandoverAdapter.php` (`SYNTH_01`) proves handover:

- Register catalogue row for `SYNTH_01`.
- `$registry->registerAdapters([SyntheticHandoverAdapter::class])`.
- Execute via `UlipGateway` with a bound transport.
- No edits to gateway / auth / quota / audit classes.

Do **not** ship `SYNTH_01` in production catalogue.

## Gateway execution

```php
$context = app(UlipAdminContextFactory::class)->forInternalAdmin($user, 'internal_staging_test');
$result = app(UlipGateway::class)->execute($context, 'MCA_03', ['cin' => $cin]);
```

### Dispatch lifecycle (read-only for adapter authors)

`prepared → quota_reserved → dispatch_initiated → response_received|dispatch_uncertain → completed`

- Dispatch is marked **before** the HTTP call returns.
- Timeouts / connection loss after initiation → `uncertain`; quota **retained**.
- Quota is released only when it is confirmed the request was never dispatched.

## Mandatory regression tests for each new adapter

- Validation reject (not dispatched).
- Happy path success (dispatched + usage + audit).
- Provider no-data envelope when applicable.
- Purpose missing/empty/unknown denied.
- API disabled / not implemented.
- Zero quota denied.
- Sensitive fields absent from permitted payload.
- No credentials/tokens in audit `sanitized_message`.

## Admin UI

- Controllers: `app/Http/Controllers/Admin/Ulip/`
- Pages: `resources/js/pages/admin/ulip/`
- Permissions: `PermissionCodes::INTERNAL_ULIP_*`

## MCA reference

Adapters: `app/Domains/Ulip/Adapters/Mca/`  
Mock transport: `MockUlipTransport` for CI and local mock environment.

## Staging deployment checklist (live — not yet certified)

1. India-based deployment region approved.
2. Fixed outbound public IP confirmed and whitelisted by ULIP.
3. Credentials in deployment secrets only (`ULIP_USERNAME` / `ULIP_PASSWORD`).
4. `ULIP_ENVIRONMENT=staging`, `ULIP_FORCE_MOCK=false`, `ULIP_PRODUCTION_ENABLED=false`.
5. Confirm staging base URL from ULIP (do not invent hostname resolution).
6. Auth login succeeds; token cached in Redis under staging namespace.
7. MCA_03 / MCA_04 / MCA_05 contract checks with sanitized evidence.
8. Submit ULIP staging test report externally.
9. Never commit credentials, raw PII, or bearer tokens.
