# Partload Screen-by-Screen Reconstruction

**Authority:** Product Owner directive (screen-by-screen legacy Partload/Parchun parity).  
**Legacy source (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Evidence root:** `storage/app/e2e/partload-screen-reconstruction/` (gitignored under `storage/app`)  
**Strategy:** One screen fully accepted before the next. Existing Nexus workflow docs are not the source of truth.

## Global prerequisites

| Item                                         | Status    | Commit     | Notes                                                                                                                                                                                                      |
| -------------------------------------------- | --------- | ---------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Shared Date Input / Date Range Filter layout | Corrected | `535aad9f` | `DateInput`, `DateRangeFilterFields`, `Input type=date` min-width 14rem + `display:block`; Partload registers/reports migrated. Browser verified on Inward Register (1920 / 1366 / 390). Filtering intact. |

## Legacy inventory method

Enumerated from:

1. `routes/web.php` resource/report routes
2. `resources/js/Components/Sidebar.vue` navigation
3. `resources/js/Pages/**/*.vue` (106 page files)

**Important inventory correction vs preliminary list:** Legacy does **not** ship separate Consignor / Consignee / Customer masters. A single **Parties** master is titled “Consignees / Customers”. Nexus keeps the approved unified Party master with roles (Broker / OwnFleet / Partload) — do not invent separate Partload-only party apps.

Accounting / subscription / company admin screens exist in legacy but are reconstructed only where they are Partload operational surfaces or already share Nexus Accounting. Pure platform admin is out of Partload reconstruction scope unless a Partload process depends on it.

### Exact Partload operational screen count (legacy Vue pages in scope)

| #   | Screen                                                           | Legacy route                        | Group        | Nexus route (current)                   | Status                                                   |
| --- | ---------------------------------------------------------------- | ----------------------------------- | ------------ | --------------------------------------- | -------------------------------------------------------- |
| 1   | Party Register                                                   | `GET /parties`                      | Masters      | `GET /parties`                          | Complete                                                 |
| 2   | Party Detail                                                     | `GET /parties/{id}`                 | Masters      | `GET /parties/{id}`                     | Pending                                                  |
| 3   | Party Create/Edit (modal on Index; Create/Edit pages also exist) | `POST/PUT /parties`                 | Masters      | `GET/POST /parties/create`, `…/edit`    | Pending                                                  |
| 4   | Station Register                                                 | `GET /stations`                     | Masters      | `GET /stations`                         | Pending                                                  |
| 5   | Station Create/Edit/Detail                                       | `/stations/*`                       | Masters      | `/stations/*`                           | Pending                                                  |
| 6   | Goods Register                                                   | `GET /goods`                        | Masters      | catalogue / goods                       | Pending                                                  |
| 7   | Goods Detail                                                     | `GET /goods/{id}`                   | Masters      | TBD                                     | Pending                                                  |
| 8   | Package Type Register                                            | `GET /package-types`                | Masters      | catalogue                               | Pending                                                  |
| 9   | Package Type Detail                                              | `GET /package-types/{id}`           | Masters      | TBD                                     | Pending                                                  |
| 10  | Group Register                                                   | `GET /groups`                       | Masters      | TBD / party groups                      | Pending                                                  |
| 11  | Group Detail                                                     | `GET /groups/{id}`                  | Masters      | TBD                                     | Pending                                                  |
| 12  | Truck Register                                                   | `GET /trucks`                       | Masters      | `GET /vehicles` (or fleet)              | Pending                                                  |
| 13  | Truck Create/Edit/Detail                                         | `/trucks/*`                         | Masters      | vehicles                                | Pending                                                  |
| 14  | Truck Type Register                                              | `GET /truck-types`                  | Masters      | vehicle types                           | Pending                                                  |
| 15  | Truck Type Detail                                                | `GET /truck-types/{id}`             | Masters      | TBD                                     | Pending                                                  |
| 16  | Agent Register                                                   | `GET /agents`                       | Masters      | agents / parties                        | Pending                                                  |
| 17  | Agent Detail                                                     | `GET /agents/{id}`                  | Masters      | TBD                                     | Pending                                                  |
| 18  | Bank Account Register                                            | `GET /bank-accounts`                | Accounts     | Accounting bank/cash                    | Pending                                                  |
| 19  | Bank Account Detail                                              | `GET /bank-accounts/{id}`           | Accounts     | Accounting                              | Pending                                                  |
| 20  | Quick Search                                                     | `GET /quick-bilty-search`           | Ops          | Unified Quick Bilty Search (all models) | Implemented — see `QUICK_BILTY_SEARCH_IMPLEMENTATION.md` |
| 21  | Bilty Register                                                   | `GET /bilties`                      | Bilty        | `GET /partload/bilties`                 | Pending                                                  |
| 22  | Bilty Create                                                     | `GET /bilties/create`               | Bilty        | `GET /partload/bilties/create`          | Pending                                                  |
| 23  | Bilty Edit                                                       | `GET /bilties/{id}/edit`            | Bilty        | edit                                    | Pending                                                  |
| 24  | Bilty Detail                                                     | `GET /bilties/{id}`                 | Bilty        | show                                    | Pending                                                  |
| 25  | Bilty Print                                                      | `GET /bilties/{id}/print`           | Bilty        | print                                   | Pending                                                  |
| 26  | Loading Report (print-only create)                               | `GET /loading-reports`              | Ops          | TBD / challan print path                | Pending                                                  |
| 27  | Challan Register                                                 | `GET /challans`                     | Challan      | `GET /partload/challans`                | Pending                                                  |
| 28  | Challan Create                                                   | `GET /challans/create`              | Challan      | create                                  | Pending                                                  |
| 29  | Challan Edit                                                     | `GET /challans/{id}/edit`           | Challan      | edit                                    | Pending                                                  |
| 30  | Challan Detail                                                   | `GET /challans/{id}`                | Challan      | show                                    | Pending                                                  |
| 31  | Challan Print                                                    | `GET /challans/{id}/print`          | Challan      | print                                   | Pending                                                  |
| 32  | Main Challan Register                                            | `GET /main-challans`                | Main Challan | `GET /partload/main-challans`           | Pending                                                  |
| 33  | Main Challan Create                                              | `GET /main-challans/create`         | Main Challan | create                                  | Pending                                                  |
| 34  | Main Challan Edit                                                | `GET /main-challans/{id}/edit`      | Main Challan | edit                                    | Pending                                                  |
| 35  | Main Challan Detail                                              | `GET /main-challans/{id}`           | Main Challan | show                                    | Pending                                                  |
| 36  | Main Challan Print                                               | `GET /main-challans/{id}/print`     | Main Challan | print                                   | Pending                                                  |
| 37  | Inward Register                                                  | `GET /inward-registers`             | Inward       | `GET /partload/inwards`                 | Pending                                                  |
| 38  | Inward Create (Goods Receipt)                                    | `GET /inward-registers/create`      | Inward       | create                                  | Pending                                                  |
| 39  | Inward Edit                                                      | `GET /inward-registers/{id}/edit`   | Inward       | edit if authorized                      | Pending                                                  |
| 40  | Inward Detail                                                    | `GET /inward-registers/{id}`        | Inward       | show                                    | Pending                                                  |
| 41  | Delivery Receipt Register                                        | `GET /delivery-receipts`            | DR           | `GET /partload/delivery-receipts`       | Pending                                                  |
| 42  | Delivery Receipt Create                                          | `GET /delivery-receipts/create`     | DR           | create                                  | Pending                                                  |
| 43  | Delivery Receipt Edit                                            | `GET /delivery-receipts/{id}/edit`  | DR           | edit                                    | Pending                                                  |
| 44  | Delivery Receipt Detail                                          | `GET /delivery-receipts/{id}`       | DR           | show                                    | Pending                                                  |
| 45  | Delivery Receipt Print                                           | `GET /delivery-receipts/{id}/print` | DR           | print                                   | Pending                                                  |
| 46  | Invoice Register                                                 | `GET /invoices`                     | Billing      | `GET /invoices`                         | Pending                                                  |
| 47  | Invoice Create                                                   | `GET /invoices/create`              | Billing      | create                                  | Pending                                                  |
| 48  | Invoice Edit                                                     | `GET /invoices/{id}/edit`           | Billing      | edit                                    | Pending                                                  |
| 49  | Invoice Detail                                                   | `GET /invoices/{id}`                | Billing      | show                                    | Pending                                                  |
| 50  | Invoice Print                                                    | `GET /invoices/{id}/print`          | Billing      | print                                   | Pending                                                  |
| 51  | Invoice Pending Bilties                                          | `GET /invoices/pending-bilties`     | Billing      | eligibility                             | Pending                                                  |
| 52  | Report — Bilty Register                                          | `GET /reports/bilty-register`       | Reports      | `GET /partload/reports`                 | Pending                                                  |
| 53  | Report — Challan Register                                        | `GET /reports/challan-register`     | Reports      | partload reports                        | Pending                                                  |
| 54  | Report — Party Ledger                                            | `GET /reports/party-ledger`         | Reports      | accounting / partload                   | Pending                                                  |
| 55  | Report — Vendor Ledger                                           | `GET /reports/vendor-ledger`        | Reports      | TBD                                     | Pending                                                  |
| 56  | Report — Agent Ledger                                            | `GET /reports/agent-ledger`         | Reports      | TBD                                     | Pending                                                  |
| 57  | Report — Cash/Bank Book                                          | `GET /reports/cash-bank-book`       | Reports      | accounting                              | Pending                                                  |
| 58  | Voucher Register (ops vouchers)                                  | `GET /vouchers`                     | Vouchers     | accounting / broker vouchers            | Pending                                                  |
| 59  | Voucher Create/Edit/Detail                                       | `/vouchers/*`                       | Vouchers     | accounting                              | Pending                                                  |

**Total legacy Partload operational screens in this register:** 59  
**Total reviewed:** 1 (Party Register)  
**Total reconstructed / accepted:** 1

Driver pages exist in legacy (`Drivers/*`) but are not linked in the Partload sidebar; treat as out-of-nav unless an operational dependency is proven.

## Acceptance register

| Screen                    | Legacy Reviewed | Process Replicated | UI Replicated | Financial Verified | Browser Verified | Responsive Verified         | Commit                  | Status   |
| ------------------------- | --------------- | ------------------ | ------------- | ------------------ | ---------------- | --------------------------- | ----------------------- | -------- |
| Date Input (global infra) | N/A             | N/A                | Yes           | N/A                | Yes              | Yes                         | `535aad9f`              | Complete |
| 1. Party Register         | Yes (code)      | Yes                | Yes           | N/A                | Yes              | Yes (1440 / stacked mobile) | `a3a17a3f` + `2aae7f27` | Complete |

## Screen 1 — Party Register (work notes)

### Legacy behaviour (code + UI)

- Sidebar: Masters → Parties (`/parties`), title **Consignees / Customers**
- Card title: **Manage Parties (Consignees/Customers)**
- Filters: search (name, GST, mobile)
- Desktop columns: Sr No., Name (link), GST Number, Mobile, Actions (edit modal / delete)
- Create/Edit: modal on the index (`SearchableSelect` group/state/city, required name/address/state/city/mobile, optional email/GST, consider for accounting, party charge defaults)
- Bulk Upload CSV
- Soft delete with keyboard confirm + remark

### Nexus behaviour (accepted)

- Masters → Party Master (`/parties`): **Manage Parties** + subtitle **Consignees / Customers**
- Filters: search, role, state, city, status (superset of legacy search)
- Columns: Sr No., Name (link), Roles, Mobile, Location, GST Number, Book Balance (when entitled), Status, Actions
- Bulk upload: CSV template + modal (legacy headers; Group ignored — no Nexus party groups; XLSX deferred — no PhpSpreadsheet)
- Create/Edit remain dedicated pages (approved modern UX; tracked as screens 2–3)

### Field-level matrix (Register list)

| Field                                    | Legacy Behaviour       | Nexus Behaviour                                  | Correction                                                                                                                                                                                                                                                                                                                                                                                           |
| ---------------------------------------- | ---------------------- | ------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Screen title                             | Consignees / Customers | Manage Parties + Consignees / Customers          | Aligned                                                                                                                                                                                                                                                                                                                                                                                              |
| Search                                   | name / GST / mobile    | name / contact / phone / GSTIN / PAN             | Keep Nexus (superset)                                                                                                                                                                                                                                                                                                                                                                                |
| Role filter                              | none                   | role select                                      | Keep (unified master)                                                                                                                                                                                                                                                                                                                                                                                |
| Sr No.                                   | yes                    | yes                                              | Aligned                                                                                                                                                                                                                                                                                                                                                                                              |
| Name                                     | link to show           | link to show + contact person                    | Aligned                                                                                                                                                                                                                                                                                                                                                                                              |
| GST                                      | GST Number             | GST Number                                       | Aligned                                                                                                                                                                                                                                                                                                                                                                                              |
| Mobile                                   | Mobile                 | Mobile                                           | Aligned                                                                                                                                                                                                                                                                                                                                                                                              |
| Roles / Location / Status / Book Balance | absent                 | present                                          | Keep (approved Nexus)                                                                                                                                                                                                                                                                                                                                                                                |
| Actions                                  | edit modal + delete    | view / edit page / delete / book balance         | Keep page navigation                                                                                                                                                                                                                                                                                                                                                                                 |
| Bulk Upload                              | CSV/XLSX               | .xlsx template (ZipArchive CF) + CSV/XLSX upload | Template columns follow Party form by role, including Driver Type and permanent-driver fields; State/City optional for Driver and Vendor; unknown cities are created under an existing State; TDS remark required when TDS % filled; upload accepts CSV and XLSX; Roles dropdown lists the UI-selected roles; State dropdown lists existing states; Driver Type dropdown lists permanent / temporary |

### Acceptance evidence

- Commits: `a3a17a3f` (layout), `2aae7f27` (bulk upload + Pest)
- Nexus browser: register + Bulk upload dialog at 1440×900; no page overflow-X
- Tests: `tests/Feature/PartyBulkUploadTest.php` passing
- Legacy live browser blocked by PHP 8.5 deprecation HTML (read-only repo); behaviour taken from legacy Vue/controller sources

### Approved divergences retained

- Dedicated create/edit pages instead of index modal
- Unified multi-role Party master (not Consignee-only)
- Group column ignored on import (no Groups master in Nexus)
- Upload accepts CSV and XLSX; .xlsx template uses ZipArchive OOXML + conditional formatting (no PhpSpreadsheet)
- Transporter / Truck Owner bulk rows: TDS Percentage stays optional; filling it requires TDS Adjustment Remark (same as Party form override)

## Master bulk upload — Station and Truck

Nexus Station Master (`/stations`) and Truck Master (`/vehicles`) now include Bulk upload using the same CSV/XLSX pattern as Party Master.

- Station required columns: Station Name, State, City. Optional: Default Transporter, Active. State must already exist; missing cities are created under the matched State.
- Truck required columns: Truck Number, Ownership (`own` / `market`). Own rows also require Truck Type and Tyre Layout. Market rows follow Rules §25: Truck Number mandatory; Truck Owner, Truck Type, Driver and Registration Date optional.
- Templates are `.xlsx` (ZipArchive OOXML). Upload accepts `.csv` and `.xlsx`. Row errors are returned together.
- Station and Party bulk upload may create a missing City under an existing State only when the row itself is saved. A failed row does not leave a newly created city behind. Truck Type, Tyre Layout, and parties are looked up and are not created by upload. Soft-deleted truck registrations may be reused; active duplicates are rejected.
- Station template State / Default Transporter, and Truck template Ownership / Truck Type / Tyre Layout / Driver, use Excel dropdowns. State lists existing states. Driver lists existing Drivers.
- Truck template formats Registration Date as a date and Manufacture Year as a year number so Excel does not convert 2025 into a 1905 date.
