# Partload Loading Report Verification Report

**Date:** 2026-12-14  
**Verdict:** **Partial — core print-only workflow verified; residual searchable/server-search and Playwright packaging remain.**

## Requirements vs rebuilt

| Requirement                                          | Status   | Evidence                                                                    |
| ---------------------------------------------------- | -------- | --------------------------------------------------------------------------- |
| No DB persistence / number / register                | Verified | GET create + POST print only; no `loading_reports` tables (`LEG-PAR-01241`) |
| No bilty/inward status or accounting change          | Verified | Print reloads Pending bilty unchanged (`LEG-PAR-01244`)                     |
| Route & Vehicle searchable                           | Verified | Stations + Truck (server search URL) + Driver (search/custom)               |
| Unified GR/Bilty Search & Select (not checkbox grid) | Verified | Per-line combobox; no `pendingRows`                                         |
| Add For destination + ALL                            | Verified | Client pool; no longer frozen by deep-link station filters                  |
| Auto-populate + Pvt. Marka from source               | Verified | Pool `private_marka`; autofill on select / Add For                          |
| Packages + Total Weight (KG)                         | Verified | Form + print use KG formatters                                              |
| Confirm → print preview                              | Verified | ConfirmationDialog then POST print                                          |
| Print Act columns / date `d-m-Y`                     | Verified | Print page headers aligned; date formatted server-side                      |

## Corrections this batch

1. Eligible GR pool loaded without From/To filter (deep-link only prefills route fields via `defaults`).
2. Joined multi-goods names; null-safe goods resolution.
3. Private marka from inward line / `external_gr_number`.
4. Print eligibility: booking LR must be Pending; inward line must be Forward.
5. Form section **Bilty Details** with approved column sequence; Weight (KG) display; Truck server search.
6. Print labels / Weight (KG) formatting; date `d-m-Y`.

## Tests

- `php artisan test --compact --filter='loading report'` → **10 passed** (133 assertions)
- `npm run types:check` → passed
- Pint → passed

## Remaining gaps

| Gap                                                                                                | Severity                      |
| -------------------------------------------------------------------------------------------------- | ----------------------------- |
| Driver still client-option list (custom name allowed); not full party server SearchablePartySelect | Minor                         |
| Eligible GR pool still capped (~200) without dedicated search endpoint                             | Major for large hubs          |
| Truck template omits destination grouping (company template choice)                                | Minor / config                |
| Playwright suite not installed — browser MCP spot-check only                                       | Blocker for full AC packaging |
| Formal before/after screenshot package                                                             | Pending                       |

## Commit hashes (local, no push)

| SHA        | Message                                                                       |
| ---------- | ----------------------------------------------------------------------------- |
| `b3dc96fa` | fix(partload): keep loading report pool complete and print eligibility tight  |
| `a51169b7` | refactor(partload): align loading report form and print with approved columns |
| `dd7938d3` | test(partload): assert loading report defaults and private marka payload      |
| `13d2d489` | docs(partload): record loading report print-only parity evidence              |

(Follow-up docs hash may append this table.)
