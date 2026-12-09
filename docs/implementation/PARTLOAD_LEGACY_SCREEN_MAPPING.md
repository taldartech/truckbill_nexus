# Partload Legacy Screen Mapping

**Baseline HEAD (start of assignment):** `bed8c5188f260242ec5075aa0fa53d9b8907d268`  
**Final UI correction baseline:** `416df4e77628c3ebaadc0cf2f8de1398159ddb0d`  
**Legacy reference (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Date:** 9 December 2026  
**Status:** Living register — Add Bilty party/goods/Quick Add visual defects corrected; print PDF parity still open

## Mapping legend

| Status   | Meaning                                                                     |
| -------- | --------------------------------------------------------------------------- |
| Complete | Route + domain + UI present; needs certification evidence                   |
| Partial  | Implemented with known gaps / UI defects                                    |
| Missing  | Legacy surface has no Nexus equivalent yet                                  |
| Deferred | Out of Partload scope (e.g. Partload Expense DEC-005) or Accounting-generic |

---

## 1. Operational workflow (legacy-supported)

```
Partload Bilty
  → Pending Loading (eligible pool)
  → Challan (consolidate Bilties / Inwards)
  → Main Challan (optional line-haul consolidation of Draft Challans)
  → Dispatch (Challan and/or Main Challan)
  → In Transit
  → Inward (receiving branch Goods Receipt)
  → Pending Delivery
  → Delivery Receipt (+ To Pay collection where applicable)
  → Partload Invoice (eligible TBB / billed freight)
  → Customer Payment / Receipt
  → Ledger reconciliation (shared accounting when enabled)
```

Alternative paths preserved from legacy:

- Direct delivery eligibility after inward without Main Challan.
- Partial inward / subsequent receipts where domain supports remaining quantity.
- Challan-only dispatch without Main Challan.
- Base Partload Bilty without Challan/Inward add-ons (subscription matrix).

---

## 2. Screen inventory

### 2.1 Masters (shared — not Partload-exclusive)

| Legacy route      | Legacy controller       | Legacy view            | Nexus route                   | Nexus page                        | Functional                        | UI       | Gaps                                                                                                                 |
| ----------------- | ----------------------- | ---------------------- | ----------------------------- | --------------------------------- | --------------------------------- | -------- | -------------------------------------------------------------------------------------------------------------------- |
| `parties.*`       | `PartyController`       | `Pages/Parties/*`      | `branch.parties.*`            | `branch/masters/parties/*`        | Complete                          | Complete | Quick Add permission fix already landed (`bed8c518`)                                                                 |
| `stations.*`      | `StationController`     | `Pages/Stations/*`     | `branch.stations.*`           | `branch/masters/stations/*`       | Complete                          | Complete | Owner-scoped create permission-based                                                                                 |
| `goods.*`         | `GoodController`        | `Pages/Goods/*`        | `branch.goods-types.*`        | `branch/masters/catalogue-type/*` | Complete                          | Complete | —                                                                                                                    |
| `package-types.*` | `PackageTypeController` | `Pages/PackageTypes/*` | `branch.package-types.*`      | catalogue-type                    | Complete                          | Complete | —                                                                                                                    |
| `trucks.*`        | `TruckController`       | `Pages/Trucks/*`       | `branch.vehicles.*`           | `branch/masters/vehicles/*`       | Complete                          | Complete | —                                                                                                                    |
| `truck-types.*`   | `TruckTypeController`   | `Pages/TruckTypes/*`   | `branch.truck-types.*`        | catalogue-type                    | Complete                          | Complete | —                                                                                                                    |
| `drivers.*`       | `DriverController`      | `Pages/Drivers/*`      | Party Driver role             | parties + vehicle drivers         | Complete                          | Complete | —                                                                                                                    |
| `bank-accounts.*` | `BankAccountController` | `Pages/BankAccounts/*` | `branch.bank-cash-accounts.*` | bank-cash                         | Complete                          | Complete | —                                                                                                                    |
| `agents.*`        | `AgentController`       | `Pages/Agents/*`       | —                             | —                                 | Missing as dedicated Agent master | —        | Station default transporter / party roles cover operational need; dedicated Agent module not in Nexus Partload scope |

### 2.2 Partload Bilty

| Legacy                                                          | Nexus                                                                       | Functional | UI       | Required correction                                        |
| --------------------------------------------------------------- | --------------------------------------------------------------------------- | ---------- | -------- | ---------------------------------------------------------- |
| `bilties.index` → `BiltyController@index` → `Bilties/Index.vue` | `branch.partload.bilties.index` → `partload/bilties/index.tsx`              | Complete   | Partial  | Column polish, freight no-view, empty/loading states cert  |
| `bilties.create` → `Create.vue`                                 | `branch.partload.bilties.create` → `create.tsx` + `partload-bilty-form.tsx` | Complete   | Partial  | Compact layout, goods-row UX, confirmation cert, Quick Add |
| `bilties.edit` → `Edit.vue`                                     | `branch.partload.bilties.edit`                                              | Complete   | Partial  | Status-gated fields, edit reason, change highlighting      |
| `bilties.show` → `Show.vue`                                     | `branch.partload.bilties.show`                                              | Complete   | Partial  | Linked Challan/Inward/DR/Invoice panel completeness        |
| `bilties.print` → `prints/bilty.blade.php`                      | `branch.partload.bilties.print` → `print.tsx`                               | Partial    | Partial  | Side-by-side print parity + multi-copy                     |
| Cancel / destroy (controller actions)                           | `cancel` / `destroy` routes + dialogs                                       | Complete   | Complete | Restriction matrix cert                                    |

### 2.3 Challan

| Legacy                                        | Nexus                            | Functional | UI       | Required correction                                                                   |
| --------------------------------------------- | -------------------------------- | ---------- | -------- | ------------------------------------------------------------------------------------- |
| `challans.index`                              | `branch.partload.challans.index` | Complete   | Partial  | Register columns / filters                                                            |
| `challans.create` / `Edit.vue`                | create/edit + `challan-form.tsx` | Complete   | Partial  | Unified Bilty+Inward selection, Select All, remove legacy balance UX where superseded |
| `challans.show`                               | show                             | Complete   | Partial  | Totals reconciliation display                                                         |
| `challans.print` → `prints/challan.blade.php` | print                            | Partial    | Partial  | Print parity                                                                          |
| Dispatch / cancel                             | `dispatch` / `cancel`            | Complete   | Complete | Concurrency + status cert                                                             |

**Legacy fields to remove from Main Challan (PO §25); review Challan parity:**

- `Total Balance Amt. (Cr/Dr)` — present in legacy Challan Create/Edit; Nexus must not reintroduce.
- `To (Account)` — present in legacy Challan/Main Challan; **remove from Main Challan UI** while preserving legitimate settlement math if still required server-side for Challan-only settlement.

### 2.4 Main Challan

| Legacy                          | Nexus                             | Functional | UI      | Required correction                                       |
| ------------------------------- | --------------------------------- | ---------- | ------- | --------------------------------------------------------- |
| `main-challans.*`               | `branch.partload.main-challans.*` | Complete   | Partial | Remove To (Account) UI; eligible Challan selection; print |
| `prints/main_challan.blade.php` | `main-challans/print.tsx`         | Partial    | Partial | Print parity                                              |

### 2.5 Loading / Dispatch / Transit

| Legacy                           | Nexus                               | Functional | UI       | Required correction           |
| -------------------------------- | ----------------------------------- | ---------- | -------- | ----------------------------- |
| `loading-reports.create` / print | `branch.partload.loading-reports.*` | Complete   | Partial  | Workspace efficiency          |
| (Pending pool — Nexus addition)  | `pending-loading`                   | Complete   | Partial  | Align with Challan create CTA |
| (In transit — Nexus addition)    | `in-transit`                        | Complete   | Partial  | Dispatch status accuracy      |
| Dispatch on Challan/Main         | POST dispatch                       | Complete   | Complete | Duplicate dispatch rejection  |

### 2.6 Inward

| Legacy                                     | Nexus                       | Functional | UI      | Required correction                                 |
| ------------------------------------------ | --------------------------- | ---------- | ------- | --------------------------------------------------- |
| `inward-registers.*` → `InwardRegisters/*` | `branch.partload.inwards.*` | Complete   | Partial | Mandatory GR fields, discrepancy UX, partial inward |
| —                                          | show                        | Complete   | Partial | Reconciliation panel                                |

### 2.7 Delivery Receipt

| Legacy                              | Nexus                                 | Functional | UI       | Required correction                        |
| ----------------------------------- | ------------------------------------- | ---------- | -------- | ------------------------------------------ |
| `delivery-receipts.*`               | `branch.partload.delivery-receipts.*` | Complete   | Partial  | To Pay collection, partial delivery, print |
| `delivery-receipts.gr-lookup`       | `gr-lookup`                           | Complete   | Complete | —                                          |
| `prints/delivery_receipt.blade.php` | print                                 | Partial    | Partial  | Print parity                               |
| Pending delivery pool               | `pending-delivery`                    | Complete   | Partial  | CTA into DR create                         |

### 2.8 Invoice & payment

| Legacy                            | Nexus                                        | Functional | UI      | Required correction                           |
| --------------------------------- | -------------------------------------------- | ---------- | ------- | --------------------------------------------- |
| `invoices.*` + `pending-bilties`  | `branch.partload.invoices.*`                 | Complete   | Partial | Eligibility, GST, duplicate prevention, print |
| `prints/invoice.blade.php`        | invoice print                                | Partial    | Partial | Print parity                                  |
| Invoice payments                  | `payments` + payment print                   | Complete   | Partial | Partial/final/reversal cert                   |
| Legacy `vouchers.*` (operational) | Shared Bank/Cash + Partload payment services | Partial    | —       | Do not reuse Broker voucher auth for Partload |

### 2.9 Reports

| Legacy                     | Nexus                                 | Functional | UI      | Required correction                        |
| -------------------------- | ------------------------------------- | ---------- | ------- | ------------------------------------------ |
| `reports/bilty-register`   | `partload/reports` (multi-report hub) | Partial    | Partial | Report-type coverage + 7-day default       |
| `reports/challan-register` | hub                                   | Partial    | Partial | —                                          |
| `reports/party-ledger`     | Accounting / Partload reports         | Partial    | Partial | Shared ledger; Partload filters            |
| `reports/vendor-ledger`    | Accounting                            | Deferred   | —       | Shared ACC                                 |
| `reports/agent-ledger`     | —                                     | Missing    | —       | Agent ledger if Agents remain out of scope |
| `reports/cash-bank-book`   | Accounting cash/bank                  | Deferred   | —       | Shared ACC                                 |

### 2.10 Prints (legacy Blade)

| Legacy print                                    | Nexus                         | Status                      |
| ----------------------------------------------- | ----------------------------- | --------------------------- |
| `prints/bilty.blade.php` (+ bilty-copy partial) | `partload/bilties/print.tsx`  | Partial — certify populated |
| `prints/challan.blade.php`                      | `challans/print.tsx`          | Partial                     |
| `prints/main_challan.blade.php`                 | `main-challans/print.tsx`     | Partial                     |
| `prints/loading_report.blade.php`               | `loading-reports/print.tsx`   | Partial                     |
| `prints/delivery_receipt.blade.php`             | `delivery-receipts/print.tsx` | Partial                     |
| `prints/invoice.blade.php`                      | invoice print                 | Partial                     |
| Payment receipt                                 | invoice payment print         | Partial                     |

---

## 3. Counts (initial)

| Category                                                                              | Count                        |
| ------------------------------------------------------------------------------------- | ---------------------------- |
| Legacy operational Vue screens (Bilty/Challan/Main/Inward/DR/Invoice/Loading/Reports) | **30** page files            |
| Legacy print Blade templates                                                          | **6** (+ partials)           |
| Nexus Partload React pages                                                            | **32**                       |
| Nexus Partload HTTP routes                                                            | **55**                       |
| Dedicated Agent master screens                                                        | Legacy only (not mapped 1:1) |

---

## 4. Priority defect themes (pre-certification)

1. Main Challan **To (Account)** still exposed in UI — remove per PO §25.
2. Challan/Main confirmation and totals must be server-authoritative.
3. Print formats need populated side-by-side evidence vs legacy Blade.
4. Subscription add-on matrix (Challan / Inward-DR) must hide + reject.
5. No-Freight View must redact props/API/print/export (not CSS-only).
6. Quick Add masters — preserve permission-based owner-scoped create.
7. Report hub completeness vs legacy register set.
8. Concurrent allocation / dispatch / invoice / payment races.

---

## 5. Related documents

- `PARTLOAD_OPERATIONAL_WORKFLOW.md`
- `PARTLOAD_UI_CORRECTION_REGISTER.md`
- `PARTLOAD_PRINT_FORMAT_MAPPING.md`
- `PARTLOAD_FINANCIAL_RECONCILIATION.md`
- `PARTLOAD_CERTIFICATION_REPORT.md`
