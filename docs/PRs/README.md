# Pull Request Review Index

Permanent review knowledge base for TruckBill Nexus open-PR integrations.

**Campaign date:** 10 December 2026  
**Review baseline (`origin/main` at review start):** `6b629e10880f2e74d96e0b3d581f70ff13339a51`  
**Docs commit (local only):** `98a22a2964d86110068cc84e45bcba5c26990b9e`  
**Approved merges this campaign:** **none**  
**Post-review `NEXUS_TEST_DB_PORT=5433 composer ci:preflight`:** exit **0** (no PR integrations; baseline main only)

## Ownership policy

Defective PRs are **not** corrected on the developer’s behalf. Reviewers do not merge-and-fix on `main`, do not push fixes to author branches, and do not rewrite author history. Authors retain ownership until a re-review reaches **Approved — Ready to Merge**.

Absolute **no-push** / no remote publish remains in force for this agent workflow.

## Open PRs — current campaign

|  PR | Title                                                                                       | Developer        | CI Status                                            |                                                             Findings | Verdict                                           | Merge SHA      | Review Report  |
| --: | ------------------------------------------------------------------------------------------- | ---------------- | ---------------------------------------------------- | -------------------------------------------------------------------: | ------------------------------------------------- | -------------- | -------------- |
|   5 | feat(broker): replace paid-to-pump text input with pump vendor party selector and quick-add | TTC-Rohit        | Failing (`ci` Pint; `mysql`)                         | 6 open (F5-01…F5-06); prior free-text/mode-clear partially addressed | **Changes Requested**                             | _(not merged)_ | [5.md](./5.md) |
|   6 | only delete the latest unpaid invoice… (all modules)                                        | charujain123-web | Failing (`ci`; `mysql`)                              |       6 open (F6-01…F6-06) shared-branch + dual latest + title scope | **Changes Requested**                             | _(not merged)_ | [6.md](./6.md) |
|   7 | remove source col                                                                           | charujain123-web | Failing (`ci`; `mysql`)                              |                                         3 open (F7-01…F7-03) UX + CI | **Changes Requested**                             | _(not merged)_ | [7.md](./7.md) |
|   8 | Merge all module invoice                                                                    | charujain123-web | No checks; **CONFLICTING**                           |                        P0 DROP TABLE + accounting wipe (F8-01…F8-05) | **Changes Requested** (Blocked on PO / conflicts) | _(not merged)_ | [8.md](./8.md) |
|   9 | fix(broker): polish Bilty/Lorry Hire/Voucher UI and allow Broker linked LR stations         | TTC-Rohit        | Failing (`vp check`; `mysql`; `playwright-partload`) |                               4 open (F9-01…F9-04) station rule + CI | **Changes Requested**                             | _(not merged)_ | [9.md](./9.md) |

## Previously integrated (historical)

|  PR | Title                              | Author           | Review status         | Key findings                    | Integration commit | Report         |
| --: | ---------------------------------- | ---------------- | --------------------- | ------------------------------- | ------------------ | -------------- |
|   1 | bump actions/cache v4→v6           | dependabot       | Approved — Integrated | Safe CI dependency bump         | `0977ae49`         | [1.md](./1.md) |
|   3 | remove status from good hire info  | charujain123-web | Approved — Integrated | Presentation-only badge removal | `cba3e34e`         | [3.md](./3.md) |
|   4 | Lable alignment (OwnFleet metrics) | charujain123-web | Approved — Integrated | OwnFleet flex label alignment   | `d80b5da4`         | [4.md](./4.md) |

## Dependency / overlap map

```text
#5  voucher_pump_dropdown     conflicts with main (voucher controllers/services, lorry-hires/show)
#6  partload_invoice          conflicts PartloadInvoiceService; overlaps invoice UI with #7; subsumed by #8 history
#7  invoice_source            Source column only; coordinate with #6 UI
#8  merge_all_module_invoice  contains #6 + DROP trip/partload invoice tables — do not merge
#9  ui_improvement            Broker station rule + UI polish; overlaps Broker surfaces conceptually with #5
```

## Developer follow-ups (owners)

1. **TTC-Rohit — PR #5:** Fix obsolete pump_name test, undefined `seedBrokerLorryHireContext`, `PartyService::create` arity, Pint, combined-pay tests, rebase conflicts.
2. **charujain123-web — PR #6:** One latest-deletable resolver; shared-branch consistency; clarify/remove “cancel all unpaid”; rebase; green CI.
3. **charujain123-web — PR #7:** PO UX for Source removal / module badge; green CI; keep isolated from #6/#8.
4. **charujain123-web — PR #8:** Withdraw DROP migration and domain deletions; do not attempt conflict resolution that overrides entitlements on main.
5. **TTC-Rohit — PR #9:** PO/tests for Broker stations (or revert); `vp check --fix`; clear mysql/partload Playwright failures.

## GitHub-side

Keep PRs #5–#9 open for original developer corrections. Do **not** remotely merge until a later campaign marks a PR Approved after re-review against the then-current `main`.
