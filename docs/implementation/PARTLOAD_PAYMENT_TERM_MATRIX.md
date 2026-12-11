# Partload Payment Term Matrix

**Baseline Nexus HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Legacy reference (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Authority:** Domain services and enums in Nexus; legacy Partload payment behaviour where aligned.

## 1. Canonical enum

Payment terms are stored on the Partload Bilty (`LorryReceipt` with `workflow_context = partload`) as `freight_payment_term`, cast to `App\Domains\Partload\Enums\PartloadFreightPaymentTerm`:

| Enum case    | DB value | Label        |
| ------------ | -------- | ------------ |
| `Paid`       | `paid`   | Paid         |
| `ToPay`      | `to_pay` | To Pay       |
| `ToBeBilled` | `tbb`    | To Be Billed |
| `Foc`        | `foc`    | FOC          |

Default when omitted on create: `ToPay` (`LorryReceiptService::normalizeFreightPaymentTerm`).

Print / BOB keys: `App\Domains\Consignment\BiltyPrintConfig` (`paid`, `to_pay`, `tbb`, `foc`).

## 2. Matrix (operational + financial)

| Term             | Who pays (commercial)                                                                                                                                                                                            | When freight is collected                                                                                                                                                                                                                                        | Challan line freight buckets                                                                                                                                                                                     | Inward GR required for DR?                                                                                                                                                                                              | Customer invoice (`FtlInvoiceEligibility`)                                                                                                                                | Outstanding / balance (illustrative)                                                                                                                                                                                                  |
| ---------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Paid**         | Billing Customer on Bilty (`billing_customer_party_id`). UI defaults billing customer to **Consignor** when term is Paid (`partload-bilty-form.tsx`).                                                            | At **booking** (origin). Accounting: `OperationalAccountingPoster::postPartloadPaidBooking` on create/update when term is Paid and `freight_total + additional_charges_total > 0`. Reversed on cancel/delete/term change via `postPartloadPaidBookingCancelled`. | Included in Challan header **`paid_amount`** sum (per-line `freight_amount` where term = Paid). **Not** in `to_pay_amount`. TBB/FOC lines do not enter either bucket (`PartloadChallanService::aggregateLines`). | **Not inherently.** DR rules are branch/path-based (`PartloadDeliveryReceiptService::create`), not term-based. Paid freight should **not** be re-collected as To Pay at DR.                                             | **Not eligible.** Eligibility query requires `freight_payment_term = ToBeBilled` for Partload (`FtlInvoiceEligibility`).                                                  | Prepaid: recognized at booking when ACC auto-post is on. No TBB `BrokerInvoice.balance_due` for the same freight.                                                                                                                     |
| **To Pay**       | Billing customer defaults to **Consignee** in UI (same form). Collection party at DR is Consignee (`consignee_party_id` on DR).                                                                                  | At **Delivery Receipt**: `payment_mode` ∈ `PartloadDeliveryPaymentMode` — `Cash`, `Bank`, or `Due`. Cash/Bank requires `bank_cash_account_id`; Due requires `payment_due_from_party_id`. Amount authority: DR `final_amount` (freight + charges + GST − less).   | Included in Challan **`to_pay_amount`** sum (term = ToPay). Used for settlement/agent maths and reports, not as a substitute for DR collection.                                                                  | Same as Paid — **path-based**, not term-based (see §4).                                                                                                                                                                 | **Not eligible** (To Pay / Paid excluded from Partload invoice eligibility).                                                                                              | Cash/Bank: posted to Cash/Bank vs Freight Income (`postPartloadDeliveryReceipt`). **Due:** debits `Customer Receivables` until settled outside DR (legacy “due” behaviour — **Pending:** dedicated Partload dunning UI not verified). |
| **To Be Billed** | **`billing_customer_party_id`** must be a Customer party for unified invoice (`FtlInvoiceService::resolveCustomer`). UI does not auto-sync billing customer from consignor/consignee for TBB (manual selection). | Via **unified FTL customer invoice** + `BrokerInvoice` payments (`amount_received`, `balance_due`). Not via DR freight collection for the same bilty freight.                                                                                                    | **Excluded** from Challan `to_pay_amount` / `paid_amount` aggregates.                                                                                                                                            | **Not required for invoicing.** TBB may invoice while still `Pending` / `InProgress` if on dispatched/received Challan or non-cancelled Main Challan path (§5). DR may still be created for operational delivery proof. | **Eligible** only when rules in §5 pass. Billable line = `freight_total` + `additional_charges_total` (`FtlInvoiceCalculator`; see `PartloadInvoiceBillableAmountsTest`). | Outstanding on active invoice: `balance_due` on `BrokerInvoice` (report: `PartloadOperationalReportService` customer_billing). On invoice issue, Bilty → `LrStatus::Invoiced` (`FtlInvoiceService::markInvoiced`).                    |
| **FOC**          | Billing customer defaults to **Consignee** in UI (with To Pay).                                                                                                                                                  | No freight collection (`postPartloadPaidBooking` no-ops when total ≤ 0). DR may still be raised with zero freight.                                                                                                                                               | **Excluded** from Challan to_pay/paid buckets (same as TBB).                                                                                                                                                     | Same path rules as other terms (§4).                                                                                                                                                                                    | **Not eligible** (not ToBeBilled).                                                                                                                                        | Zero freight; no invoice line for freight unless **Pending:** business policy for nominal charges — not encoded separately in enum.                                                                                                   |

## 3. Billing customer and “who pays”

| Source                       | Behaviour                                                                                                                                                                                                                                         |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Persisted field**          | `LorryReceipt.billing_customer_party_id` — used for invoice eligibility grouping and TBB credit.                                                                                                                                                  |
| **UI convention**            | Paid → Consignor; To Pay / FOC → Consignee; TBB → operator-selected Customer (**Pending:** server does not enforce consignor/consignee mapping per term beyond validation that party exists).                                                     |
| **DR Due mode**              | `payment_due_from_party_id` — who owes when mode = `PartloadDeliveryPaymentMode::Due`.                                                                                                                                                            |
| **Challan agent settlement** | Optional `PartloadChallan.to_account_party_id` / `PartloadMainChallan.to_account_party_id` — movement/settlement with transporter/agent, separate from bilty payment term (`postPartloadChallanDispatched`, `postPartloadMainChallanDispatched`). |

## 4. Inward register and Delivery Receipt — required or optional?

Authoritative: `PartloadDeliveryReceiptService` (not payment term).

| DR create path                       | Conditions                                                                                                                                          |
| ------------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------- |
| **With inward line**                 | `partload_inward_line_id` set → line must be `PartloadInwardDisposition::Delivery`, inward register at **acting branch**.                           |
| **Without inward line (local)**      | Allowed when `lorry_receipt.branch_id === acting branch` (origin-branch bilty). `grSources` also lists `status = Pending` local bilties without DR. |
| **Cross-branch without inward line** | **Rejected** unless a **delivery** inward line exists for that bilty at the acting branch (same check as `branchInwardExists`).                     |
| **One DR per bilty**                 | Unique active DR per `lorry_receipt_id`; creates set `LrStatus::Delivered` + `delivered_at`.                                                        |

**Legacy alignment:** `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md` — DR tied to inward `disposition=delivery`; origin may mark delivered via DR without requiring Main Challan.

## 5. Customer invoice eligibility (`FtlInvoiceEligibility`)

Unified customer invoices use `FtlInvoiceService` + `FtlInvoiceEligibility` (storage: `broker_invoices` / `broker_invoice_lines`). Partload is included in `FtlInvoiceService` contexts (`LrWorkflowContext::Partload`).

**Hard filters (all Partload invoice candidates):**

- Same `company_id`, `branch_id`, `billing_customer_party_id` as invoice.
- `freight_payment_term = PartloadFreightPaymentTerm::ToBeBilled`.
- Not on another non-cancelled invoice (`brokerInvoiceLines` / `BrokerInvoiceStatus::Cancelled`).
- `workflow_context = partload`.

**Stage filter (any one):**

1. **Delivered:** `delivered_at` set and `status = LrStatus::Delivered` (or `Invoiced` when editing same invoice).
2. **On movement (no delivery required):** `status ∈ {Pending, InProgress}` and active `partloadChallanLines` where challan:
    - `status ∈ {PartloadChallanStatus::Dispatched, PartloadChallanStatus::Received}`, **or**
    - challan not cancelled and linked to `mainChallan` with `status != PartloadMainChallanStatus::Cancelled`.

**Explicitly excluded:** `PartloadFreightPaymentTerm::Paid`, `::ToPay`, and any non-TBB term.

**Approved intentional difference vs strict “DR before invoice”:** TBB may invoice after dispatch (or while on draft challan attached to a non-cancelled Main Challan) — evidenced by `UnifiedPartloadCustomerInvoiceTest`.

**On issue:** `markInvoiced` may set Partload Bilty to `Invoiced` from `Pending` / `InProgress` / `Delivered`. **On line removal / invoice cancel:** `revertInvoicedStatuses` restores `Delivered` if `delivered_at` set, else `InProgress` or `Pending` based on dispatched challan lines.

## 6. Challan freight treatment vs bilty freight

| Concept                  | Implementation                                                                                                                                     |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Line snapshot**        | On Challan create/update, each line stores bilty `freight_payment_term` and `freight_amount` (`buildLineSnapshots`).                               |
| **Header buckets**       | `to_pay_amount` = sum of To Pay line freight; `paid_amount` = sum of Paid line freight.                                                            |
| **Settlement fields**    | Truck freight, labour, crossing, cash paid/received, optional `to_account_party_id` — movement economics; accounting on dispatch when ACC enabled. |
| **TBB / FOC on challan** | Do not increment to_pay/paid buckets; still move operationally on challan lines.                                                                   |

## 7. Outstanding and reconciliation references

| Stream                     | Formula / source                                                                                                                                                                                    |
| -------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| TBB invoice                | `BrokerInvoice.balance_due` (and `amount_received`) on non-cancelled invoices.                                                                                                                      |
| To Pay DR (Due)            | DR `final_amount` → receivable debit when ACC posts (`Customer Receivables`).                                                                                                                       |
| Paid booking               | `freight_total + additional_charges_total` at LR date.                                                                                                                                              |
| Operational revenue sanity | `AccountingReconciliationService::computeOperationalRevenue` sums Paid LR freight, DR taxable portions, and agent challan crossing/to-pay components separately from Broker invoice taxable totals. |

See also `PARTLOAD_FINANCIAL_RECONCILIATION.md` (certification scenarios still **Open** where marked TBD).

## 8. Accounting posting purposes (when ACC auto-post enabled)

| Event                            | Class                     | `posting_purpose`                                                                           |
| -------------------------------- | ------------------------- | ------------------------------------------------------------------------------------------- |
| Paid bilty create/update         | `LorryReceipt`            | `partload_paid_booking`                                                                     |
| Paid bilty cancel/delete         | `LorryReceipt`            | reverse `partload_paid_booking`                                                             |
| DR create/edit                   | `PartloadDeliveryReceipt` | `partload_delivery_receipt`                                                                 |
| Challan dispatch                 | `PartloadChallan`         | `partload_challan_dispatched`                                                               |
| Challan cancel (from Dispatched) | `PartloadChallan`         | reverse dispatch posting                                                                    |
| Main Challan dispatch            | `PartloadMainChallan`     | **Pending:** confirm purpose string in `OperationalAccountingPoster` if extending ACC tests |

Operations remain usable when accounting is disabled (`shouldAutoPost` short-circuit).

## 9. Pending / unclear in code

| Topic                                                                    | Status                                                                                                                                                                    |
| ------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Server-enforced billing customer by term (beyond create validation)      | **Pending** — UI convention only for Paid/To Pay/FOC.                                                                                                                     |
| FOC mandatory zero `freight_total`                                       | **Pending** — no dedicated server assertion found.                                                                                                                        |
| To Pay DR collection must equal bilty `freight_total`                    | **Pending** — DR allows charge breakdown and `less_amount`; no strict equality assert in `normalizeChargesAndGst`.                                                        |
| Partload-specific `LrDependencyGuard` for cancel while on active Challan | **Pending** — `CompositeLrDependencyGuard` only registers Broker/OwnFleet guards; Partload cancel may succeed while `InProgress` on challan unless other conflicts arise. |

## 10. Related code index

- `App\Domains\Partload\Enums\PartloadFreightPaymentTerm`
- `App\Domains\CustomerInvoice\Ftl\FtlInvoiceEligibility`
- `App\Domains\CustomerInvoice\Ftl\FtlInvoiceService`
- `App\Domains\Partload\Challan\PartloadChallanService::aggregateLines`
- `App\Domains\Partload\Delivery\PartloadDeliveryReceiptService`
- `App\Domains\Accounting\OperationalAccountingPoster` (`postPartload*` methods)
- `tests\Feature\UnifiedPartloadCustomerInvoiceTest.php`
- `tests\Feature\Partload\PartloadInvoiceBillableAmountsTest.php`
