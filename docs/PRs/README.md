# Pull Request Review Index

Permanent review knowledge base for TruckBill Nexus open-PR integrations.

**Campaign:** 13 December 2026 — Review and merge all eligible open PRs  
**Initial HEAD:** `714ee0106b3f6cd38d6971f7ce50d6ffba4aa2f7`  
**Policy:** CI alone does not block merge of correct implementations; genuine implementation defects stay open for the original developer. Absolute **no-push**.

## Open PR census — 13 December 2026

| Census moment                                 |        Open PRs | Action                          |
| --------------------------------------------- | --------------: | ------------------------------- |
| Assignment start (`714ee010` = `origin/main`) | **5** (#11–#15) | Review all; merge eligible only |

Remote: `gh pr list --state open` → #11, #12, #13, #14, #15.

## Ownership policy

Genuine implementation defects remain the original developer’s responsibility. Do not merge a defective PR and correct it with reviewer commits. Absolute **no-push** remains for this agent workflow.

## Open / reviewed PRs — 13 December 2026

|  PR | Developer        | Implementation Issues                                                                           | CI Issues                                 | Verification              | Verdict                                           | Merge SHA  |
| --: | ---------------- | ----------------------------------------------------------------------------------------------- | ----------------------------------------- | ------------------------- | ------------------------------------------------- | ---------- |
|  11 | charujain123-web | Zero-total invoice without voucher; GST-only edit skips ledger revise; print footing            | Stale-base Wayfinder / seeder (unrelated) | Diff review               | **Changes Required — Keep Open**                  | —          |
|  12 | charujain123-web | Abbreviated FTL headers; E-Way labels/layout; global scrollbar                                  | Stale-base (rebase needed)                | Diff review               | **Changes Required — Keep Open**                  | —          |
|  13 | TTC-Rohit        | Fuel seed unique collision; soft-delete restore; broken RTO protection test                     | Introduced mysql/format failures          | Local PG after correction | **Approved and integrated (local)**               | `8ff97357` |
|  14 | app/dependabot   | _(none)_                                                                                        | Playwright Partload baseline outstanding  | Diff + local merge        | **Approved & Integrated — CI Issues Outstanding** | `61553a30` |
|  15 | TTC-Rohit        | Conflicts with Partload DR print; drops branch print overrides; breaks print API/`$withFreight` | Format + stale-base                       | Diff + merge-tree         | **Changes Required — Keep Open**                  | —          |

## Previously integrated (historical)

|  PR | Developer        | Verdict                          | Merge / incorporation                | Report           |
| --: | ---------------- | -------------------------------- | ------------------------------------ | ---------------- |
|   5 | TTC-Rohit        | Approved and Integrated          | `4647898a`                           | [5.md](./5.md)   |
|   6 | charujain123-web | Superseded — incorporated via #8 | ancestry via `aff24795` + `07707d25` | [6.md](./6.md)   |
|   7 | charujain123-web | Approved and Integrated          | `c95b950b`                           | [7.md](./7.md)   |
|   8 | charujain123-web | Approved and Integrated          | `88579ef3`                           | [8.md](./8.md)   |
|   9 | TTC-Rohit        | Approved and Integrated          | `a6a82151`                           | [9.md](./9.md)   |
|  10 | charujain123-web | Approved and Integrated (local)  | `327a3a11` + corrective commits      | [10.md](./10.md) |
|   1 | dependabot       | Approved and Integrated          | `0977ae49`                           | [1.md](./1.md)   |
|   3 | charujain123-web | Approved and Integrated          | `cba3e34e`                           | [3.md](./3.md)   |
|   4 | charujain123-web | Approved and Integrated          | `d80b5da4`                           | [4.md](./4.md)   |

## Dependency map (13 December)

```text
#14  merged locally — setup-node 7.2.0 (`61553a30`)
#11  keep open — invoice deductions financial blockers
#12  keep open — UI follow-up after #10; rebase onto main first
#13  integrated locally — `8ff97357` with corrective commit `52b1e9d6`
#15  keep open — print centralization conflicts with Partload reconstruction
```

## CI remediation

See [CI_REMEDIATION_REGISTER.md](./CI_REMEDIATION_REGISTER.md).

## Post-integration preflight (13 December 2026)

`NEXUS_TEST_DB_PORT=5433 composer ci:preflight` — **exit 0** after local merge of PR #14 (`61553a30`) and docs commit. Disposable PostgreSQL restored on `:5433` for this run.
