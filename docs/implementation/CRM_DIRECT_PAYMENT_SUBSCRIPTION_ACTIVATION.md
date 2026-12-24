# CRM Direct Payment & Subscription Activation

> Related: lead-based product-specific trials — see `LEAD_BASED_TRIAL_ENTITLEMENTS.md`. Direct Payment and Razorpay conversions both resolve entitlements exclusively from purchased subscription items (trial modules are not retained alongside Active paid).

**Status:** Implemented (local) — corrections applied 2026-12-07  
**Baseline HEAD before initial work:** `18d5bda7170e317d02c39619be2c4e8af96c0382`

## Purpose

Authorized Internal Team members can record subscription payments received in TruckBill’s business bank account (NEFT/RTGS/IMPS/UPI/cheque/deposit/etc.), verify funds, allocate against an authoritative catalogue quote, and activate entitlements **without Razorpay**.

Gateway identifier: `direct_payment` (not simulated checkout, not Razorpay).  
**Supersedes:** application-level `FakePaymentGateway` and Razorpay Test Mode for product flows — see `RAZORPAY_TEST_MODE_SETUP.md`.

## Lifecycle

`recorded` / `pending_verification` → `verified` → `applied`  
Also: `rejected`, `cancelled`.

- **Verified** = funds confirmed received.
- **Applied** = funds fully allocated and subscription activation fulfilled via existing `PaymentEventProcessor::fulfillPaidIntent`.

## Architecture

1. `DirectPaymentGateway` — offline order ids (`order_direct_*`), no Razorpay fabrications.
2. `DirectSubscriptionPaymentService::record` — reuses `SubscriptionPurchaseService::initiateCheckout` + the same pricing / promo engine as Owner checkout.
3. `DirectSubscriptionPaymentService::verifyAndActivate` — reconciles against authoritative payable, then fulfills paid intent.
4. `direct_payment_receipts` — receipt, receiving platform billing profile, proof file, allocation, audit actors.
5. Permissions: `internal.subscription_direct_payment.view|record|verify` (+ billing manage as override).
6. `PaymentGatewayAuthorization` allows `direct_payment` in **all** environments including production.

## Pricing, GST, and coupons (CRM workspace)

The create workspace does **not** expose an **Amount Received** field. Allocation is always the server-authoritative **Final Payable** (`quote.total_payable` from `SubscriptionPurchaseService::quote` / checkout).

| Topic              | Behaviour                                                                                                                                                                                                                                                                      |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| **Final Payable**  | Single source of truth from catalogue quote; persisted on receipt as `amount_received` / `allocated_amount` matching payable (never client-supplied amount).                                                                                                                   |
| **Remarks**        | Optional `remark` on current-date record/verify (internal note only). A remark of at least 5 characters is required when the subscription start date, payment date, or invoice date is before today.                                                                           |
| **Promo / coupon** | Apply and remove via the same promo engine as Owner purchase: `promo_code` on the quote endpoint and store request; invalid codes do not silently discount.                                                                                                                    |
| **GST display**    | Use `quote.gst` (`cgst_amount`, `sgst_amount`, `igst_amount`, `total_tax_amount`, `configured`). **Root cause of prior GST bugs:** the UI mapped a non-existent `gst_amount` and did not treat `gst.configured` together with `billing_profile_configured`.                    |
| **Tax incomplete** | **Blocks** record and immediate activation: backend throws when `billing_profile_configured` is false; UI disables submit when `billing_profile_configured === false` or `gst.configured === false`. Configure Platform Billing Profile GSTIN and Subscription Tax Rate first. |

Quote refresh: `POST /admin/direct-payments/quote` (plan/addon/tenure + optional `promo_code` and `subscription_start_date`).

## Backdated internal recording

Authorized Internal Team members with direct-payment record permission can select a historical **Subscription start date**, **Payment date**, and **Invoice date** on the existing Record Payment workspace. Dates default to today (Asia/Kolkata). Future dates are rejected. Customer Owner checkout cannot supply an as-of date.

- Expiry and status use the selected start date and billing period. A backdated period that has already expired is not treated as the current active contract.
- Historical catalogue pricing is resolved as of the selected start date. Catalogue name and service period are shown on the quote.
- Backdated start dates apply to a new initial period only. Renewals and upgrades keep existing contract dates.
- Overlapping activated periods are rejected and existing subscription history is preserved.
- The selected invoice date is stored on the pending invoice and used for preview, print, PDF, numbering financial year, and customer expense recognition. Payment accounting uses the payment date.
- Approval of a previous invoice date also requires a remark. Closed accounting periods remain blocked.

## Amount rules (reconciliation)

After authoritative payable is fixed at record time:

| Case                                     | Behaviour                                         |
| ---------------------------------------- | ------------------------------------------------- |
| Exact / overpayment                      | Activate; excess retained as `unallocated_amount` |
| Underpayment                             | Mark verified; **do not** activate                |
| Uncleared cheque                         | Cannot verify/activate until clearance date set   |
| Duplicate UTR + mode + receiving account | Rejected                                          |

## CRM / Admin UI

- Entry: **Record Payment & Activate Subscription** on Lead (when company exists) and Company show.
- Register: `/admin/direct-payments`
- Workspace: `/admin/direct-payments/create?customer_company={uuid}`  
  (uses `customer_company` / `crm_lead` query keys — **not** `company_id`, blocked by `RejectClientTenantIdentifiers`)

## Owner panel

- Direct intents appear in Payment History with label **Bank Transfer — Verified**.
- Online Razorpay checkout is **unavailable** until **PO-P3-PAY-PROD** is authorized and live credentials are configured; message directs users to Direct Payment via Internal Team.
- Entitlements follow purchased plans/add-ons only via existing activation path.

## Subscription invoice numbering (approval)

Editable tax-invoice numbers on Super Admin approval use `SubscriptionInvoiceNumberingService` (suggested default, operator may override). See `SUBSCRIPTION_INVOICE_NUMBERING.md`.

## Tests

`tests/Feature/Subscription/DirectSubscriptionPaymentTest.php` — recording, authoritative payable (no amount field), optional remarks, GST, promo quote, activation, underpayment, cheque, duplicates, authz, addon renewal date, production gateway allowance.
