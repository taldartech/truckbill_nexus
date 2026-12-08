# Audit Log Authorization Matrix

| Actor                     | Capability             | Gate                                                                                                                                    | Scope                              |
| ------------------------- | ---------------------- | --------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------- |
| Customer Owner            | List / filter / detail | Ownership of company (`owner_user_id`) via `OwnerGlobalPanelService::assertOwnsAtLeastOneCompany` + `AuditQueryService::baseOwnerQuery` | Owned companies only               |
| Customer Owner            | Export CSV/Excel       | Same ownership gate                                                                                                                     | Matching owned rows only (chunked) |
| Branch member (non-owner) | Owner audit URLs       | Denied (403)                                                                                                                            | —                                  |
| Owner A                   | Owner B company rows   | Denied (query isolation + detail `findOwnedEntryOrFail`)                                                                                | —                                  |
| Internal user             | List / filter / detail | `internal.audit.view` (`InternalAuthorization`)                                                                                         | Platform-wide (filters apply)      |
| Internal user             | Export                 | `internal.audit.export`                                                                                                                 | Platform-wide matching rows        |
| Internal without view     | Any audit page         | 403                                                                                                                                     | —                                  |
| Internal with view only   | Export                 | 403                                                                                                                                     | —                                  |
| Super Admin               | View + export          | Unrestricted internal access                                                                                                            | Platform-wide                      |

## Permission design note

This batch **reuses** seeded `INTERNAL_AUDIT_VIEW` / `INTERNAL_AUDIT_EXPORT`.

Additive codes (`view_platform`, `view_company`, `view_financial`, `view_security`) were **not** introduced. Financial/security secrecy is enforced by `SensitiveFieldFilter` at write and again at present/export (`[redacted]`), which is sufficient for the authorized MVP without expanding the RBAC catalogue.

## Deep links

Record “View Audit History” links target Owner audit with filters. Non-owners following the link are denied by Owner ownership gates (expected).
