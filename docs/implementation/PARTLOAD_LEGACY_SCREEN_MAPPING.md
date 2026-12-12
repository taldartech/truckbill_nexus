# Partload Legacy Screen Mapping

**Baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Prior UI correction baseline:** `416df4e77628c3ebaadc0cf2f8de1398159ddb0d`  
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

| Classification       | Meaning                                                                          |
| -------------------- | -------------------------------------------------------------------------------- |
| Complete parity      | Legacy workflow and Nexus domain behaviour align; certification evidence pending |
| Partial parity       | Nexus present; gaps in UX, print, or undocumented edge cases                     |
| Incorrect UI         | Wrong chrome, labels, or layout vs legacy                                        |
| Incorrect workflow   | Domain/route mismatch vs legacy (fixed items noted in status column)             |
| Approved intentional | PO-approved divergence (e.g. unified FTL invoice storage)                        |
| Missing              | No Nexus surface                                                                 |
| Deferred             | Shared Accounting / out of Partload module scope                                 |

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

| Legacy route | Legacy controller | Legacy view | Nexus route | Nexus page | Classification | Functional | UI | Gaps |
| ----------------- | ----------------------- | ---------------------- | ----------------------------- | --------------------------------- | --------------------------------- | -------- | -------------------------------------------------------------------------------------------------------------------- |
| `parties.*` | `PartyController` | `Pages/Parties/*` | `branch.parties.*` | `branch/masters/parties/*` | Complete parity | Complete | Complete | Quick Add permission fix already landed (`bed8c518`) |
| `stations.*` | `StationController` | `Pages/Stations/*` | `branch.stations.*` | `branch/masters/stations/*` | Complete parity | Complete | Complete | Owner-scoped create permission-based |
| `goods.*` | `GoodController` | `Pages/Goods/*` | `branch.goods-types.*` | `branch/masters/catalogue-type/*` | Complete parity | Complete | Complete | — |
| `package-types.*` | `PackageTypeController` | `Pages/PackageTypes/*` | `branch.package-types.*` | catalogue-type | Complete parity | Complete | Complete | — |
| `trucks.*` | `TruckController` | `Pages/Trucks/*` | `branch.vehicles.*` | `branch/masters/vehicles/*` | Complete parity | Complete | Complete | — |
| `truck-types.*` | `TruckTypeController` | `Pages/TruckTypes/*` | `branch.truck-types.*` | catalogue-type | Complete parity | Complete | Complete | — |
| `drivers.*` | `DriverController` | `Pages/Drivers/*` | Party Driver role | parties + vehicle drivers | Approved intentional | Complete | Complete | Nexus party driver master vs legacy free-text `driver_name` |
| `bank-accounts.*` | `BankAccountController` | `Pages/BankAccounts/*` | `branch.bank-cash-accounts.*` | bank-cash | Complete parity | Complete | Complete | — |
| `agents.*` | `AgentController` | `Pages/Agents/*` | — | — | Missing | Missing as dedicated Agent master | — | Station default transporter / party roles cover operational need; dedicated Agent module not in Nexus Partload scope |

### 2.2 Partload Bilty

| Legacy                                                          | Nexus                                                                       | Classification | Functional | UI       | Required correction                                        |
| --------------------------------------------------------------- | --------------------------------------------------------------------------- | -------------- | ---------- | -------- | ---------------------------------------------------------- |
| `bilties.index` → `BiltyController@index` → `Bilties/Index.vue` | `branch.partload.bilties.index` → `partload/bilties/index.tsx`              | Partial parity | Complete   | Partial  | Column polish, freight no-view, empty/loading states cert  |
| `bilties.create` → `Create.vue`                                 | `branch.partload.bilties.create` → `create.tsx` + `partload-bilty-form.tsx` | Partial parity | Complete   | Partial  | Compact layout, goods-row UX, confirmation cert, Quick Add |
| `bilties.edit` → `Edit.vue`                                     | `branch.partload.bilties.edit`                                              | Partial parity | Complete   | Partial  | Status-gated fields, edit reason, change highlighting      |
| `bilties.show` → `Show.vue`                                     | `branch.partload.bilties.show`                                              | Partial parity | Complete   | Partial  | Linked Challan/Inward/DR/Invoice panel completeness        |
| `bilties.print` → `prints/bilty.blade.php`                      | `branch.partload.bilties.print` → `print.tsx`                               | Partial parity | Partial    | Partial  | Side-by-side print parity + multi-copy                     |
| Cancel / destroy (controller actions)                           | `cancel` / `destroy` routes + dialogs                                       | Partial parity | Complete   | Complete | See `PARTLOAD_STATUS_TRANSITION_MATRIX.md` §9 Pending gaps |

### 2.3 Challan

| Legacy                                        | Nexus                            | Classification  | Functional | UI       | Required correction                                                                   |
| --------------------------------------------- | -------------------------------- | --------------- | ---------- | -------- | ------------------------------------------------------------------------------------- |
| `challans.index`                              | `branch.partload.challans.index` | Partial parity  | Complete   | Partial  | Register columns / filters                                                            |
| `challans.create` / `Edit.vue`                | create/edit + `challan-form.tsx` | Partial parity  | Complete   | Partial  | Unified Bilty+Inward selection, Select All, remove legacy balance UX where superseded |
| `challans.show`                               | show                             | Partial parity  | Complete   | Partial  | Totals reconciliation display                                                         |
| `challans.print` → `prints/challan.blade.php` | print                            | Partial parity  | Partial    | Partial  | Print parity                                                                          |
| Dispatch / cancel                             | `dispatch` / `cancel`            | Complete parity | Complete   | Complete | Domain rules in `PARTLOAD_STATUS_TRANSITION_MATRIX.md`                                |

