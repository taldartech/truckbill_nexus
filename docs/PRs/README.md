# Pull Request Review Index

Permanent review knowledge base for TruckBill Nexus open-PR integrations.

**Campaign A:** 13 December 2026 — Review and merge all eligible open PRs  
**Campaign B:** 13 December 2026 — PO-authorized reviewer-led corrections for remaining open PRs (#11, #12, #13, #15)

| Moment                                            | HEAD                                       |
| ------------------------------------------------- | ------------------------------------------ |
| Campaign A start                                  | `714ee0106b3f6cd38d6971f7ce50d6ffba4aa2f7` |
| Campaign B start (verified remote main)           | `c679477a013e92c000042925e92d59914a5ea400` |
| After local PR #11–#15 integration + print format | `3d4888a1026d6d35f8b2dcbab0c081e2df0e3e8c` |

**Policy (Campaign B):** Product Owner lifted the restriction against correcting developer-owned PRs for this assignment. Correct defects, verify, and merge into local `main`. Absolute **no-push**. Do not start Phase 11. Do not rewrite published history.

## Open PR census — 13 December 2026

| Census moment            |                                    Open PRs | Action                                  |
| ------------------------ | ------------------------------------------: | --------------------------------------- |
| Campaign A (`714ee010`)  |                             **5** (#11–#15) | Merge only correct; keep defective open |
| After Campaign A         | **4** (#11, #12, #13, #15) + #14 integrated | —                                       |
| Campaign B authorization |                             **4** remaining | Reviewer-led fix + local integrate      |

Remote GitHub PRs may still show **open** until the Product Owner publishes. Local integration does **not** close GitHub PRs.

## Ownership policy

| Campaign          | Rule                                                                                                |
| ----------------- | --------------------------------------------------------------------------------------------------- |
| A                 | Genuine defects stay with the original developer; do not merge defective then rewrite               |
| B (PO authorized) | Reviewer corrects #11/#12/#13/#15 in temporary integrate branches, verifies, merges to local `main` |

## Integration register — Campaign B

|  PR | Original HEAD         | Findings resolved                                                                                        | Verification                                   | Integration SHA | Status                 |
| --: | --------------------- | -------------------------------------------------------------------------------------------------------- | ---------------------------------------------- | --------------- | ---------------------- |
|  11 | `1d4a8696`            | Zero-total reject; GST snapshot revise; print footing once                                               | InvoiceDeductionsTest 17; related invoice 26   | `abe68b50`      | **Locally integrated** |
|  12 | `da8a50be`            | Full FTL headers; E-Way labels/layout; scrollbar removed; Partload reconstruction preserved              | types:check; vp check                          | `909b140f`      | **Locally integrated** |
|  13 | `fcef46cc`            | Idempotent owner defaults; no soft-delete restore; Fuel/RTO `system_key` protection; tests aligned       | 34 tests / 623 assertions (PG `:5433`)         | `8ff97357`      | **Locally integrated** |
|  14 | Dependabot setup-node | _(none — Campaign A)_                                                                                    | Diff + merge                                   | `61553a30`      | **Locally integrated** |
|  15 | `47c91877`            | Branch→Company→System hierarchy; DR print kept; bilty Branch context; `$hideFreight`; Chrome/logo harden | Print + LegacyParity + PDF suites (PG `:5433`) | `20d13e74`      | **Locally integrated** |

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

## Dependency map (Campaign B)

```text
#14  already on main — setup-node 7.2.0 (`61553a30`)
#11  integrated locally — `abe68b50` + `c6739112` / `2ff0cae8`
#12  integrated locally — `909b140f` + `aa12f4bb` / `88c98005`
#13  integrated locally — `8ff97357` + `52b1e9d6`
#15  integrated locally — `20d13e74` + `bf1d8438` / `1bfab8ee` / `3656f680`
```

Preferred order was #11 → #12 → #13 → #15 (print last so financial/operational surfaces settle first). Order was followed.

## CI remediation

See [CI_REMEDIATION_REGISTER.md](./CI_REMEDIATION_REGISTER.md).

## Preflight notes

| Moment                                                      | Command                                         | Result     |
| ----------------------------------------------------------- | ----------------------------------------------- | ---------- |
| Campaign A post-#14                                         | `NEXUS_TEST_DB_PORT=5433 composer ci:preflight` | exit **0** |
| Campaign B after #11–#15 + Larastan/TS + Partload e2e fixes | `NEXUS_TEST_DB_PORT=5433 composer ci:preflight` | exit **0** |

Remote CI on final HEAD `42a8405a` (run `49132190702`) passed `ci`, `mysql`, `playwright-partload`, and `playwright-fleet-phase10`. Local and `origin/main` match. Absolute **no-push** from this workflow. Phase 11 was not started.

## ULIP API integration review — 22 December 2026

Rohit Suthar’s `ulip_api_intigration` branch was merged locally into `development`. The developer review is [ULIP_API_INTEGRATION_REVIEW.md](./ULIP_API_INTEGRATION_REVIEW.md). Technical ULIP operating notes remain in `docs/ULIP_*.md`. Absolute **no-push**.

## Challan ULIP integration review — 24 December 2026

charu’s `challan_ulip_integration` branch was merged locally into `development`. The developer review is [24.md](./24.md). GitHub PR #24 stays open until the Product Owner publishes. Absolute **no-push**.

## Open PR local integration — 31 December 2026

PRs #28, #29, #30 and #32 were reviewed and merged into local `development`. GitHub still shows them open until the Product Owner publishes. Absolute **no-push**. `main` was not changed.

|  PR | Developer    | Review           | Local merge             |
| --: | ------------ | ---------------- | ----------------------- |
|  28 | charu        | [28.md](./28.md) | `8f1d95b1`              |
|  29 | Rohit Suthar | [29.md](./29.md) | `a668bf9f` + `6d6382b4` |
|  30 | Rohit Suthar | [30.md](./30.md) | `d564f293`              |
|  32 | Rohit Suthar | [32.md](./32.md) | `7fb35537`              |
