# CRM Direct Payment & Subscription Activation

**Status:** Implemented (local)  
**Baseline HEAD before work:** `18d5bda7170e317d02c39619be2c4e8af96c0382`

## Purpose

Authorized Internal Team members can record subscription payments received in TruckBill’s business bank account (NEFT/RTGS/IMPS/UPI/cheque/deposit/etc.), verify funds, allocate against an authoritative catalogue quote, and activate entitlements **without Razorpay**.

Gateway identifier: `direct_payment` (not fake, not Razorpay, not sandbox simulation).

## Lifecycle

`recorded` / `pending_verification` → `verified` → `applied`  
Also: `rejected`, `cancelled`.

- **Verified** = funds confirmed received.
- **Applied** = funds fully allocated and subscription activation fulfilled via existing `PaymentEventProcessor::fulfillPaidIntent`.

## Architecture

1. `DirectPaymentGateway` — offline order ids (`order_direct_*`), no Razorpay fabrications.
2. `DirectSubscriptionPaymentService::record` — reuses `SubscriptionPurchaseService::initiateCheckout` + pricing engine.
3. `DirectSubscriptionPaymentService::verifyAndActivate` — amount reconciliation, then fulfill paid intent.
4. `direct_payment_receipts` — receipt, receiving platform billing profile, proof file, allocation, audit actors.
5. Permissions: `internal.subscription_direct_payment.view|record|verify` (+ billing manage as override).
6. `PaymentGatewayAuthorization` allows `direct_payment` in **all** environments including production.

## Amount rules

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

Direct intents appear in Payment History with label **Bank Transfer — Verified**. Entitlements follow purchased plans/add-ons only via existing activation path.

## Tests

`tests/Feature/Subscription/DirectSubscriptionPaymentTest.php` — recording, activation, underpayment, cheque, duplicates, authz, addon renewal date, production gateway allowance.
