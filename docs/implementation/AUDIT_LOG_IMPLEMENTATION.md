# Audit Log Implementation (Owner + Internal)

**Status:** Implemented (enterprise MVP slice)  
**Authorization:** Product Owner explicit batch authorization (proceed despite `PO-P4-DESIGN-FORMAL` Pending for unrelated surfaces)  
**Foundation:** ADR-003 append-only atomic writes; existing `audit_entries` table reused (additive enrichment only)

## What shipped

### Schema (additive)

Nullable columns on `audit_entries`:

- `module`, `submodule`, `record_number`
- `actor_label`, `actor_role_snapshot`

Indexes: `(module, created_at)`, `(action, created_at)`, `(actor_type, actor_id, created_at)`, `record_number`.

### Write path

- `AuditSubjectCatalog` maps `subject_type` → module/submodule and extracts record numbers from before/after payloads.
- `AuditWriter::write` populates enriched columns, actor label from Auth user name, and keeps `actor_type` as `user|system` (job subtypes preferred in `actor_id`, e.g. `scheduled_job:…`).
- `SensitiveFieldFilter` redacts nested secrets and naming variants at **write** and again at **read/export**.
- `AuditChangeDiff` builds nested Previous/Revised diffs with added/removed/modified rows, stable list identities, and money/date/bool presentation helpers.

### Owner workspace

- Routes: `owner.audit.all`, `owner.audit.show`, `owner.audit.export`
- Filters: date from/to, company, branch, module, submodule, subject type, action, actor, actor type, record number, changed field, remark/reason, search, exact LR number
- Ownership scoping preserved via `AuditQueryService::baseOwnerQuery`
- Detail page with Field | Previous | Revised
- Chunked CSV / SpreadsheetML export with formula injection protection

### Internal workspace

- Routes: `admin.audit.index`, `admin.audit.show`, `admin.audit.export`
- Permissions: reuse `internal.audit.view` / `internal.audit.export` (no additive view_platform / view_financial codes in this batch; financial/security secrets remain field-redacted)
- Broader filters: owner, is_internal, correlation_id, platform vs company scope

### Deep links

`AuditHistoryLink` + “View Audit History” on Party show, Bilty/LR show, and Broker Voucher show (Owner audit filters pre-applied).

### Demo fixtures

`LocalDemoWorkspaceSeeder::ensureAuditLogFixtures` seeds a few Owner-visible audit rows for Company A only.

## Key files

| Area                             | Path                                                                                            |
| -------------------------------- | ----------------------------------------------------------------------------------------------- |
| Migration                        | `database/migrations/2026_12_08_024819_enrich_audit_entries_with_module_and_actor_metadata.php` |
| Catalog / diff / filter / writer | `app/Support/Audit/*`                                                                           |
| Query / present / export         | `AuditQueryService`, `AuditPresentationService`, `AuditExportService`                           |
| Owner UI                         | `resources/js/pages/owner/audit/{all,show}.tsx`                                                 |
| Internal UI                      | `resources/js/pages/admin/audit/{index,show}.tsx`                                               |
| Shared UI                        | `resources/js/components/audit/*`                                                               |

## Related docs

- `AUDIT_LOG_COVERAGE_MATRIX.md`
- `AUDIT_LOG_AUTHORIZATION_MATRIX.md`
- `AUDIT_LOG_CERTIFICATION_REPORT.md`
- `docs/engineering/AUDIT_FOUNDATION.md`
- `docs/architecture-decisions/ADR-003-audit-log-atomic-mutation.md`
