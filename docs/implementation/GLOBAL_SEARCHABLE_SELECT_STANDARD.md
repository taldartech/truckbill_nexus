# Global Searchable Select Standard

## Purpose

Every applicable user-facing Select supports search + select through shared components. Quick Add is a green text action in the field header row, never a bordered button beside the input.

## Shared components

| Component                                                 | Role                                                                                                                                      |
| --------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| `resources/js/components/searchable-combobox.tsx`         | Core searchable control, remote preload/search, Quick Add header                                                                          |
| `resources/js/components/searchable-party-select.tsx`     | Party roles (Customer, Transporter, Driver, Pump Vendor, …). Billing Customer, Consignor and Consignee selectors search Customer parties. |
| `resources/js/components/searchable-vehicle-select.tsx`   | Vehicles                                                                                                                                  |
| `resources/js/components/searchable-station-select.tsx`   | Stations + station Quick Create                                                                                                           |
| `resources/js/components/geography/state-city-fields.tsx` | State → City dependent pair                                                                                                               |
| `resources/js/components/quick-add-control.tsx`           | Header-row green Add for non-combobox fields                                                                                              |
| `resources/js/components/quick-add-sheet.tsx`             | `QuickAddField` / `QuickAddInlineAction` (green)                                                                                          |

## Approved layout

```
Customer *                                      + Add
[ Search and select customer...                    ]
```

- Label + required indicator left; green `+ Add` right on the same header row.
- Full-width searchable control below.
- Add uses semantic `button` / `a` with text-link styling (`text-brand-green`), no border/fill/card.

## Placeholder standard

Use `Search and select {field}...` (customer, consignor, transporter, truck, goods type, station, …). Avoid vague `Select` / `Choose`.

## Coverage applied this batch

- All `SearchablePartySelect` / `SearchableVehicleSelect` / `SearchableCombobox` call sites inherit the new header Add + preload behaviour.
- Operational conversions to searchable wrappers: Partload stations, enquiry goods/package/vehicle type, OwnFleet route-stop stations, broker payment mode, challan settlement party, **accounting GL ledger lines** (`SearchableLedgerSelect`).
- Quick Add Control call sites updated to header-row `label` prop.

## Exception audit

Full categorized inventory: `docs/implementation/GLOBAL_SEARCHABLE_SELECT_EXCEPTION_AUDIT.md` (HEAD `dbee74d5`, 2026-12-11).

## Justified native Select exceptions

Leave native where search is inappropriate:

- Short static enums (payment term, rate type, Auto/Manual, status, yes/no).
- Pagination page-size controls.
- Dense filter strips on index/archived pages where a full searchable panel adds noise without master search need.
- Radio groups, checkboxes, date inputs, segmented controls.

## Permissions

Add renders only when create entitlement/permission props are present (`createStoreUrl`, role, etc.). Backend authorization remains authoritative.