**Legacy fields to remove from Main Challan (PO §25); review Challan parity:**

- `Total Balance Amt. (Cr/Dr)` — present in legacy Challan Create/Edit; Nexus must not reintroduce.
- `To (Account)` — present in legacy Challan/Main Challan; **remove from Main Challan UI** while preserving legitimate settlement math if still required server-side for Challan-only settlement.

### 2.4 Main Challan

| Legacy                          | Nexus                             | Classification | Functional | UI      | Required correction                                                          |
| ------------------------------- | --------------------------------- | -------------- | ---------- | ------- | ---------------------------------------------------------------------------- |
| `main-challans.*`               | `branch.partload.main-challans.*` | Partial parity | Complete   | Partial | Optional hub path — see `PARTLOAD_OPERATIONAL_WORKFLOW.md` §2; Main optional |
| `prints/main_challan.blade.php` | `main-challans/print.tsx`         | Partial parity | Partial    | Partial | Print parity                                                                 |

### 2.5 Loading / Dispatch / Transit

| Legacy                           | Nexus                               | Classification       | Functional | UI       | Required correction           |
| -------------------------------- | ----------------------------------- | -------------------- | ---------- | -------- | ----------------------------- |
| `loading-reports.create` / print | `branch.partload.loading-reports.*` | Partial parity       | Complete   | Partial  | Workspace efficiency          |
| (Pending pool — Nexus addition)  | `pending-loading`                   | Approved intentional | Complete   | Partial  | Align with Challan create CTA |
| (In transit — Nexus addition)    | `in-transit`                        | Approved intentional | Complete   | Partial  | Dispatch status accuracy      |
| Dispatch on Challan/Main         | POST dispatch                       | Complete parity      | Complete   | Complete | Duplicate dispatch rejection  |

### 2.6 Inward

| Legacy                                     | Nexus                       | Classification | Functional | UI      | Required correction                                               |
| ------------------------------------------ | --------------------------- | -------------- | ---------- | ------- | ----------------------------------------------------------------- |
| `inward-registers.*` → `InwardRegisters/*` | `branch.partload.inwards.*` | Partial parity | Complete   | Partial | Mandatory GR fields, discrepancy UX, forward/delivery disposition |
| —                                          | show                        | Partial parity | Complete   | Partial | Reconciliation panel                                              |

### 2.7 Delivery Receipt

| Legacy                              | Nexus                                 | Classification       | Functional | UI       | Required correction                     |
| ----------------------------------- | ------------------------------------- | -------------------- | ---------- | -------- | --------------------------------------- |
| `delivery-receipts.*`               | `branch.partload.delivery-receipts.*` | Partial parity       | Complete   | Partial  | To Pay collection, payment modes, print |
| `delivery-receipts.gr-lookup`       | `gr-lookup`                           | Complete parity      | Complete   | Complete | —                                       |
| `prints/delivery_receipt.blade.php` | print                                 | Partial parity       | Partial    | Partial  | Print parity                            |
| Pending delivery pool               | `pending-delivery`                    | Approved intentional | Complete   | Partial  | CTA into DR create                      |

### 2.8 Invoice & payment

| Legacy                            | Nexus                             | Classification       | Functional | UI      | Required correction                                    |
| --------------------------------- | --------------------------------- | -------------------- | ---------- | ------- | ------------------------------------------------------ |
| `invoices.*` + `pending-bilties`  | `branch.ftl-invoices.*` (unified) | Approved intentional | Complete   | Partial | TBB eligibility — `PARTLOAD_PAYMENT_TERM_MATRIX.md` §5 |
| `prints/invoice.blade.php`        | broker invoice print              | Partial parity       | Partial    | Partial | Print parity                                           |
| Invoice payments                  | `branch.broker.invoices` payments | Approved intentional | Complete   | Partial | Partial/final/reversal cert                            |
| Legacy `vouchers.*` (operational) | Shared Bank/Cash + ACC posters    | Deferred             | Partial    | —       | Do not reuse Broker voucher auth for Partload          |

### 2.9 Reports

| Legacy                     | Nexus                                 | Classification | Functional | UI      | Required correction                        |
| -------------------------- | ------------------------------------- | -------------- | ---------- | ------- | ------------------------------------------ |
| `reports/bilty-register`   | `partload/reports` (multi-report hub) | Partial parity | Partial    | Partial | Report-type coverage + 7-day default       |
| `reports/challan-register` | hub                                   | Partial parity | Partial    | Partial | —                                          |
| `reports/party-ledger`     | Accounting / Partload reports         | Deferred       | Partial    | Partial | Shared ledger; Partload filters            |
| `reports/vendor-ledger`    | Accounting                            | Deferred       | Deferred   | —       | Shared ACC                                 |
| `reports/agent-ledger`     | —                                     | Missing        | Missing    | —       | Agent ledger if Agents remain out of scope |
| `reports/cash-bank-book`   | Accounting cash/bank                  | Deferred       | Deferred   | —       | Shared ACC                                 |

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
- `PARTLOAD_PAYMENT_TERM_MATRIX.md`
- `PARTLOAD_STATUS_TRANSITION_MATRIX.md`
- `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`
- `PARTLOAD_UI_CORRECTION_REGISTER.md`
- `PARTLOAD_PRINT_FORMAT_MAPPING.md`
- `PARTLOAD_FINANCIAL_RECONCILIATION.md`
- `PARTLOAD_CERTIFICATION_REPORT.md`
