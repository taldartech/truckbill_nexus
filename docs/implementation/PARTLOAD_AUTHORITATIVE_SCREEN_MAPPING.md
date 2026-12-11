# Partload — Authoritative Screen Mapping

**Legacy root:** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Evidence:** Source (Vue pages + controllers). Browser screenshots: Pending until legacy stack runs.

| Legacy Screen               | Legacy Route                | Controller                | View                          | Heading / Menu          | Nexus Route (current)                | Mapping notes                                                                      |
| --------------------------- | --------------------------- | ------------------------- | ----------------------------- | ----------------------- | ------------------------------------ | ---------------------------------------------------------------------------------- |
| Bilty Index                 | `/bilties`                  | `BiltyController@index`   | `Bilties/Index.vue`           | OPERATIONS → Bilty      | `/partload/bilties`                  | Columns: Number, Date, From–To, Parties, Amount, Status, Actions                   |
| Bilty Create                | `/bilties/create`           | `create`                  | `Bilties/Create.vue`          | Create Bilty (Booking)  | `/partload/bilties/create`           | Sections: Booking → Parties → Goods → Charges & Total → Shipment                   |
| Bilty Edit/Show             | `/bilties/{id}/edit`        | edit/show                 | Edit/Show                     | —                       | `/partload/bilties/{id}`             | Edit allowed until soft-delete; no status picker in UI                             |
| Bilty Print                 | `/bilties/{id}/print`       | print                     | Blade                         | —                       | `/partload/bilties/{id}/print`       | Copy config via `BiltyPrint`                                                       |
| Loading Report              | `/loading-reports`          | `LoadingReportController` | `LoadingReports/Create.vue`   | OPERATIONS              | `/partload/loading-reports/create`   | Print-only; Nexus wrongly under Reports nav                                        |
| Challan Index               | `/challans`                 | index                     | `Challans/Index.vue`          | OPERATIONS              | `/partload/challans`                 | Status filter includes Created / In Progress / Completed / Cancelled               |
| Challan Create              | `/challans/create`          | create                    | `Challans/Create.vue`         | Create Challan          | `/partload/challans/create`          | Route & Vehicle → Loading Items → Charges & Total → Remark                         |
| Challan Print               | `/challans/{id}/print`      | print                     | Blade                         | —                       | `/partload/challans/{id}/print`      |                                                                                    |
| Main Challan Index          | `/main-challans`            | index                     | `MainChallans/Index.vue`      | OPERATIONS              | `/partload/main-challans`            |                                                                                    |
| Main Challan Create         | `/main-challans/create`     | create                    | `MainChallans/Create.vue`     | Create Main Challan     | `/partload/main-challans/create`     | Linked Challans; Charges (legacy To Account / Balance — Nexus MC removal approved) |
| Inward Index                | `/inward-registers`         | index                     | `InwardRegisters/Index.vue`   | TRANSACTIONS            | `/partload/inwards`                  | Manual register list                                                               |
| Inward Create               | `/inward-registers/create`  | create                    | `InwardRegisters/Create.vue`  | Create Inward Register  | `/partload/inwards/create`           | Typed challan fields + manual GR lines                                             |
| Delivery Receipt Index      | `/delivery-receipts`        | index                     | `DeliveryReceipts/Index.vue`  | TRANSACTIONS            | `/partload/delivery-receipts`        |                                                                                    |
| Delivery Receipt Create     | `/delivery-receipts/create` | create                    | `DeliveryReceipts/Create.vue` | Create Delivery Receipt | `/partload/delivery-receipts/create` | GR select from inward delivery lines                                               |
| Invoice Index               | `/invoices`                 | index                     | `Invoices/Index.vue`          | TRANSACTIONS            | `/invoices` (unified FTL)            | Storage unified is approved Nexus enhancement                                      |
| Invoice Create              | `/invoices/create`          | create                    | `Invoices/Create.vue`         | —                       | `/invoices/ftl/create`               | TBB bilty picker by consignor                                                      |
| Party / Station / Goods / … | masters routes              | *Controller               | `Parties/*` etc.              | MASTER DATA             | `/parties`, `/stations`, …           | Shared Nexus masters                                                               |
| Reports (ops registers)     | `/reports/*`                | ReportController          | Reports                       | REPORTS                 | `/partload/reports`                  | Separate from accounting reports                                                   |

## Nexus-only / incorrectly introduced screens

| Screen           | Nexus path                          | Assessment                                                                   |
| ---------------- | ----------------------------------- | ---------------------------------------------------------------------------- |
| Pending Loading  | `/partload/pending-loading`         | Useful pool; not a legacy top-level menu item — keep as secondary/report aid |
| In Transit       | `/partload/in-transit`              | Same                                                                         |
| Pending Delivery | `/partload/pending-delivery`        | Same                                                                         |
| Archived Bilties | `/trips/archived?workflow=partload` | Nexus archive model                                                          |

## Field-order references (create)

### Bilty (`Bilties/Create.vue`)

1. Booking — number, date, payment (+ mode/bank), from/to station
2. Parties — consignor, consignee
3. Goods — goods, packing, pkg, weights, rate, freight
4. Charges & Total — charges, GST, advance, total
5. Shipment — marka, delivery agent, declared value, e-way

### Challan (`Challans/Create.vue`)

1. Route & Vehicle — number, date, stations, truck, driver
2. Loading Items — GR/Bilty selection (booking + crossing)
3. Charges & Total — labour, kat, home delivery, truck freight, cash, Delivery At, To (Account)
4. Remark

### Inward (`InwardRegisters/Create.vue`)

1. Register & Route — inward no, date, stations, **challan no/date**, truck, driver
2. Add Entry — GR fields + basis of booking + freight
3. Entries table

### Delivery Receipt (`DeliveryReceipts/Create.vue`)

1. Receipt Details — number, date, GR, payment mode, consignee
2. Charges
3. GST & Total
