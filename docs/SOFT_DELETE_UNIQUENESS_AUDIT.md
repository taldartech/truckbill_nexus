# Soft-Delete Uniqueness Audit

**Date:** 18 December 2026  
**Branch:** `main`  
**Rule:** Business-level uniqueness must exclude soft-deleted records unless an explicitly documented business, compliance, or security requirement prohibits identifier reuse.

Governing guideline: `docs/engineering/CODING_STANDARDS.md` §5.1.  
Implementation helper: `App\Support\Database\SoftDeleteUniqueIndex`.

---

## Summary

| Metric                                                          |                                                                                                                  Count |
| --------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------: |
| SoftDeletes-capable models reviewed                             |                                                                                                                    ~96 |
| Tables with SoftDeleteUniqueIndex (active-only) after this work |                                                                                                                    60+ |
| Hard / `deleted_at`-composite uniqueness issues corrected       |                                                                                                                     17 |
| Documented exceptions (reuse prohibited or N/A)                 |                                                                                                                     14 |
| Modules verified already correct (no change)                    |                                                                                                      See § Verified OK |
| New / updated regression tests                                  | `SoftDeleteBusinessUniquenessReuseTest`, existing `BiltyNumberSoftDeleteReuseTest`, `DatabaseDialectCompatibilityTest` |

---

## Audit table

