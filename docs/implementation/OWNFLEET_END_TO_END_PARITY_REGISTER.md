# OwnFleet End-to-End Legacy Parity Register

**Audit Date:** 2026-12-03  
**Legacy Reference:** `/Users/ttc/Sites/truckbill_ownfleet` (`http://127.0.0.1:8001`, MySQL `ownfleet_preview`)  
**TruckBill Nexus:** `/Users/ttc/Sites/truckbill/nexus` (`http://127.0.0.1:8002`, PostgreSQL `nexus_qa_browser`)  
**Evidence Directory:** `docs/implementation/ownfleet-e2e-evidence/`

## 1. Architectural Preservation (Approved Nexus Differences)
All approved Nexus architectural differences were preserved:
- Unified Bilty Register (`/lorry-receipts`) with vehicle-ownership-driven OwnFleet workflow (no standalone Trip Register / Trip Create required).
- Common Receipt Details section first, Bilty Date = Trip start business date, date-only planning.
- Permanent and Temporary Driver classification.
- Bilty-level POD/Memo authority, Delivery without POD -> later POD attachment, Customer-first FTL Invoice (`/invoices/ftl/create`), Invoice Receive Payment workflow, confirmation dialogs, mandatory audit remarks, soft deletion, Company/Branch RBAC, and Accounting integration.

## 2. Scenario Execution Matrix (`OF-01` .. `OF-10`)

| Scenario | Workflow | Legacy (`:8001`) | Nexus (`:8002`) | Parity Status |
|---|---|---|---|---|
| **OF-01** | One Way Bilty -> Dispatch -> Expenses -> Delivery -> Invoice -> Partial/Final Payment | `TRIP-BR001-2026-0002` (`₹15,000` freight, `₹5,350` expenses, `INV-BR001-2026-0001` `Paid`) | Bilty `31` (`₹15,000` freight, `₹5,350` expenses, Invoice `2` `Paid`) | **PASS** |
| **OF-02** | One Way with stops / route legs | Multi-stop route leg accordions on Trip Create/Detail | Route & Stops on `/lorry-receipts/create` + `OwnFleet Trip Planning & Operations` | **PASS** |
| **OF-03** | Round Trip (loaded outward + return) | `Return to source` creates Round Trip | `MH12FREE6752` Bilties `32` (`₹15,000`) + `33` (`₹9,600`) under 1 Trip (`₹24,600`) | **PASS** |
| **OF-04** | Multi-Point (Pickups & Drops + Allocations) | `/app/trips/multi-point/create` | `MH12DEMO4917` Pickup `P001` (`12 MT`) -> Drops `D001` (`7 MT`, `₹7,000`) + `D002` (`5 MT`, `₹10,000`), Bilties `34` & `35` | **PASS** |
| **OF-05** | Delivery without POD -> later POD attachment | No POD workflow in Legacy | Delivered Bilty `31` without POD (`POD Pending`), later attached `POD-31` (`Attached (1)`) | **PASS** (Nexus enhancement) |
| **OF-06** | Multi-Bilty Consolidated FTL Invoice | Bulk Invoice Create (`/app/invoices/create`) | Consolidated Invoice `3` for Bilties `32` + `33` (`₹24,600.00`) | **PASS** |
| **OF-07** | Partial Payment -> Final Payment | Invoice `INV-BR001-2026-0001`: `₹5,000` -> `₹10,000` (`Paid`) | Invoice `2`: `₹5,000` -> `₹10,000` (`Paid`) | **PASS** |
| **OF-08** | Customer TDS u/s 194C | `1%` / `2%` quick TDS + `Fill Net` | Invoice `3`: `₹24,108` Cash + `₹492` TDS (2%) = `₹24,600` (`Paid`), plus `1%`/`2%` & `Fill Net` buttons added | **PASS** |
| **OF-09** | Expense Correction / Edit | Editable expense sheet on `/app/trips/{id}/expenses` | Added inline `Edit` modal (`PATCH /trips/{trip}/expenses/{expense}`): edited `₹350` -> `₹450` on `OF-04` Trip | **PASS** |
| **OF-10** | Payment Reversal -> Re-payment | Disallowed in Legacy ("Payments cannot be deleted") | Added `POST .../payments/{payment}/reverse` with mandatory remark + accounting reversal; reversed Receipt #3 (`₹10,000`) -> `partial`, then re-paid Receipt #5 (`₹10,000`) -> `Paid` | **PASS** (Nexus parity + audit enhancement) |

## 3. Gaps Identified & Implemented During Audit
1. **Manual Expected Diesel Overwrite (`ownfleet-step1-metrics-bar.tsx`)**: Changing `Fuel Average (KM/LTR)` reset `planned_diesel_manually_set = false`, overwriting user-entered `Expected Diesel (LTR)`. Fixed so manual `Expected Diesel` is preserved.
2. **Loaded Stop `Goods Type *` Validation (`lr-form.tsx`, `ownfleet-trip.ts`)**: Added client-side validation blocking loaded One Way / Round Trip stops missing `Goods Type *`.
3. **Bilty Show Header Overlap (`fb-detail-operational.css`)**: Fixed `@media (min-width: 768px)` `flex-wrap: nowrap` so `OwnFleet Trip Planning & Operations` title wraps cleanly without overlapping action buttons.
4. **`Diesel & mileage` Header Contrast (`trip-detail-operational.css`)**: Overrode `.ownfleet-legacy-root .trip-performance-card__header` white text on light gradient to `#0f172a !important`.
5. **Print Bilty Parity (`lorry-receipts/print.tsx`)**: Added `Without freight` / `With freight` toggle (defaulting to `Without freight` for OwnFleet) and fixed `Round Trip Route Legs` heading to dynamic `Route Legs` / `Round Trip Route Legs` / `Multi-Point Route Legs`.
6. **Inline Receive Payment Form (`broker/invoices/show.tsx`)**: Added `key={invoice.balance_due}` so `Amount received` auto-updates to remaining balance after partial payment, added `Payment date` input (local timezone `en-CA`), `1%` / `2%` TDS quick buttons, and `Fill Net` button.
7. **Customer Receipts Index (`/payments`) (`TripInvoiceController.php`)**: Fixed `payment_date` to ISO `Y-m-d` (eliminating `dd-mm-yyyy` misparsing), fixed `settlement_amount` to add `amount_received + tds_amount + deduction_amount`, labeled OwnFleet Bilty invoices as `Own Fleet` (instead of `Broker`), and added `Print receipt` action.
8. **Customer Payment Receipt Print (`BrokerInvoiceController::printPaymentReceipt`, `payment-receipt-print.tsx`)**: Added printable Customer Payment Receipt (`/broker/invoices/{brokerInvoice}/payments/{payment}/print`).
9. **Customer Payment Reversal (`BrokerInvoiceService::reversePayment`, `OperationalAccountingPoster::reverseBrokerInvoicePayment`)**: Added payment reversal with mandatory remark, accounting voucher reversal, and invoice balance/status recalculation.
10. **Driver Settlement Print (`TripController::printDriverSettlement`, `driver-settlement-print.tsx`)**: Added printable Driver Settlement Voucher (`/trips/{trip}/driver-settlement/print`).
11. **Inline Trip Expense Edit (`TripExpenseService::update`, `TripController::updateExpense`, `expenses.tsx`)**: Added inline `Edit` modal on `/trips/{trip}/expenses` with accounting reversal & re-post.
