# Partload Financial Reconciliation

**Baseline HEAD:** `bed8c5188f260242ec5075aa0fa53d9b8907d268`

## 1. Amount sources (server-authoritative)

| Stream                  | Source of truth                      | Notes                               |
| ----------------------- | ------------------------------------ | ----------------------------------- |
| Bilty freight + charges | `LorryReceipt` Partload rows + goods | Max 2 dp money; weight MT semantics |
| Paid freight            | Term = Paid                          | Prepaid; not double-collected at DR |
| To Pay collection       | Delivery Receipt collection          | Bank/Cash; no duplicate collection  |
| To Be Billed            | Partload Invoice lines               | GST via shared tax engine           |
| Receipts                | Invoice payments                     | Partial / final / reversal          |
| GL                      | Accounting posting bridges           | Only when ACC enabled; idempotent   |

## 2. Expected reconciliation identity

For a closed consignment (illustrative):

```
Bilty freight_total + additional_charges
  = Paid (if Paid)
  + ToPay collected (if To Pay)
  + Invoiced taxable (+ GST) allocated (if TBB)
  + FOC zero
```

Outstanding on invoice:

```
invoice_total - sum(allocated receipts) + reversed receipts = outstanding
```

Independently recompute in Pest / Playwright assertions — do not trust UI totals.

## 3. Dual-path risk controls

- Operational collection must not also invent a second revenue voucher for the same freight.
- Invoice issue must not re-recognize freight already collected as To Pay for the same consignment.
- Cancellation / reversal must restore outstanding and reverse GL links without orphans.

## 4. Certification log

| Scenario                                                      | Expected            | Actual | Engine   | Status |
| ------------------------------------------------------------- | ------------------- | ------ | -------- | ------ |
| Paid Bilty → Challan → Dispatch → Inward → DR (no collection) | No To Pay cash      | TBD    | PG/MySQL | Open   |
| To Pay Bilty → … → DR collection                              | Cash/bank = freight | TBD    | PG/MySQL | Open   |
| TBB → Invoice → partial → final → reverse → repay             | Outstanding path    | TBD    | PG/MySQL | Open   |
| ACC disabled                                                  | Ops succeed; no GL  | TBD    | PG       | Open   |
| ACC enabled                                                   | Balanced postings   | TBD    | PG/MySQL | Open   |