| Module                                  | Field / Constraint                                          | Existing Behaviour                                    | Issue Identified                                        | Correction                                                                                         | Test Status                             |
| --------------------------------------- | ----------------------------------------------------------- | ----------------------------------------------------- | ------------------------------------------------------- | -------------------------------------------------------------------------------------------------- | --------------------------------------- |
| Consignment / Bilty                     | `document_number_allocations` + LR number                   | Soft-delete left allocations active                   | Manual LR numbers blocked after soft-delete             | `DocumentNumberAllocator::releaseForAllocatedDocument` on LR soft-delete; orphan release migration | Pass (`BiltyNumberSoftDeleteReuseTest`) |
| OwnFleet route sibling LR               | LR allocation                                               | Soft-delete sibling LR did not release allocation     | Same as Bilty                                           | Release allocation in `OwnFleetRouteService::softDeleteSiblingLr`                                  | Covered via allocator path              |
| Masters / Vehicle                       | `vehicles (company_id, registration_number)`                | Hard UNIQUE                                           | Soft-deleted registration blocked reuse                 | SoftDeleteUniqueIndex `vehicles_company_registration_active_unique`                                | Pass                                    |
| Masters / Bank & Cash                   | `bank_cash_accounts (company_id, account_kind, name)`       | Hard UNIQUE; no app assert                            | Soft-deleted name blocked reuse                         | Active unique index + `BankCashAccountService::assertNameUnique`                                   | Pass                                    |
| Accounting / Cost centres               | `cost_centres` name + source                                | Hard UNIQUE; NULL-source manuals                      | Soft-deleted names/sources blocked                      | Active unique on name; active unique on source with `source_type/id IS NOT NULL`                   | Migration assert + dialect tests        |
| OwnFleet / Inventory                    | `stock_transfers` / `stock_adjustments` numbers             | Hard UNIQUE                                           | Soft-deleted numbers blocked                            | SoftDeleteUniqueIndex active unique                                                                | Migration + dialect                     |
| OwnFleet / Workshops                    | `workshops (company_id, code, deleted_at)`                  | `deleted_at` composite anti-pattern                   | PG NULLs distinct → active uniqueness weak              | SoftDeleteUniqueIndex                                                                              | Pass                                    |
| OwnFleet / Job cards                    | `job_cards (... deleted_at)`                                | Anti-pattern                                          | Same                                                    | SoftDeleteUniqueIndex                                                                              | Migration                               |
| OwnFleet / Maintenance                  | categories / tasks / records `... deleted_at`               | Anti-pattern                                          | Same                                                    | SoftDeleteUniqueIndex                                                                              | Migration                               |
| OwnFleet / Stores & parts               | `fleet_stores.store_code`, `spare_parts.part_code`          | App-only uniqueness                                   | Concurrent duplicates possible                          | SoftDeleteUniqueIndex                                                                              | Migration                               |
| OwnFleet / Vehicle doc types            | `vehicle_document_types.code`                               | App used `withTrashed()`                              | Soft-deleted codes blocked reuse                        | Active unique index; generateUniqueCode excludes trashed                                           | App fix                                 |
| Print / Calibration                     | `print_calibration_profiles (company_id, name)`             | Hard UNIQUE                                           | Soft-deleted name blocked                               | SoftDeleteUniqueIndex                                                                              | Migration                               |
| Party roles                             | `party_roles (party_id, role)`                              | Hard UNIQUE                                           | Soft-deleted role blocked re-add                        | SoftDeleteUniqueIndex                                                                              | Migration                               |
| Bank statement imports                  | content hash unique                                         | Hard UNIQUE                                           | Soft-deleted import blocked re-import                   | SoftDeleteUniqueIndex                                                                              | Migration                               |
| Company TDS periods                     | `(company_id, year, month)`                                 | Hard UNIQUE                                           | Soft-deleted period blocked recreate                    | SoftDeleteUniqueIndex                                                                              | Migration                               |
| Partload / Delivery Receipt             | DR number allocation                                        | Soft-delete did not release allocation                | Number reuse blocked                                    | Release on DR delete                                                                               | App fix                                 |
| Broker / Transporter voucher            | voucher allocation                                          | Allocation not bound / not released on hire cancel    | Number reuse blocked                                    | Bind `allocated_to_*`; release on unpaid voucher delete                                            | App fix                                 |
| Broker / Customer invoice               | invoice_number SoftDeleteUniqueIndex                        | Active-only unique; allocations never released        | Soft-delete reuse is **prohibited** (statutory)         | **Exception** — do not release allocations; document no reuse                                      | Documented                              |
| Accounting vouchers                     | SoftDeleteUniqueIndex                                       | Active-only                                           | Soft-delete of posted vouchers already restricted       | **Exception / protected by deletion rules** — keep active unique; do not enable casual reuse       | Documented                              |
| Identity / Users                        | `users.email` hard unique                                   | Blocks email reuse after soft-delete                  | Security identity                                       | **Exception** — email not reused                                                                   | Documented                              |
| RBAC                                    | `permissions.code`, `roles (domain, slug)`                  | Hard unique                                           | System catalogue                                        | **Exception**                                                                                      | Documented                              |
| Idempotency                             | linked bilty creation keys, webhook nonces, settlement keys | Hard unique                                           | Must never reuse                                        | **Exception**                                                                                      | Documented                              |
| Gateway / webhooks                      | `provider_event_id` etc.                                    | Hard unique                                           | Payment / security                                      | **Exception**                                                                                      | Documented                              |
| Support tickets                         | `ticket_number` hard unique                                 | Platform numbering                                    | Operational ticket IDs treated as non-reusable          | **Exception**                                                                                      | Documented                              |
| GST / TDS / ULIP catalogues             | versioned / system codes                                    | Hard unique                                           | Reference data                                          | **Exception**                                                                                      | Documented                              |
| Stations                                | name/code                                                   | Code removed historically; no business unique on name | N/A                                                     | Verified — no change                                                                               | OK                                      |
| Parties                                 | identity fields                                             | SoftDeletes + scoped queries                          | No company-wide name unique required                    | Verified — no change                                                                               | OK                                      |
| GL ledgers / account groups             | SoftDeleteUniqueIndex already                               | Correct                                               | None                                                    | Verified OK                                                                                        | OK                                      |
| Enquiries / Lorry Hires / Partload docs | SoftDeleteUniqueIndex already                               | Correct                                               | Allocation release gaps closed where soft-delete exists | Verified / partial app fixes                                                                       | OK                                      |
| Tyres / Batteries                       | SoftDeleteUniqueIndex already                               | Correct                                               | None                                                    | Verified OK                                                                                        | OK                                      |

---

## Documented exceptions (reuse prohibited)

