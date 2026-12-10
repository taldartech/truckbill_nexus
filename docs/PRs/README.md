# Pull Request Review Index

Permanent review knowledge base for TruckBill Nexus open-PR integrations.

**Re-evaluation campaign:** 10 December 2026 (revised Product Owner policy)  
**Initial HEAD:** `782e47956ad7a4456491974a8730327f50ae8650`  
**Final local HEAD (after merges + docs):** see latest `docs(prs)` commit on `main`  
**Policy shifts:** CI alone does not block; no active customers → obsolete schema drops allowed when unified replacement is complete; developers still own genuine implementation defects.  
**`NEXUS_TEST_DB_PORT=5433 composer ci:preflight` after merges:** exit **1** — Pint on `tests/Feature/VoucherPaymentHttpTest.php` (PR #5 CI-only debt). See [CI_REMEDIATION_REGISTER.md](./CI_REMEDIATION_REGISTER.md). Does **not** invalidate Approved integrations under revised policy.

## Ownership policy

Genuine implementation defects remain the original developer’s responsibility. Reviewers do not fix author branches, do not merge-and-fix defective logic on `main`, and do not rewrite published history. Absolute **no-push** remains for this agent workflow.

## Open / reviewed PRs — revised campaign

|  PR | Developer        | Original findings                    | Revised blocking                                                                   | Non-blocking CI / accepted                                      | Verdict                                             | Merge SHA      | Report         |
| --: | ---------------- | ------------------------------------ | ---------------------------------------------------------------------------------- | --------------------------------------------------------------- | --------------------------------------------------- | -------------- | -------------- |
|   5 | TTC-Rohit        | F5-01…F5-06 (tests, Pint, conflicts) | _(none)_                                                                           | F5-01…F5-05 CI/optional; F5-06 resolved by merge                | **Approved and Integrated — CI Issues Outstanding** | `4647898a`     | [5.md](./5.md) |
|   6 | charujain123-web | F6-01…F6-06                          | **F6-01, F6-02, F6-04** shared-branch + dual latest + conflict                     | F6-03 optional; F6-05 CI-only                                   | **Changes Requested**                               | _(not merged)_ | [6.md](./6.md) |
|   7 | charujain123-web | F7-01…F7-03                          | _(none)_                                                                           | F7-01 optional badge; F7-02 CI-only                             | **Approved and Integrated — CI Issues Outstanding** | `c95b950b`     | [7.md](./7.md) |
|   8 | charujain123-web | F8-01…F8-05 DROP + conflicts         | **F8-03, F8-05, F8-06, F8-07** conflicts + inherited #6 delete bugs + verification | F8-01 DROP **accepted** under no-customer policy; F8-04 CI-only | **Changes Requested**                               | _(not merged)_ | [8.md](./8.md) |
|   9 | TTC-Rohit        | F9-01…F9-04 stations + CI            | _(none)_                                                                           | F9-01 stations **accepted**; F9-02…F9-04 CI/baseline            | **Approved and Integrated — CI Issues Outstanding** | `a6a82151`     | [9.md](./9.md) |

## Accepted architectural changes (revised policy)

- **PR #8 table drops** (`trip_invoices*`, `partload_invoices*`) are no longer rejected solely for lacking historical migration — **but PR #8 remains unmerged** until conflicts and replacement/eligibility defects are fixed by the author.
- **PR #9** optional Broker stations accepted per Rules/PO (Consignor/Consignee mandatory; stations optional for Broker; OwnFleet stations remain mandatory).
- **PR #7** Source column removal accepted without mandatory module badge.

## Required developer corrections (still open)

1. **charujain123-web — PR #6:** One visibility-aware latest-deletable resolver shared by facade + module softDeletes; rebase/resolve `PartloadInvoiceService` conflict.
2. **charujain123-web — PR #8:** Resolve semantic conflicts (`branch-nav`, bilty index, PartloadInvoiceService delete vs main); fix inherited latest-delete eligibility; prove unified Broker/OwnFleet/Partload invoice/payment/print/accounting/seed on current main; preserve dynamic trial entitlement behaviour.

## CI remediation

See [CI_REMEDIATION_REGISTER.md](./CI_REMEDIATION_REGISTER.md).

## Previously integrated (historical)

|  PR | Title                              | Author           | Integration commit | Report         |
| --: | ---------------------------------- | ---------------- | ------------------ | -------------- |
|   1 | bump actions/cache v4→v6           | dependabot       | `0977ae49`         | [1.md](./1.md) |
|   3 | remove status from good hire info  | charujain123-web | `cba3e34e`         | [3.md](./3.md) |
|   4 | Lable alignment (OwnFleet metrics) | charujain123-web | `d80b5da4`         | [4.md](./4.md) |

## Dependency map (revised)

```text
#7  merged — Source column only
#9  merged — Broker UI + optional stations
#5  merged — Pump Vendor (after #9); test debt outstanding
#6  OPEN — genuine eligibility defects; conflicts with main
#8  OPEN — contains #6 lineage + DROP tables (policy-OK) but CONFLICTING + incomplete verify
```
