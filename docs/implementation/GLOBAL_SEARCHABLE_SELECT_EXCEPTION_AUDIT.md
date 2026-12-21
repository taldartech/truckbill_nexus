# Global Searchable Select — Exception Audit

**HEAD:** working tree (re-audited 2026-12-14)  
**Standard:** `docs/implementation/GLOBAL_SEARCHABLE_SELECT_STANDARD.md`  
**Cross-ref:** Per-screen static review — `tests/e2e/certification/global-ux/product-screen-inventory.json`

## Summary

| Metric                                                                  |    Count | Notes                                                                  |
| ----------------------------------------------------------------------- | -------: | ---------------------------------------------------------------------- |
| Page modules using shared searchable wrappers                           |  **22+** | `SearchableCombobox` / Party / Vehicle / Station / Ledger / BankCash   |
| Native `<select>` occurrences under `resources/js/pages` + `components` | **~470** | Mostly justified exceptions (enums / filters / contextual short lists) |
| Convertible master / large-dataset selects (remaining)                  | **~150** | After this batch’s P0/P1 conversions; see backlog below                |
| Justified native exceptions                                             | **~300** | Short enums, pagination, dense filters, table-row enums                |
| Product screens statically reviewed                                     |  **216** | Full ledger                                                            |

## Shared components

| Component                                 | Role                                                          |
| ----------------------------------------- | ------------------------------------------------------------- |
| `searchable-combobox.tsx`                 | Core searchable control                                       |
| `searchable-party-select.tsx`             | Parties (+ `purpose=ftl_invoice` for Partload TBB consignors) |
| `searchable-vehicle-select.tsx`           | Vehicles                                                      |
| `searchable-station-select.tsx`           | Stations                                                      |
| `accounting/searchable-ledger-select.tsx` | GL / bank ledgers                                             |
| `searchable-bank-cash-select.tsx`         | Bank / cash accounts (**this batch**)                         |

## This batch — conversions

| Surface                               | Change                                                                                   |
| ------------------------------------- | ---------------------------------------------------------------------------------------- |
| Partload bilty paid/cartage bank      | `SearchableBankCashSelect`                                                               |
| Partload delivery receipt bank/cash   | `SearchableBankCashSelect`                                                               |
| Broker voucher edit bank account      | `SearchableBankCashSelect`                                                               |
| Accounting BRS bank ledger filter     | `SearchableLedgerSelect`                                                                 |
| OwnFleet multi-point stations + goods | `SearchableCombobox`                                                                     |
| OwnFleet route-stop goods type        | `SearchableCombobox`                                                                     |
| Trip expenses bank / vendor / driver  | `SearchableBankCashSelect` + `SearchablePartySelect`                                     |
| FTL invoice customer options          | Customers **plus** Partload TBB consignors without Customer role (`purpose=ftl_invoice`) |

## Legitimate native `<select>` categories

| Category                                   | Examples                                                           | Why native is OK                     |
| ------------------------------------------ | ------------------------------------------------------------------ | ------------------------------------ |
| Short static enums                         | Payment term, rate type, voucher type, status, yes/no, Auto/Manual | ≤10 options; search adds noise       |
| Register / archived filter strips          | Ownership, status, pagination page size                            | Dense toolbar; not master search     |
| Table row enums                            | Hire charge rate type per row, trip expense category               | Fixed enum per cell                  |
| Contextual short lists                     | Trip allocation pickup/drop among current trip points              | Tiny, trip-scoped lists              |
| Geography when not using `StateCityFields` | Rare legacy strips                                                 | Prefer `StateCityFields` on new work |
| Admin platform config                      | Role pickers, GST type on catalogue rows                           | Low-frequency internal admin         |
| Fleet asset filter dialogs                 | Tyre/battery/stock status filters                                  | Filter-only, not booking path        |

## Remaining convertible backlog (priority)

| Priority    | Scope                    | Examples                                                                                  |
| ----------- | ------------------------ | ----------------------------------------------------------------------------------------- |
| P0 residual | Fleet / accounting forms | Activation ledger lines; fleet install store/part pickers                                 |
| P1          | Masters / admin          | Station transporter, vehicle truck type/tyre layout (documented exception), CRM assignees |
| P2          | Index filter strips      | Partload/Broker register party/vehicle/station filters                                    |

Documented exceptions retained until PO prioritizes catalogue-row UX:

- `branch/masters/vehicles/form` truck type / tyre layout (inline Quick Add text link)
- Fleet inventory purchase **line** part pickers on wide tables

## Verification

- Partload bilty Customer-role fix: Pest `PartloadBiltyConsignorWithoutCustomerRoleTest` + related cartage/billing suites.
- Searchable select: static re-audit + targeted browser interaction on converted controls.
- Full native-select elimination **not** claimed; justified exceptions remain.
