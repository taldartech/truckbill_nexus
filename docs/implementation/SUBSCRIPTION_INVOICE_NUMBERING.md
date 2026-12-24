# Subscription tax-invoice numbering

**Service:** `App\Domains\Subscription\Billing\SubscriptionInvoiceNumberingService`  
**Scope:** Super Admin subscription tax-invoice approval (draft → approved / customer-visible).

## Behaviour

- **`suggestNext(supplierRegistrationKey, financialYear, ?prefix)`** — proposes the next number for the supplier registration + financial-year scope.
- **Format:** `{prefix}/{FY}/{6-digit-sequence}` (default prefix from `config('subscription.billing.invoice_number_prefix')`, typically `TB`).
- **Sequence source:** highest numeric suffix among **issued** tax invoices for that scope (`approved_at` or `issued_at` set), not a separate counter table. `advanceSequenceAfterIssue()` is intentionally no-op.
- **Editable on approve:** `SubscriptionInvoiceController` approval accepts operator-supplied `invoice_number`; suggestion is pre-filled per active billing profile (`suggested_invoice_number` on the approval screen).
- **Financial year:** `{FY}` is resolved from the selected invoice date, including historical dates. Changing the invoice date on approval refreshes the suggested number through `admin.subscription-invoices.suggested-number`. Previously issued numbers are not rewritten. Duplicate numbers in the same supplier registration + financial year remain blocked.
- **Company Document Number Configuration** does not apply to TruckBill SaaS subscription invoices.

## Tests

`tests/Feature/Subscription/SubscriptionInvoiceNumberingTest.php`

## Related

- CRM Direct Payment activation produces invoice drafts fulfilled through the same billing pipeline — `CRM_DIRECT_PAYMENT_SUBSCRIPTION_ACTIVATION.md`.