1. **User email** (`users.email`) — security / authentication identity.
2. **Permission / role catalogue codes** — system RBAC identity.
3. **Broker / FTL / subscription invoice numbers** — statutory / commercial invoice identity; never release `document_number_allocations` for invoices; do not treat soft-deleted invoice numbers as free for reuse.
4. **Payment gateway / webhook provider event IDs** — idempotent security.
5. **Application idempotency keys** (linked bilty creation, settlements, delivery attempts) — concurrency / replay safety.
6. **Support ticket numbers** — platform case identity.
7. **GST rate (rate + version), TDS rule codes, ULIP API codes** — versioned / system reference data.
8. **CRM / support external linkage IDs** (`platform_ticket_id`, legacy CRM ids) — external system binding.
9. **Accounting voucher numbers** — financial audit trail; soft-delete of posted vouchers remains restricted by financial integrity services; do not implement casual number recycling workflows.
10. **Subscription invoice supplier FY numbers** — statutory billing.

Any new exception must be recorded here before shipping.

---

## Database migrations (this effort)

| Migration                                                                          | Purpose                                                                                                                                      |
| ---------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| `2026_12_18_124341_release_soft_deleted_lorry_receipt_document_number_allocations` | Orphan LR allocation cleanup                                                                                                                 |
| `2026_12_18_133907_convert_soft_delete_business_uniqueness_to_active_indexes`      | Vehicles, bank/cash, cost centres, stock, workshops, job cards, maintenance, print calibration, fleet stores, spare parts, vehicle doc types |
| `2026_12_18_134235_convert_remaining_soft_delete_uniqueness_indexes`               | Party roles, bank statement import hash, company TDS periods                                                                                 |

PostgreSQL: partial `UNIQUE ... WHERE deleted_at IS NULL` (+ optional extras).  
MySQL: VIRTUAL generated active keys via `SoftDeleteUniqueIndex`.

---

## Application-layer corrections

- `LorryReceiptService::softDelete` — release document allocations (prior).
- `OwnFleetRouteService::softDeleteSiblingLr` — release LR allocations.
- `PartloadDeliveryReceiptService::delete` — release DR allocations.
- `TransporterVoucherService` — bind allocation to voucher; release on unpaid voucher soft-delete.
- `BankCashAccountService` — active-only name uniqueness assertion.
- `VehicleDocumentTypeService::generateUniqueCode` — stop using `withTrashed()` for uniqueness.

---

## Modules verified without requiring changes

Chart of accounts (GL ledgers / account groups), tyre/battery serial uniqueness, fleet asset catalogues, enquiry/lorry hire SoftDeleteUniqueIndex surfaces, partload challan/inward/main challan active uniques, broker delivery/invoice line active uniques, RBAC assignment active uniques, subscription promo codes, owner catalogues / tyre layouts, CRM lead CIN active unique, document number allocation active uniques, trip route structure uniques.

---

## Historical integrity

- Soft-deleted rows keep immutable primary keys.
- Historical FKs (trips, bilty, invoices, vouchers) continue to reference original IDs.
- Creating a new vehicle / party / bilty with a reused business identifier never rewrites historical snapshots.
- Restoring a soft-deleted row that collides with an active SoftDeleteUniqueIndex key fails at the database — conflict must be resolved before restore.

---

## Test coverage

| Suite                                                     | Coverage                                            |
| --------------------------------------------------------- | --------------------------------------------------- |
| `tests/Feature/BiltyNumberSoftDeleteReuseTest.php`        | Broker / OwnFleet / Partload LR reuse + concurrency |
| `tests/Feature/SoftDeleteBusinessUniquenessReuseTest.php` | Vehicle registration, bank/cash name, workshop code |
| `tests/Feature/DatabaseDialectCompatibilityTest.php`      | SoftDeleteUniqueIndex PG/MySQL semantics            |

Run: `php artisan test --compact tests/Feature/SoftDeleteBusinessUniquenessReuseTest.php tests/Feature/BiltyNumberSoftDeleteReuseTest.php tests/Feature/DatabaseDialectCompatibilityTest.php`

MySQL matrix remains covered by CI `mysql` job + dialect helper tests.

---

## Final acceptance checklist

- [x] Application modules audited against SoftDeletes + uniqueness
- [x] Applicable uniqueness validations exclude soft-deleted records
- [x] Database constraints aligned via SoftDeleteUniqueIndex (forward migrations)
- [x] Active duplicates still rejected
- [x] Historical / financial integrity preserved; exceptions documented
- [x] Regression tests added / passing for corrected constraints
- [x] Development guidelines updated (`CODING_STANDARDS.md` §5.1; `AGENTS.md` note)
      )
