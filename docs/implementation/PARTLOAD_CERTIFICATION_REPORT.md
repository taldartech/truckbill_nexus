# Partload Certification Report

**Assignment start HEAD (final UI correction):** `416df4e77628c3ebaadc0cf2f8de1398159ddb0d`  
**Status:** LOCALLY CERTIFIED FOR FINAL UI CORRECTION — visual layout, Quick Add, workflow PTL, Feature + LegacyParity Pest, preflight exit 0  
**Phase 11:** Not started  
**No push performed**

## Snapshot

| Metric                                              | Value                                                                                           |
| --------------------------------------------------- | ----------------------------------------------------------------------------------------------- |
| PO visual defects (Add Bilty)                       | Reproduced and corrected (badges/Add overlap, Quick Add height, goods columns, Rate Type width) |
| Shared components                                   | `SearchableCombobox`, `QuickAddControl`, `LrfPartyCard`/`LrfPartyMetaGrid`, `Input` spinners    |
| Partload screens touched                            | Bilty create/edit + indexes, Challan/Main Challan forms, Inward/Loading, Delivery, Reports      |
| Layout Playwright (`ptl-ui-layout.spec.ts`)         | **4/4 passed** (viewport bbox, party/goods evidence, Quick Add→save, edit form)                 |
| PTL Playwright (`ptl-certification.spec.ts`)        | **3/3 passed** (workflow, responsive, Select All)                                               |
| PostgreSQL Feature Partload (8 workers)             | **19/19**                                                                                       |
| LegacyParity Partload (8 workers)                   | **96/96** (HTTP auth session claim fixed)                                                       |
| MySQL Feature Partload `:3307`                      | **19/19**                                                                                       |
| `composer ci:preflight` (`NEXUS_TEST_DB_PORT=5433`) | **exit 0**                                                                                      |
| Evidence                                            | `storage/app/e2e/partload-ui-final/`                                                            |
| Final HEAD                                          | See `git rev-parse HEAD` after docs commit (do not invent)                                      |
| Working tree                                        | Clean after final docs commit                                                                   |
| Remote CI                                           | Not claimed                                                                                     |

## Product Owner defects → root cause → fix

| Defect                           | Root cause                           | Fix                                                           |
| -------------------------------- | ------------------------------------ | ------------------------------------------------------------- |
| Add behind labels/badges         | Absolute party badge + label-row Add | Remove redundant badges; Add beside control                   |
| Buttons vertically misaligned    | `size="sm"` / link Add vs h-9 inputs | Shared `QuickAddControl` + combobox h-9 outline Add           |
| Goods/Packing excessively narrow | Equal table columns / min-width only | Explicit colgroup; wider Goods/Packing/Rate Type              |
| Inconsistent input heights       | Mixed sm/default controls            | h-9 baseline across booking, parties, goods, charges, filters |
| Rate Type truncated              | Narrow column + short “Fixed” label  | Wider column; label **Fixed Amount** (semantics unchanged)    |

## Certification gaps (prior open items)

| Gap                                     | Result this pass                                                          |
| --------------------------------------- | ------------------------------------------------------------------------- |
| Confirmation completeness               | Verified — PTL + Quick Add save capture confirmation dialog               |
| Print format parity (side-by-side PDFs) | Still open — templates present; populated PDF evidence pending            |
| Missing Partload report types           | Partial — seven-day default fixed; party/vendor/agent ledgers not added   |
| Seven-day default report filters        | Verified — controller + report service                                    |
| No-Freight full surface                 | Open — prior invoice redaction retained; full audit pending               |
| Subscription add-on browser (PTL-12)    | Open — not re-run in this visual pass                                     |
| Accounting enabled/disabled matrix      | Partial — LegacyParity accounting HTTP green; dedicated UI matrix pending |
| LegacyParity HTTP auth failures         | **Resolved** — `partloadActAsBranch` / ops helper session claim           |
| Remaining MySQL failure                 | Feature Partload MySQL **19/19** this pass                                |
| Dedicated concurrency verification      | Open — not executed as a separate concurrency group this pass             |

## Logical commits (final UI correction)

1. `fbb6bb4d` — `fix(ui): correct shared selector and quick-add alignment`
2. `df231489` — `fix(partload): reconstruct bilty party and goods layouts`
3. `4bb5f516` — `fix(partload): complete remaining responsive ui corrections`
4. (pending) `test(e2e): certify partload visual layout and quick-add workflows`
5. (pending) `docs(certification): record final partload ui acceptance`

## Safety note

`tests/bootstrap.php` unlinks cached `config.php` so Pest does not target live `nexus`. Prefer `NEXUS_TEST_DB_PORT=5433`. Playwright global setup removes stale `public/hot` so Chromium uses built assets when Vite is not running.

## Evidence

- Layout / Quick Add: `storage/app/e2e/partload-ui-final/`
- Prior workflow: `storage/app/e2e/partload-certification/`
- Registers: `PARTLOAD_UI_CORRECTION_REGISTER.md`, `PARTLOAD_LEGACY_SCREEN_MAPPING.md`, `PARTLOAD_PRINT_FORMAT_MAPPING.md`
