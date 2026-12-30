# Subscription Invoice-First Billing

Internal Admin can generate the original subscription Tax Invoice before payment, collect one or more verified payments against that invoice, and activate paid access only after the full payable amount is verified.

The existing Direct Payment flow is unchanged: payment first, then immediate verified activation, then the same tax invoice register.

## Flows

| Payment-First              | Invoice-First              |
| -------------------------- | -------------------------- |
| Select subscription        | Select subscription        |
| Receive and verify payment | Generate Tax Invoice       |
| Activate subscription      | Send invoice               |
| Generate Tax Invoice       | Receive and verify payment |
| Send invoice               | Activate subscription      |

Both flows use the same subscription, invoice, payment and accounting records.

## Behaviour

- Invoice-first issuance uses the existing subscription invoice template and numbering. There is no Proforma Invoice and no separate PI series.
- Invoice numbers are assigned at approval, using the existing Billing Profile numbering configuration.
- Generating or sending an invoice does not activate paid access. Partial or unverified payment does not activate paid access.
- The invoice date determines the subscription start date. A later payment date does not extend the invoiced expiry.
- Backdated invoice creation uses the existing authorized remark mechanism.
- If verified payment arrives after the invoiced period has expired, the payment is recorded and paid access is not granted.
- Prospective CRM leads can receive an invoice before onboarding. A customer company must be linked before approval. Lead conversion still happens only after subscription activation.
- Payment-first invoices remain paid at creation. Invoice-first invoices track Unpaid, Partially Paid and Paid separately from approval and email status.
- Approved invoices are corrected through the existing Credit Note workflow. Unapproved drafts can be cancelled with a remark.

## Accounting

- Approval records the invoice and outstanding payable on the invoice date.
- Verified receipts post on their actual payment dates.
- Payment verification does not create a second invoice, sale, receivable or GST entry.

## Permissions

Existing Subscription Billing and Direct Payment permissions are reused.

## Database

Migration `database/migrations/2026_12_24_163307_add_invoice_first_collection_to_subscription_invoices.php` adds collection fields and `subscription_invoice_payments`, migrates any existing pre-invoice rows into the subscription invoice register without assigning new tax numbers, then drops the pre-invoice tables.

## Tests

Relevant coverage lives in `tests/Feature/Subscription/SubscriptionInvoiceFirstBillingTest.php`.
