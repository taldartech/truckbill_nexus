# Global Searchable Select — Exception Audit

**HEAD:** `1e474806ba77e50058d829bc0f1d2c658d00ac13` (re-audited 2026-12-11)  
**Standard:** `docs/implementation/GLOBAL_SEARCHABLE_SELECT_STANDARD.md`  
**Cross-ref:** Per-screen static review — `tests/e2e/certification/global-ux/product-screen-inventory.json`

## Summary

| Metric                                                   |    Count | Notes                                                                         |
| -------------------------------------------------------- | -------: | ----------------------------------------------------------------------------- |
| Page modules using shared searchable wrappers            |   **17** | `SearchableCombobox` / Party / Vehicle / Station                              |
| Native `<select>` occurrences under `resources/js/pages` | **~369** | Mostly justified exceptions (see below)                                       |
| Operational master selectors converted (cumulative)      |    **2** | Accounting voucher + opening balance ledger lines → `SearchableLedgerSelect`  |
| Product screens statically reviewed                      |  **215** | Full ledger — searchable paths verified on high-frequency + form rows in JSON |

## Legitimate native `<select>` categories

| Category                                   | Examples                                                           | Why native is OK                     |
| ------------------------------------------ | ------------------------------------------------------------------ | ------------------------------------ |
| Short static enums                         | Payment term, rate type, voucher type, status, yes/no, Auto/Manual | ≤10 options; search adds noise       |
| Register / archived filter strips          | Ownership, status, pagination page size                            | Dense toolbar; not master search     |
| Table row enums                            | Hire charge rate type per row, trip expense category               | Fixed enum per cell                  |
| Geography when not using `StateCityFields` | Rare legacy strips                                                 | Prefer `StateCityFields` on new work |
| Admin platform config                      | Role pickers, GST type on catalogue rows                           | Low-frequency internal admin         |
| Fleet asset filter dialogs                 | Tyre/battery/stock status filters                                  | Filter-only, not booking path        |
| Print / read-only surfaces                 | N/A                                                                | Not interactive selectors            |

## High-frequency paths — searchable (verified)

| Workflow                             | Control                                                        | Component                                                                                           |
| ------------------------------------ | -------------------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| Bilty / hire / LR                    | Customer, consignor, consignee, transporter, vehicle, stations | `SearchablePartySelect`, `SearchableVehicleSelect`, `SearchableStationSelect`, `SearchableCombobox` |
| Enquiry create                       | Parties, goods type, vehicle type                              | Searchable family + Quick Add                                                                       |
| Partload bilty/challan/DR            | Stations, goods, parties, bank/cash                            | Searchable family                                                                                   |
| Broker voucher edit                  | Payment mode (prior batch)                                     | Searchable                                                                                          |
| Accounting voucher / opening balance | **GL ledger per line**                                         | **`SearchableLedgerSelect` (this batch)**                                                           |
| FTL invoice                          | Customer, bilty selection UI                                   | Searchable customer; bilty groups are checkboxes                                                    |

## Documented deferrals (not exceptions — backlog)

| Surface                                | Issue                                             | Priority                                                                               |
| -------------------------------------- | ------------------------------------------------- | -------------------------------------------------------------------------------------- |
| `accounting/vouchers/index` filters    | Ledger group / type filters                       | P2 — filter strip                                                                      |
| `branch/trips/expenses`                | Category enums in table                           | P2 — enum cells                                                                        |
| Fleet inventory purchase lines         | Part / store pickers on wide tables               | P2 — PO to prioritize                                                                  |
| `branch/lorry-receipts/lr-form`        | Residual native catalogue strips inside mega-form | **Reviewed** — parties/stations searchable; truck/catalogue enums native (short lists) |
| `branch/masters/vehicles/form`         | Truck type / tyre layout native `<select>`        | **Exception** — branch catalogue lists with inline text-link Quick Add                 |
| `partload/bilties/partload-bilty-form` | Goods/package type per row native select          | **Exception** — catalogue quick-add uses `data-quick-add-action` text link             |

## Accounting ledger correction (this batch)

- **Before:** Native `<select>` over full COA list on every voucher line and opening-balance line (scroll hunt on large charts).
- **After:** `resources/js/components/accounting/searchable-ledger-select.tsx` wraps `SearchableCombobox` with standard placeholder and optional header **Add** (voucher quick-create sheet unchanged).
- **Files:** `resources/js/pages/accounting/vouchers/create.tsx`, `resources/js/pages/accounting/opening-balances/create.tsx`.

## Verification

- `npm run types:check` — **PASS** (ledger select batch).
- Existing `tests/e2e/branch/searchable-select-network.spec.ts` — unchanged; covers branch combobox preload.
- Full native-select elimination **not** claimed; this audit documents what remains and why.
