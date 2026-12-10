# Global Select UI Certification

## Scope

Certifies CI #226 recovery plus global searchable select / Quick Add standardization against baseline `6e7cafd2745b311553cdb20165557b53e5c59b77`.

## Component inventory (reviewed)

| Pattern                         |                                  Approx. count | Status                              |
| ------------------------------- | ---------------------------------------------: | ----------------------------------- |
| `SearchablePartySelect` sites   |                                            ~50 | Inherit shared preload + header Add |
| `SearchableVehicleSelect` sites |                                             ~6 | Inherit shared behaviour            |
| Direct `SearchableCombobox`     |                                            ~18 | Inherit shared behaviour            |
| `SearchableStationSelect`       |                                    new wrapper | Partload / OwnFleet stations        |
| Native `<select>` remaining     |                 hundreds (filters/enums/admin) | Justified exceptions documented     |
| Adjacent bordered Add buttons   | removed from shared combobox / QuickAddControl | Header green text                   |

## Production corrections (non-UI)

- Accounting voucher source label resolves Partload / Own Fleet / Broker customer invoices.
- Invoice line payload includes `from_station_name` / `to_station_name`.
- Receipt amount input no longer HTML-caps at balance (server validates).

## Automated verification

| Check                                                                  | Result                 |
| ---------------------------------------------------------------------- | ---------------------- |
| Affected Pest suites (208 tests)                                       | Passed                 |
| `npx vp check --fix` / `npm run types:check` (select batch)            | Passed (subagent)      |
| Playwright fixture wait for DR show                                    | Updated                |
| Playwright workspace-smoke Add locator                                 | Updated                |
| New `tests/e2e/branch/searchable-select-network.spec.ts`               | Added (demo-gated)     |
| Existing `tests/e2e/partload/ptl-ui-layout.spec.ts` Quick Add geometry | Updated for header Add |

## Network behaviour (expected)

1. Mount may issue one options request per unique endpoint/scope.
2. Open / close / reopen of a preloaded control issues **zero** additional identical initial requests.
3. Typing issues debounced search; clearing restores initial options without a redundant empty search when cache is warm.
4. Quick Create invalidates the endpoint cache for the active company/branch.

## Responsive

Layout assertions cover Add above input and no Add/label overlap across Partload UI layout viewports (1920 → mobile). Screenshot path: `storage/visual-certification/select/`.

## Unified invoice

FTL eligibility still requires Delivered Partload bilties. E2E waits for DR persistence before opening `/invoices/ftl/create`. Accounting labels preserve source module.

## Residual risk

- Full GitHub Actions green requires push by Product Owner (absolute no-push policy).
- Remaining native selects on fleet/admin filter pages are intentional exceptions until a later conversion batch if PO prioritizes them.
- Station remote `searchUrl` is supported but no dedicated stations options endpoint exists yet; local filtering applies.
