# Partload — Authoritative Legacy Workflow

**Authority:** read-only legacy source `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Evidence class:** Source-derived (controllers, models, Vue pages, `routes/web.php`, `Sidebar.vue`).  
**Browser execution:** Legacy artisan boots under PHP 8.5 with MySQL SSL deprecation noise; isolated browser run was not completed in this batch without modifying legacy. Treat browser cells as **Pending** until a disposable legacy stack is available.  
**Nexus HEAD at analysis:** `a1cd0bf344dead1d845fdf4d02b82761f3be66aa`

Do **not** treat prior Nexus workflow diagrams as authoritative.

---

## 1. Menu and entry points

Source: `resources/js/Components/Sidebar.vue`, shortcuts in `resources/js/Layouts/AdminLayout.vue`.

| Group            | Label               | Route                  | Permission                 |
| ---------------- | ------------------- | ---------------------- | -------------------------- |
| —                | Dashboard           | `/`                    | —                          |
| —                | Quick Search        | `/quick-search`        | `view bilties`             |
| **OPERATIONS**   | Bilty               | `/bilties`             | `view bilties`             |
| OPERATIONS       | Loading Report      | `/loading-reports`     | `view loading_reports`     |
| OPERATIONS       | Challans            | `/challans`            | `view challans`            |
| OPERATIONS       | Main Challans       | `/main-challans`       | `view challans`            |
| **TRANSACTIONS** | Inward Registers    | `/inward-registers`    | `view inward_registers`    |
| TRANSACTIONS     | Delivery Receipts   | `/delivery-receipts`   | `view delivery_receipts`   |
| TRANSACTIONS     | Invoices            | `/invoices`            | `view invoices`            |
| TRANSACTIONS     | Accounting Vouchers | `/accounting/vouchers` | `view accounting_vouchers` |
| TRANSACTIONS     | Bank Accounts       | `/bank-accounts`       | `view bank_accounts`       |

Quick-create shortcuts (F9 Bilty, F7 Challan, F8 Main Challan, F5 Inward, F6 Delivery Receipt, F10 Voucher).

---

## 2. Operation register

| Operation               | Legacy Route                              | Entry Point                      | User Inputs                                                                                                   | Validation                                                                 | Resulting Document                                                                         | Next Available Actions                                                |
| ----------------------- | ----------------------------------------- | -------------------------------- | ------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------ | --------------------------------------------------------------------- |
| Create Bilty            | `POST /bilties`                           | OPERATIONS → Bilty → Create / F9 | Booking (number, date, payment To Pay/Paid/TBB/FOC, stations); Parties; Goods rows; Charges; Shipment / e-way | `BiltyRequest`; Paid needs mode/bank; cartage/advance rules; GST liability | Bilty `status=Pending` default; GST totals; accounting bridge                              | Edit, Print, Load on Challan / Loading Report, Invoice if TBB         |
| Edit Bilty              | `PUT /bilties/{id}`                       | Bilty show/edit                  | Same sections                                                                                                 | Same                                                                       | Updated bilty + details                                                                    | Same                                                                  |
| Delete Bilty            | `DELETE /bilties/{id}`                    | Index/show                       | Delete remark                                                                                                 | Soft delete                                                                | Soft-deleted bilty; bridge clear                                                           | —                                                                     |
| Print Bilty             | `GET /bilties/{id}/print`                 | Actions                          | —                                                                                                             | —                                                                          | Blade `prints.bilty`                                                                       | —                                                                     |
| Loading Report          | `GET /loading-reports` + `POST .../print` | OPERATIONS → Loading Report      | Route, truck, driver, date, selected pending bilties + forward inward                                         | Inward must be disposition `forward`                                       | **Print only — not persisted**; **no status change**                                       | Operator may still Create Challan                                     |
| Create Challan          | `POST /challans`                          | OPERATIONS → Challans / F7       | Route & vehicle; loading lines (bilty **or** forward inward); charges; remark                                 | ≥1 detail; exactly one of bilty_id / inward_register_detail_id             | Challan; bilty → **In Transit**; forward inward → **challaned**; booking/crossing freight  | Edit, Print, optional Main Challan, Inward (elsewhere), Invoice (TBB) |
| Edit/Destroy Challan    | resource                                  | Challans                         | Same                                                                                                          | Detach resets bilty→Pending, inward→pending                                | Soft delete / update                                                                       | —                                                                     |
| Create Main Challan     | `POST /main-challans`                     | OPERATIONS → Main Challans / F8  | Route & vehicle; linked Created/null challans; charges; remark                                                | No double agent settlement                                                 | Main Challan; linked challans → **In Progress**                                            | Print, Edit                                                           |
| Create Inward           | `POST /inward-registers`                  | TRANSACTIONS → Inward / F5       | Register & route; **typed** challan_number + challan_date; truck/driver; manual GR lines                      | Branch `station_id` required for disposition                               | Inward + details; disposition delivery\|forward by line `to_station` vs **branch station** | Forward lines → next Challan; delivery lines → Delivery Receipt       |
| Create Delivery Receipt | `POST /delivery-receipts`                 | TRANSACTIONS → DR / F6           | GR from delivery+pending inward; payment mode; charges; GST                                                   | GR not already used                                                        | Delivery Receipt; **does not** set bilty Delivered in PHP                                  | Print                                                                 |
| Create Invoice          | `POST /invoices`                          | TRANSACTIONS → Invoices          | Party (consignor); select TBB bilties; optional detail freight                                                | Only **TBB**; consignor = party; not already invoiced                      | Invoice Pending; sets bilty.invoice_number                                                 | Print; destroy latest Pending only                                    |

Sources: `BiltyController`, `ChallanController::syncChallanDetails`, `MainChallanController::syncMainChallanDetails`, `InwardRegisterController`, `DeliveryReceiptController`, `InvoiceController`, `LoadingReportController`.

---

## 3. Critical workflow facts (evidence)

| Question                           | Answer                                                                                         | Evidence                                                         |
| ---------------------------------- | ---------------------------------------------------------------------------------------------- | ---------------------------------------------------------------- |
| Is Main Challan mandatory?         | **No** — optional consolidation                                                                | Challan store independent; `pendingChallans()` Created/null only |
| When does loading/dispatch happen? | Loading Report = print only. **Challan save** moves bilty to In Transit (operational dispatch) | `ChallanController::syncChallanDetails`                          |
| How does Inward populate?          | **Manual** GR entry; challan typed as text (FK removed)                                        | Inward controller + migration removing `challan_id`              |
| How is DR created?                 | Select inward GR with disposition `delivery` and status `pending`                              | `deliverableInwardQuery` / `grSourceOptions`                     |
| Forwarding?                        | Forward disposition when line to_station ≠ branch station; eligible for next challan           | `resolveDisposition`, `pendingInwardDetails`                     |
| Invoice eligibility                | **TBB only**, consignor = invoice party, not already on invoice                                | `InvoiceController::pendingBilties`                              |
| Bilty Delivered?                   | Allowed in validation/UI; **never assigned in app/ PHP**                                       | Grep of `app/`                                                   |

---

## 4. Payment terms

| Term   | Freight payer (model)            | Invoice                            | Notes                              |
| ------ | -------------------------------- | ---------------------------------- | ---------------------------------- |
| To Pay | Consignee (`payerPartyId`)       | Not invoice-eligible               | Collect at delivery / vouchers     |
| Paid   | Consignor                        | Not invoice-eligible               | Paid mode/bank required            |
| TBB    | Consignor                        | **Only** term for customer invoice | Freight often finalized on invoice |
| FOC    | Consignor (else branch of payer) | Not invoice-eligible               | Zero freight commercial            |

---

## 5. End-to-end (code-backed)

```text
Bilty (Pending)
  → optional Loading Report (print only)
  → Challan (bilty → In Transit; may include forward Inward lines → challaned)
  → optional Main Challan (challan → In Progress)
Inward Register (manual; typed challan meta)
  → disposition delivery → Delivery Receipt
  → disposition forward → another Challan
TBB Bilty → Invoice (anytime after booking per eligibility; not gated on Delivered)
```

---

## 6. Status writes observed

| Entity        | Values written in PHP                                                                 |
| ------------- | ------------------------------------------------------------------------------------- |
| Bilty         | Pending (default); In Transit (on challan); reset Pending (challan destroy)           |
| Challan       | In Progress (on main challan link); Created (on detach) — store does not force status |
| Inward detail | pending (new); challaned (on challan); pending (on detach)                            |
| Invoice       | Pending on create                                                                     |

`Delivered` / challan `Completed` appear in filters/validation but are **not** written by controllers.
