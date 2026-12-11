# Global Searchable Select — Exception Audit

**HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35` (re-audited 2026-12-11)  
**Standard:** `docs/implementation/GLOBAL_SEARCHABLE_SELECT_STANDARD.md`

## Summary

| Metric                                                   |    Count | Notes                                                                        |
| -------------------------------------------------------- | -------: | ---------------------------------------------------------------------------- |
| Page modules using shared searchable wrappers            |   **17** | `SearchableCombobox` / Party / Vehicle / Station                             |
| Native `<select>` occurrences under `resources/js/pages` | **~369** | Mostly justified exceptions (see below)                                      |
| Operational master selectors converted this batch        |    **2** | Accounting voucher + opening balance ledger lines → `SearchableLedgerSelect` |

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

| Surface                             | Issue                                   | Priority                                                |
| ----------------------------------- | --------------------------------------- | ------------------------------------------------------- |
| `accounting/vouchers/index` filters | Ledger group / type filters             | P2 — filter strip                                       |
| `branch/trips/expenses`             | Category enums in table                 | P2 — enum cells                                         |
| Fleet inventory purchase lines      | Part / store pickers on wide tables     | P2 — PO to prioritize                                   |
| `branch/lorry-receipts/lr-form`     | Residual native strips inside mega-form | P1 — audit per section; most parties already searchable |

## Accounting ledger correction (this batch)

- **Before:** Native `<select>` over full COA list on every voucher line and opening-balance line (scroll hunt on large charts).
- **After:** `resources/js/components/accounting/searchable-ledger-select.tsx` wraps `SearchableCombobox` with standard placeholder and optional header **Add** (voucher quick-create sheet unchanged).
- **Files:** `resources/js/pages/accounting/vouchers/create.tsx`, `resources/js/pages/accounting/opening-balances/create.tsx`.

## Verification

- `npm run types:check` — **PASS** (ledger select batch).
- Existing `tests/e2e/branch/searchable-select-network.spec.ts` — unchanged; covers branch combobox preload.
- Full native-select elimination **not** claimed; this audit documents what remains and why.
