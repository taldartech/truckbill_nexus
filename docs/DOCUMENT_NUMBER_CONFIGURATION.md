# Document Number Configuration

Company Owners configure automatic numbering from **Owner Panel → Document Number Configuration**.

## Supported document types

Enquiry, Bilty (Broker / OwnFleet / Partload share the lorry receipt sequence), Lorry Hire, Linked Bilty Group, Invoice, Payment Voucher, Receipt Voucher, Challan, Main Challan, Inward Register, Delivery Receipt, Purchase, Purchase Return, Stock Transfer, Stock Adjustment, Tyre, Battery, Job Card, Vehicle Maintenance, Vehicle Breakdown, and accounting vouchers (Contra, Payment, Receipt, Journal, Sales, Purchase, Credit Note, Debit Note, Opening).

Trip numbers are Bilty numbers. Memo / POD numbers are entered manually. Platform support tickets and subscription invoices keep their own numbering.

## Configuration options

| Field                  | Behaviour                                                                                                                        |
| ---------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Document Type          | Independent sequence per type                                                                                                    |
| Numbering Scope        | Company-wise or branch-wise where the type supports branches                                                                     |
| Prefix / Suffix        | Optional literal text                                                                                                            |
| Starting Number        | First sequence value for a new financial-year series                                                                             |
| Number of Digits       | Leading-zero padding; `0` keeps an unpadded number                                                                               |
| Next Number            | Next sequence value; requires a remark. For branch-wise numbering, select a branch override to change that branch’s next number. |
| Reset Frequency        | `Never` or `Financial Year`                                                                                                      |
| Include Financial Year | Adds `YY-YY` from the document date                                                                                              |
| Include Branch Code    | Adds up to six alphanumeric characters from the branch name                                                                      |
| Preview                | Read-only; opening a Create form or preview does not reserve a number                                                            |

Until a configuration is saved, existing companies keep their current numbering: operational documents stay unpadded integers, fleet documents stay `PREFIX-00001`, and accounting vouchers stay `PREFIX-000001`. The configuration screen shows the live scope already used by that company, including company-wise Bilty numbering when company data is shared.

## Numbering rules

- A blank number on create is allocated automatically.
- A manually entered number is kept after uniqueness validation where manual numbering is already allowed.
- The final number is reserved only when the document is created successfully.
- Allocation locks the sequence row, skips numbers already used by active records, and retries unique-constraint races.
- Financial-year reset uses the document date. A new financial year starts at the configured starting number. The current financial year continues from the existing sequence and is not restarted.
- Soft-deleted operational numbers may be reused. Invoice and accounting voucher numbers are not released.
- Deleting a record does not move the sequence backwards.
- Configuration changes apply to future documents only and are stored with the mandatory remark.

## Existing data

No configuration rows are created automatically. Existing document numbers are left unchanged. The next number shown on the configuration screen is taken from the current sequence, or from existing accounting voucher numbers when a sequence has not been created yet.

Customer invoice browser print, standard print, classic print, and PDF omit payment Status. Invoice registers, filters, reports, and payment tracking still show status.

## Developer integration

Use `DocumentNumberAllocator::allocateNext()` / `allocateManual()` and `peekNext()` for suggestions. Pass the issuing branch and document date so scope, branch code, and financial year resolve correctly. Fleet modules should call `FleetDocumentNumberGenerator::next()`. Do not format numbers in module services.

`LocalDemoWorkspaceSeeder` stores a Bilty configuration fixture for the demo company without rewriting existing demo document numbers.
