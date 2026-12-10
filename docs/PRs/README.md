# Pull Request Review Index

Permanent review knowledge base for TruckBill Nexus open-PR integrations.

**Re-evaluation campaign:** 10 December 2026 (revised Product Owner policy)  
**Initial HEAD (assignment baseline):** `74b3ee78227f670d17e9d8529c23ad7bda79a7e3`  
**Final local HEAD (after #6/#8 integration):** `88579ef3c7ecc49cf038ccf9732a206b6d75700a`  
**Policy shifts:** CI alone does not block; no active customers → obsolete schema drops allowed when unified replacement is complete.  
**10 December PO exception:** reviewer-led corrections authorized for **PR #6** and **PR #8** (do not return to original developer).

**`NEXUS_TEST_DB_PORT=5433 composer ci:preflight` (integration branch):** exit **0** after unified invoice completion.

## Ownership policy

Default: genuine implementation defects remain the original developer’s responsibility.  
**Exception (PO, 10 Dec 2026):** PRs #6 and #8 were corrected and integrated by the reviewer. Absolute **no-push** remains for this agent workflow.

## Open / reviewed PRs — revised campaign

|  PR | Developer        | Original findings | Revised blocking | Non-blocking / accepted | Verdict                              | Merge / incorporation                          | Report         |
| --: | ---------------- | ----------------- | ---------------- | ----------------------- | ------------------------------------ | ---------------------------------------------- | -------------- |
|   5 | TTC-Rohit        | F5-01…F5-06       | _(none)_         | CI/optional residual    | **Approved and Integrated**          | `4647898a`                                     | [5.md](./5.md) |
|   6 | charujain123-web | F6-01…F6-06       | _(cleared)_      | F6-03 out of scope      | **Superseded — incorporated via #8** | ancestry via `aff24795` + `07707d25`           | [6.md](./6.md) |
|   7 | charujain123-web | F7-01…F7-03       | _(none)_         | optional / CI           | **Approved and Integrated**          | `c95b950b`                                     | [7.md](./7.md) |
|   8 | charujain123-web | F8-01…F8-07       | _(cleared)_      | DROP accepted by policy | **Approved and Integrated**          | `aff24795` + corrective commits → local `main` | [8.md](./8.md) |
|   9 | TTC-Rohit        | F9-01…F9-04       | _(none)_         | CI/baseline             | **Approved and Integrated**          | `a6a82151`                                     | [9.md](./9.md) |

## Accepted architectural changes

- Unified customer invoices on `broker_invoices` / FTL for Broker, OwnFleet, and Partload.
- Obsolete `trip_invoices*` and `partload_invoices*` removed (no historical backfill required).
- Central `CustomerInvoiceDeletionEligibility` for latest-unpaid delete (shared vs branch visibility).
- PR #7 Source column removal retained; module identity remains on LR workflow context.

## CI remediation

See [CI_REMEDIATION_REGISTER.md](./CI_REMEDIATION_REGISTER.md). Voucher fixture / Pint / capability-catalog items addressed during #6/#8 integration where independently resolvable.

## Previously integrated (historical)

|  PR | Title                              | Author           | Integration commit | Report         |
| --: | ---------------------------------- | ---------------- | ------------------ | -------------- |
|   1 | bump actions/cache v4→v6           | dependabot       | `0977ae49`         | [1.md](./1.md) |
|   3 | remove status from good hire info  | charujain123-web | `cba3e34e`         | [3.md](./3.md) |
|   4 | Lable alignment (OwnFleet metrics) | charujain123-web | `d80b5da4`         | [4.md](./4.md) |

## Dependency map (final)

```text
#7  merged — Source column only
#9  merged — Broker UI + optional stations
#5  merged — Pump Vendor
#8  merged locally — unified invoices (includes #6 ancestry)
#6  superseded — not separately merged; requirements via #8
```
