# Partload Financial Reconciliation

**Reconstruction baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Working code tip:** `6d55abfbfcd7c0da176da842a9565dde1d4f286a` (local, ahead of `origin/main`)

## Authority

- **Payment-term behaviour (Paid / To Pay / TBB / FOC):** [`PARTLOAD_PAYMENT_TERM_MATRIX.md`](PARTLOAD_PAYMENT_TERM_MATRIX.md) — server rules in domain services and `FtlInvoiceEligibility`.
- **Intentional storage:** Partload customer billing uses the **unified FTL customer invoice** on `broker_invoices` (no separate `partload_invoices` tables). **TBB-only** lines are eligible for that invoice; Paid, To Pay, and FOC freight must not be double-billed through the same TBB path.

## 1. Amount sources (server-authoritative)

| Stream                  | Source of truth                      | Notes                                                 |
| ----------------------- | ------------------------------------ | ----------------------------------------------------- |
| Bilty freight + charges | `LorryReceipt` Partload rows + goods | Max 2 dp money; weight MT semantics                   |
| Paid freight            | Term = Paid                          | Prepaid at booking; not TBB invoice                   |
| To Pay collection       | Delivery Receipt collection          | Cash/Bank/Due; no duplicate TBB line for same freight |
| To Be Billed            | Unified FTL customer invoice lines   | GST via shared tax engine                             |
| FOC                     | Zero freight                         | No TBB invoice eligibility                            |
| Receipts                | Invoice payments                     | Partial / final / reversal                            |
| GL                      | Accounting posting bridges           | Only when ACC enabled; idempotent                     |

## 2. Expected reconciliation identity

For a closed consignment (illustrative):

```
Bilty freight_total + additional_charges
  = Paid (if Paid) — booking collection / auto-post when enabled
  + To Pay collected (if To Pay) — DR final_amount path
  + Invoiced taxable (+ GST) on unified invoice (if TBB only)
  + FOC zero
```

Outstanding on TBB invoice:

```
invoice_total - sum(allocated receipts) + reversed receipts = outstanding (balance_due)
```

Independently recompute in Pest / Playwright assertions — do not trust UI totals alone.

## 3. Dual-path risk controls

- Operational collection must not also invent a second revenue voucher for the same freight.
- Unified TBB invoice issue must not re-recognize freight already collected as To Pay or Paid for the same consignment.
- Cancellation / reversal must restore outstanding and reverse GL links without orphans.

## 4. Certification log

**Browser-driven financial reconciliation (matrix scenarios below):** **Pending** — not executed with captured evidence in the Partload reconstruction batch. Use Pest/LegacyParity and future Playwright runs to populate Actual/Status.

| Scenario                                                      | Expected                     | Actual | Engine   | Status  |
| ------------------------------------------------------------- | ---------------------------- | ------ | -------- | ------- |
| Paid Bilty → Challan → Dispatch → Inward → DR (no collection) | No To Pay cash               | TBD    | PG/MySQL | Pending |
| To Pay Bilty → … → DR collection                              | Cash/bank = freight          | TBD    | PG/MySQL | Pending |
| TBB → Unified invoice → partial → final → reverse → repay     | Outstanding path             | TBD    | PG/MySQL | Pending |
| FOC Bilty → …                                                 | Zero freight; no TBB invoice | TBD    | PG/MySQL | Pending |
| ACC disabled                                                  | Ops succeed; no GL           | TBD    | PG       | Pending |
| ACC enabled                                                   | Balanced postings            | TBD    | PG/MySQL | Pending |

See also: `PARTLOAD_CERTIFICATION_REPORT.md` (verdict **LOCALLY PARTIAL**).
