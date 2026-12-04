# ADR-016: Combined Broker Enquiry Conversion (Bilty & Lorry Hire)

| Field       | Value                                                               |
| ----------- | ------------------------------------------------------------------- |
| ADR ID      | ADR-016                                                             |
| Title       | Combined Broker Enquiry Conversion (Bilty & Lorry Hire)             |
| Status      | Accepted                                                            |
| Date        | 2026-12-04                                                          |
| Supersedes  | ADR-014 (Broker enquiry workflow Bilty-only conversion restriction) |
| Accepted by | Product Owner (Enquiry Reconstruction Directive, 4 December 2026)   |

## Context

`ADR-014` originally restricted Phase 4 enquiry conversion to creating Unified LR (`LorryReceipt`) records only because Phase 6 Broker Lorry Hire workflows were deferred at the time of Phase 4 Batch A/F delivery.

With Broker Lorry Hire, Voucher Payments, Memo/POD delivery, Freight Adjustments, Unified FTL Invoicing, and Accounting (`PO-ERP-001` / `ADR-010`) implemented, requiring operators to convert a finalized Broker enquiry into a standalone Bilty and then re-enter a separate Lorry Hire workflow created redundant operational steps.

## Decision

1. **Combined Broker Conversion:** Finalized Broker enquiry conversion (`EnquiryConversionService`) creates **both** operational records atomically inside a single database transaction (`AuditedTransaction`):
    - **Bilty** (`LorryReceipt` via `LorryReceiptService::create`)
    - **Lorry Hire** (`LorryHire` via `LorryHireService::createForLorryReceipt`) linked back through `enquiry_conversion_lorry_receipts.lorry_hire_id`.
2. **All-or-Nothing Atomicity:** If Lorry Hire creation or validation fails, the Bilty, conversion linkage, enquiry status transition, and outbox dispatches roll back cleanly without leaving an unintended partial Bilty or `Converted` enquiry.
3. **Finalized Transporter → Agency Payee Inheritance:** The finalized quotation's Transporter (`PartyRoleType::Transporter`) is inherited as the Broker Agency Payee (`intended_payee_type = agency`, `intended_payee_party_id = finalized.transporter_party_id`). Truck Owner remains bound to Vehicle Master relationships (`PartyRoleType::TruckOwner`), and no redundant Payee selector is exposed on Enquiry Lorry Hire details.
4. **Freight Separation:** Customer receivable freight (`LorryReceipt`) and Transporter payable freight (`LorryHire`, initialized from the finalized quotation's `agreed_freight ?? quoted_freight`) remain strictly separate; transporter quotations never populate Customer Freight automatically.
5. **Lifecycle & Readiness Gate:** Broker enquiries advance through `New → Quotation Requested → Quotations Received → Transporter Finalized → Booking Details Pending → Converted` (plus exceptional `On Hold`, `Cancelled`, `Rejected`). `Converted` is persisted only when both Bilty and Lorry Hire exist.
6. **Preservation of Other Workflows:** OwnFleet enquiries continue converting to `LorryReceipt` (and embedded OwnFleet `Trip`) without forcing Lorry Hire creation; Partload enquiries preserve their independent intake and conversion rules. Unrelated approved conversion rules (whole-enquiry conversion, idempotency, row locking, tenant isolation, permission checks, and multi-vehicle Option C allocation) remain unchanged.

## Alternatives

1. Retain ADR-014 Bilty-only conversion and send operators to a second Lorry Hire screen — rejected by Product Owner for excessive operational steps.
2. Convert Broker enquiries asynchronously outside a transaction — rejected because partial Bilty creation without Lorry Hire violates financial/operational integrity.

## Consequences

- `EnquiryConversionService`, `EnquiryBookingDetailsService`, `EnquiryQuotationService`, and `EnquiryController` enforce combined validation, readiness checks, permission verification (`lorry_receipts.create` + `broker.lorry_hire.create` + `enquiry.convert`), Broker module entitlement, and idempotent replay.
- `enquiry_conversion_lorry_receipts` stores `lorry_hire_id` alongside `lorry_receipt_id` (unique per Lorry Hire where present) so converted enquiries immediately expose both View Bilty and View Lorry Hire links.
- Existing tests asserting the prior Bilty-only Broker conversion restriction are updated to assert combined Bilty + Lorry Hire creation and atomic rollback while preserving security and financial assertions.

## Related

- `ADR-014-enquiry-conversion-unified-lr-only.md` (partially superseded for Broker)
- `docs/implementation/ENQUIRY_WORKFLOW_RECONSTRUCTION.md`
- `Rules.md §7, §11`; `PRD.md §9, §13`; `Architecture.md §2`; `Design.md §5`
