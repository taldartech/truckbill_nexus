# ULIP Developer Guide

## Adding an API adapter

1. Implement `App\Domains\Ulip\Contracts\UlipApiAdapter` (see `Mca03CompanyAdapter`).
2. Register adapter class in `AppServiceProvider` / ULIP registry bootstrap.
3. Add catalogue row in `UlipApiCatalogueSeeder` with `implementation_status` = `implemented`.
4. Cover validation, no-data envelopes, and gateway execution in `tests/Feature/Ulip`.

## Gateway execution

```php
$context = app(UlipAdminContextFactory::class)->forInternalAdmin($user, 'internal_staging_test');
$result = app(UlipGateway::class)->execute($context, 'MCA_03', ['cin' => $cin]);
```

## Admin UI

- Controllers: `app/Http/Controllers/Admin/Ulip/`
- Pages: `resources/js/pages/admin/ulip/`
- Permissions: `PermissionCodes::INTERNAL_ULIP_*`

## MCA reference

Adapters: `app/Domains/Ulip/Adapters/Mca/`

Mock transport: `MockUlipTransport` for CI and local mock environment.
