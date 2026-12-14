# CI #253 Recovery Register

**Remote main baseline:** `4c4242ab7d6e0ae5d4f7f67fcaa14b282088d55f`  
**CI run:** https://github.com/taldartech/truckbill_nexus/actions/runs/49191153417  
**Phase 11:** Not started · **Push:** None

## Root cause

MySQL job failed in `LocalDemoWorkspaceSeederTest` with:

`SQLSTATE[HY000]: General error: 3105 The value specified for generated column 'trips_company_lr_active_unique_ak' in table 'trips' is not allowed.`

`insertAlreadyArchivedClone()` used `$source->replicate()`, which copied MySQL SoftDeleteUniqueIndex VIRTUAL generated columns (`*_ak`) into the INSERT. MySQL rejects explicit values for generated columns.

PostgreSQL uses partial unique indexes and does not create those columns, so the same seeder path passed on PostgreSQL.

## Correction

- `SoftDeleteUniqueIndex::generatedColumnNames()` introspects MySQL (`EXTRA LIKE '%GENERATED%'`) and PostgreSQL (`attgenerated`) generated columns.
- Column names are read via `get_object_vars()` so Larastan accepts `DB::select` row shapes (`cbcadd8e`).
- `LocalDemoWorkspaceSeeder::insertAlreadyArchivedClone()` excludes those columns from `replicate()` / attributes before save.
- Active uniqueness constraints and generated columns are unchanged.
- Focused regression asserts archived Trip / Vehicle / BrokerInvoice / LorryReceipt clones exist and repeated seed stays idempotent.

## VehicleOperatingCostReconciliationTest (CI #252)

Re-ran on PostgreSQL `:5433` and MySQL `:3307`. Both passed with expected `period_km = 1000.0` and operating totals. No financial calculation change required for CI #253 recovery.

## Verification

| Suite                                    | PostgreSQL `:5433` | MySQL `:3307` |
| ---------------------------------------- | ------------------ | ------------- |
| `LocalDemoWorkspaceSeederTest`           | Pass               | Pass          |
| `VehicleOperatingCostReconciliationTest` | Pass               | Pass          |
| `DatabaseDialectCompatibilityTest`       | Pass               | Pass          |
| Combined focused                         | **11 passed**      | **11 passed** |
| Re-verify 14 Dec (seeder + op-cost only) | **7 passed**       | **7 passed**  |
