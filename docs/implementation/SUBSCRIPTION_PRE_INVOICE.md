# Subscription Pre-Invoicing

Internal Admin can issue a proforma invoice before payment, collect one or more verified payments, and activate the subscription only after the full payable amount is verified.

The existing Direct Payment flow is unchanged: payment first, then immediate verified activation.

## Flows

| Direct Payment                | Pre-Invoice                 |
| ----------------------------- | --------------------------- |
| Payment first                 | Pre-invoice first           |
| Immediate verified activation | Payment collection later    |
| Final invoice after payment   | Final invoice after payment |

## Behaviour

- Pre-invoices use a dedicated series, for example `PI/26-27/0001`.
- Draft, send, partial payment, and unverified payment do not activate a subscription.
- Outstanding is reduced only by verified funds. Uncleared cheques stay pending.
- Full verified payment activates the purchased subscription. New subscriptions start on the verified payment date unless an authorized backdated start is supplied.
- The final tax invoice uses the normal subscription invoice series and approval flow. The proforma is not a second sale.
- Prospective CRM leads can receive a pre-invoice before onboarding. Lead conversion still happens only after subscription activation.
- Pricing, plans, discounts, add-ons, and customer billing details are snapshotted when the pre-invoice is finalized.
- Activation keeps the snapshotted payable amount even if the live catalogue later changes. Live quote is used only for current renewal or upgrade dates.
- Uncleared cheques cannot be verified. New subscriptions start on the verified payment date unless an authorized backdated start and remark are supplied.
- The register lists View, Edit, Print, Download PDF, Send Email, Record Payment, and Cancel. Email, payment, and cancellation continue on the pre-invoice page.

## Permissions

Existing Subscription Billing and Direct Payment permissions are reused. View, manage, record, and verify follow the same Internal Admin matrix as invoices and direct payments.

## Print and PDF

Preview, print, download, and email use the approved subscription invoice layout with the heading **PROFORMA INVOICE**. PDF generation uses headless Chrome and fails closed when Chrome is unavailable. The outdated fallback PDF layout is not used.

## Database

Migration `database/migrations/2026_12_24_160732_create_subscription_pre_invoices_tables.php` adds `subscription_pre_invoices` and `subscription_pre_invoice_payments`.

## Tests

```bash
NEXUS_TEST_DB_PORT=5433 php artisan test --compact tests/Feature/Subscription/SubscriptionPreInvoiceTest.php
```

## Local commits

- `6de2968c6b9a72a26280dee99386b7f390a2a61e` — domain, numbering, payments, and activation
- `6dc8bfc06b5523dfa5196b697a117bf8cf927088` — Internal Admin screens and CRM action
- `9fcb7a948299796d04767d3b71c133ab4709b988` — tests, demo fixture, and this record
