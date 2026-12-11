# CI #232 Recovery Register

**Baseline HEAD:** `1e474806ba77e50058d829bc0f1d2c658d00ac13`  
**Run:** https://github.com/taldartech/truckbill_nexus/actions/runs/48727516118  
**Prior fail run #231:** `48715005662` on `dbee74d5`

## Open PRs

**Zero** open pull requests at assignment start (`gh pr list --state open` → `[]`).

## Job matrix (CI #232 on tip)

| Job                           | Status (observed mid-run / final) | Notes                                                            |
| ----------------------------- | --------------------------------- | ---------------------------------------------------------------- |
| `ci` (PG Pest / lint / build) | In progress → verify              | Previous #231 success                                            |
| `mysql`                       | In progress → verify              | Previous #231 success                                            |
| `playwright-partload`         | **Success** on #232               | Local 10/10 + tip fixes landed                                   |
| `playwright-fleet-phase10`    | **Failure** on #232               | NumericInput locators still use `input[type=number]` in fixtures |

## Verified remediations (this batch)

| ID            | Failure                            | Root cause                                                                  | Correction                                                                              |
| ------------- | ---------------------------------- | --------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| FLEET-P10-LOC | Tyre install/remove + purchase qty | Fixture `input[type="number"]` after NumericInput `type=text` + `inputmode` | Fixture uses `inputmode` / labels / `data-testid`; add `data-testid` on tyre odo fields |
| FLEET-P10-JC  | `job-card-odo`                     | Already has `data-testid` on NumericInput                                   | Re-verify forward of `data-testid` (present in `numeric-input.tsx`)                     |
| PARTLOAD      | Prior #231 dialog/inward           | Fixed on main before #232                                                   | **Pass** on #232 — no further change unless regression                                  |

## Non-goals

- Do not restore native number spinners.
- Do not skip Fleet Phase 10.
- Phase 11 not started.
