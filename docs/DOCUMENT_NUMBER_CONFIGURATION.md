# Document Number Configuration

Company Owners configure automatic numbering from **Owner Panel → Document Number Configuration**.

## Supported document types

Enquiry, Bilty (Broker / OwnFleet / Partload share the lorry receipt sequence), Lorry Hire, Linked Bilty Group, Invoice, Payment Voucher, Receipt Voucher, Challan, Main Challan, Inward Register, Delivery Receipt, Purchase, Purchase Return, Stock Transfer, Stock Adjustment, Tyre, Battery, Job Card, Vehicle Maintenance, Vehicle Breakdown, and accounting vouchers (Contra, Payment, Receipt, Journal, Sales, Purchase, Credit Note, Debit Note, Opening).

Trip numbers are Bilty numbers. Memo / POD numbers are entered manually. Platform support tickets and subscription invoices keep their own numbering.

## Configuration options

| Field                             | Behaviour                                                                                                                        |
| --------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- |
| Document Type                     | Independent sequence per type                                                                                                    |
| Company default / branch override | Company default, or a branch-specific override                                                                                   |
| Numbering Scope                   | Company-wise or branch-wise where the type supports branches                                                                     |
| Numbering Pattern                 | Editable mix of literal text and placeholders. Separators are used only when typed in the pattern.                               |
| Starting Number                   | First sequence value for a new reset period                                                                                      |
| Number of Digits                  | Leading-zero padding for `{NUMBER}`; `0` keeps an unpadded number                                                                |
| Next Number                       | Next sequence value; requires a remark. For branch-wise numbering, select a branch override to change that branch’s next number. |
| Reset Frequency                   | `Never`, `Calendar Year`, or `Financial Year`. Independent of whether the pattern includes a year placeholder.                   |
| Preview document date             | Used only for live preview of year, month, and financial-year placeholders                                                       |
| Edit Remark                       | Required for every save                                                                                                          |

### Numbering Pattern placeholders

| Placeholder | Value                                                             |
| ----------- | ----------------------------------------------------------------- |
| `{NUMBER}`  | Running sequence number, padded to Number of Digits               |
| `{YEAR}`    | Calendar year from the document date, for example `2026`          |
| `{YY}`      | Short calendar year, for example `26`                             |
| `{FY}`      | Financial year, for example `26-27`                               |
| `{FY_FULL}` | Full financial year, for example `2026-2027`                      |
| `{MONTH}`   | Month from the document date, for example `12`                    |
| `{BRANCH}`  | Up to six alphanumeric characters from the applicable branch name |

A pattern must contain exactly one `{NUMBER}` placeholder. Unsupported placeholders and generated numbers longer than 64 characters, or containing characters other than letters, numbers, spaces and `- / _ .`, are rejected. Patterns are interpolated as text and are never executed as code.

Until a configuration is saved, existing companies keep their current numbering: operational documents stay unpadded integers, fleet documents stay `PREFIX-00001`, and accounting vouchers stay `PREFIX-000001`. Saved prefix, suffix, financial-year, and branch-code configurations are converted to equivalent patterns without changing generated output.

## Numbering rules

- A blank number on create is allocated automatically.
- A manually entered number is kept after uniqueness validation where manual numbering is already allowed.
- The final number is reserved only when the document is created successfully.
- Allocation locks the sequence row, skips numbers already used by active records, and retries unique-constraint races.
- Calendar-year and financial-year reset use the document date. A new period starts at the configured starting number. The current period continues from the existing sequence and is not restarted.
- Soft-deleted operational numbers may be reused. Invoice and accounting voucher numbers are not released.
- Deleting a record does not move the sequence backwards.
- Configuration changes apply to future documents only and are stored with the mandatory remark.

## Existing data

No configuration rows are created automatically. Existing document numbers are left unchanged. The next number shown on the configuration screen is taken from the current sequence, or from existing accounting voucher numbers when a sequence has not been created yet.

Customer invoice browser print, standard print, classic print, and PDF omit payment Status. Invoice registers, filters, reports, and payment tracking still show status.

## Developer integration

Use `DocumentNumberAllocator::allocateNext()` / `allocateManual()` and `peekNext()` for suggestions. Pass the issuing branch and document date so scope, placeholders, and reset periods resolve correctly. Fleet modules should call `FleetDocumentNumberGenerator::next()`. Do not format numbers in module services.

`LocalDemoWorkspaceSeeder` stores a Bilty configuration fixture for the demo company without rewriting existing demo document numbers.
