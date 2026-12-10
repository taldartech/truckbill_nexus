# UX Before / After Comparison

**Baseline HEAD:** `0ac1262bdd6d71f65dda3b49eb8fdaa5a847a58a`  
**Method:** Code-path estimates plus Pest assertions for filter deep links. Timed browser studies remain open where noted.

## Broker attention (dashboard → register)

| Journey                       | Before clicks (est.) | After clicks (est.) | Transitions before → after | Measured?                                       |
| ----------------------------- | -------------------: | ------------------: | -------------------------- | ----------------------------------------------- |
| Open awaiting-hire Bilty list |                    3 |                   1 | 1 → 1                      | Pest URL/filter props; Playwright deep-link e2e |
| Open open Lorry Hire list     |                    2 |                   1 | 1 → 1                      | Pest `status=open`; Playwright deep-link e2e    |
| Full settle path (hire→pay)   |                18–20 |              16–18* | 7 → 6–7*                   | *Partial — CTA + deep links only; not re-timed  |

Avoidable filter interactions on the attention path drop by ≥50% (3→1 and 2→1). The full settle path is not claimed at 25% until voucher/invoice/payment UX is remeasured.

## OwnFleet attention

| Journey                      | Before | After | Notes                                        |
| ---------------------------- | -----: | ----: | -------------------------------------------- |
| Pending Own Bilties          |      2 |     1 | MetricCard href to filtered bilty register   |
| In-progress trips / expenses |      2 |     1 | MetricCard href from OwnFleet overview links |

## Navigation

| Change                   | Before                         | After                              |
| ------------------------ | ------------------------------ | ---------------------------------- |
| Jump to workspace        | Sidebar hunt                   | Ctrl/Cmd+K palette + dashboard tip |
| Dashboard Shortcuts grid | Duplicate sidebar destinations | Removed                            |

## Forms

| Change                  | Before                 | After                                      |
| ----------------------- | ---------------------- | ------------------------------------------ |
| Voucher line amount     | `type="number"`        | `NumericInput` (no spinner; blur decimals) |
| Combined payment amount | `type="number"`        | `NumericInput`                             |
| Other amount fields     | Mostly `type="number"` | Unchanged — tracked as UX-06 remainder     |

## Registers

| Change             | Before                        | After                                         |
| ------------------ | ----------------------------- | --------------------------------------------- |
| Bilty ownership    | Query-only / unused deep link | Ownership select + Awaiting hire checkbox     |
| Hire status “open” | Backend only                  | Status option “Open (Pending + Active)” in UI |

## Not claimed

- Full Partload create-next contextual actions on bilty show.
- Complete responsive certification matrix for all 234 page files.
- Fabricated wall-clock time savings without browser timing.
