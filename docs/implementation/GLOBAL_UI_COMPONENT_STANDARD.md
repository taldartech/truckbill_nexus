# Global UI Component Standard

Stub for shared chrome. Screen-by-screen adoption stays on the UX workflow register. This file does not approve new product surfaces.

## PageShell

`resources/js/components/page-shell.tsx`

- Page title, description, badges, and actions for Management, Branch, and Admin.
- `width`: `full` (default), `wide` (`max-w-7xl`), `form` (`max-w-6xl`).
- `chrome`: `default` left-accent title card, or `compact` for dense toolbars.
- `FormSection` is the paired form block (1, 2, or 3 columns). Do not invent a second page header.

## AppIndexPage

`resources/js/components/app-index-page.tsx`

- `AppIndexPage` — register page frame.
- `AppIndexListCard` — green list header plus toolbar slot.
- `AppIndexFilters` — filter strip submitted as a form.

Index screens use this trio instead of a one-off card.

## MetricCard `href`

`resources/js/components/ui/metric-card.tsx`

- `href` is optional.
- When `href` is set, the card is an Inertia `Link` (cursor, hover ring, focus ring).
- When `href` is omitted, the card stays a static `div`. Existing dashboards are unchanged until a backlog row wires them.

## SearchableCombobox

`resources/js/components/searchable-combobox.tsx`

- Search + select for long master lists.
- Remote preload/search stays inside this component.
- Party, vehicle, and station wrappers sit on top of it.
- Full behaviour: `docs/implementation/GLOBAL_SEARCHABLE_SELECT_STANDARD.md`.

## Quick Add header

`resources/js/components/quick-add-control.tsx` and the combobox label row.

```
Customer *                                      + Add
[ Search and select customer...                    ]
```

- Label on the left. Green `+ Add` text on the right. No bordered button beside the field.
- Render Add only when the create permission or entitlement prop is present. The server still authorizes the create.

## ConfirmationDialog

`resources/js/components/form-confirmation/confirmation-dialog.tsx`

- Shared confirm shell: tone, size, focus, duplicate-submit guard, error slot, optional mandatory remark.
- The operation passes its own review layout as `children`.
- Destructive and financial submits use this shell rather than `window.confirm`.

## NumericInput

`resources/js/components/numeric-input.tsx`

Standard for amount and count entry across monetary, weight, rate, and count fields.

- **Controlled:** `value` + `onChange`.
- **Uncontrolled:** `name` + `defaultValue` (+ optional `onChange`) for FormData / native POST; form reset restores `defaultValue`.
- Wraps `Input` with `type="text"`.
- `inputMode="decimal"` by default, `inputMode="numeric"` when `integer` is set.
- `decimals` defaults to 2 and is applied on blur. Empty, `-`, and `.` stay empty on blur.
- Optional `min` / `max` clamp after blur. Spinner chrome suppressed.
- `onChange` receives the display string. Freight, tax, TDS, and balance math stay in existing services.

**Adopted:** Broker/OwnFleet/Partload/Accounting/Fleet/Admin/Owner applicable fields (CI #230 / Global UX batch), including invoice payment amounts with Fill Net / TDS wired through controlled state.

### NumericInput audit (2026-12-11)

Authoritative per-screen rows: `tests/e2e/certification/global-ux/product-screen-inventory.json` (`issues: native_number_input`).

| Finding                                                                |    Count | Disposition                                                                                                                        |
| ---------------------------------------------------------------------- | -------: | ---------------------------------------------------------------------------------------------------------------------------------- |
| Raw `<input type="number">` under `resources/js/pages`                 |    **0** | —                                                                                                                                  |
| `Field` helper with `type="number"` (`owner/companies/create` TDS day) |    **1** | **OK** — wraps `NumericInput` with `integer` + min/max                                                                             |
| Uncontrolled trip / main-challan POST amounts                          | residual | **Deferred** — documented in searchable-select audit; use `NumericInput` `name` + `defaultValue` when those forms are next touched |

No new native number inputs without PO approval.

## NavCommandPalette

`resources/js/components/nav-command-palette.tsx`

- Ctrl/Cmd+K opens authorized navigation destinations for the active workspace.
- Mounted from `AppTopbar` (sidebar layout). Does not bypass entitlement or permission checks — destinations come from resolved nav builders.
