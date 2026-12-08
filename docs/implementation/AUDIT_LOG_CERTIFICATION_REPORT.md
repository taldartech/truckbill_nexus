# Audit Log Certification Report

**Slice:** Owner + Internal Audit Logs (enterprise MVP)  
**Automated status:** Pest suites green for isolation, redaction, atomicity, export coverage, and change diff  
**Browser status:** **Pending** — parent agent to run AUD-01…AUD-10

## Automated evidence

| Area                                                             | Suite / test focus                                                      | Result |
| ---------------------------------------------------------------- | ----------------------------------------------------------------------- | ------ |
| Nested change diff + catalog + nested redaction                  | `tests/Feature/AuditChangeDiffTest.php`                                 | Pass   |
| Append-only + remark gates + atomic rollback (enriched columns)  | `tests/Feature/AuditAtomicityTest.php`                                  | Pass   |
| Owner A/B isolation + Internal permission denial/export gate     | `tests/Feature/AuditWorkspaceIsolationTest.php`                         | Pass   |
| Export beyond one page + formula neutralization + secret absence | `tests/Feature/AuditExportCoverageTest.php`                             | Pass   |
| Legacy Owner audit parity smoke                                  | `tests/LegacyParity/Broker/LegacyBrokerAuditAndDashboardParityTest.php` | Pass   |

## Browser checklist (pending parent)

| ID     | Journey                                                                   | Status  |
| ------ | ------------------------------------------------------------------------- | ------- |
| AUD-01 | Owner opens Audit, applies company + date filters                         | Pending |
| AUD-02 | Owner opens detail drawer/page and sees Field/Previous/Revised            | Pending |
| AUD-03 | Owner Reset Filters clears query state                                    | Pending |
| AUD-04 | Owner Export CSV downloads matching rows beyond first page                | Pending |
| AUD-05 | Owner cannot see other owner’s company rows                               | Pending |
| AUD-06 | Internal with view opens Platform Audit                                   | Pending |
| AUD-07 | Internal without view gets 403                                            | Pending |
| AUD-08 | Internal export denied without export permission                          | Pending |
| AUD-09 | Party / Bilty / Voucher “View Audit History” deep-link lands with filters | Pending |
| AUD-10 | Redacted secrets never visible in UI detail or export                     | Pending |

## Residual gaps

- Historical audit rows lack enriched module/record_number until rewritten by new mutations (nullable by design).
- Not every domain mutation is audited (see coverage matrix).
- Browser certification not yet executed in this subagent turn.
- Granular Internal financial/platform permission codes deferred; field redaction used instead.
