# TruckBill Platform — Full Rules and Calculation Specification

**Status:** Approved by Product Owner — Phase 0 governing baseline.  
**Approval date:** 21 November 2026 | **Approval scope:** Phase 0 governing baseline.  
**Approval subject to:** Accepted Pending, Deferred and Proposed exceptions (PO-EXCEPT-001). User-supplied tax and TDS rules still require professional legal validation before production (TB-TAX-001 remains Pending). Phase numbering follows `Phases.md` only (DEC-001).

## 1. Rule precedence

Security and tenant isolation → immutable financial/audit integrity → explicit module rule → global platform rule → UI convenience. Permission cannot bypass business restrictions. Entitlement, feature availability, role permission and business eligibility must all pass.

## 2. Identity, ownership and access

- Internal Team and Customer identities are mutually exclusive.
- No public self-registration; reuse identities; never overwrite passwords.
- Customer branch access is explicit; no All Branches. New branches do not grant existing users access.
- Exactly one Owner/company; Owner Panel only Owner.
- Only Internal Super Admin/Admin transfers ownership to existing Customer User.
- New Owner receives Owner privileges; old Owner loses access to that company; other users unchanged; new Owner sessions invalidated; history retained.
- Customer single active session across web/mobile; Internal Team multi-session.
- Password change/deactivation invalidates customer sessions.
- **Email changes (DEC-009):** only through authorized administration for Internal and Customer identities; no self-service email change. Pending: verification, notification, uniqueness and audit field details.
- **No self-service account deletion (DEC-006).** Account lifecycle uses authorized administrative processes. Hard deletion and restoration of identities are prohibited (DEC-003).
- **Owner identity deactivation** is distinct from **company deactivation**. A deactivated Owner identity cannot log in.
- **Company deactivation (DEC-002):** Does not deactivate the Owner identity. Branch Panel access is blocked for the Company Owner and all company users of that company. Owner Panel remains accessible for an active Owner (login-capable identity with Owner designation) for company-level administrative and billing information. Must not restore operational Branch Panel access. No data deletion. Authorization must not apply company deactivated status as a blanket deny that blocks this Owner Panel exception (Architecture §3). Pending: exhaustive Owner Panel action list while deactivated — do not invent.
- Ordinary user with no memberships after access revocation is soft-deleted, except loss solely due to Owner/company deactivation.
- Last active Super Admin cannot be demoted/deactivated.

## 3. Roles and permissions

- Action permissions assigned to roles, not users; customer roles assigned per branch.
- Owner designation separate.
- Delete is an explicit permission, never inferred from a role name. Customer Admin receives applicable operational Delete permissions by default. Delete remains subject to module restrictions, mandatory remarks and audit logging.
- Role cannot be deleted. Deactivated role cannot be newly assigned; affected users must be reassigned before branch access continues.
- Permission changes immediate; cache invalidation.
- Internal/customer permission domains separate.
- Super Admin unrestricted system-level.
- Every API, export, print, download, report and background job rechecks authorization.

## 4. Audit and deletion

- **Creation does not require an operator-entered Reason or Remark** for ordinary records (Company, Branch, User, Party, Vehicle, supporting Masters, GST/TDS masters, State/City, Accounting Masters, Bilty, Lorry Hire, and equivalent create / inline quick-create flows). Automatically generated audit events still record who created the record and when.
- Do not remove legitimate operational text fields (Accounting Narration, CRM Notes, Expense Description, optional business remarks on documents) merely because they accept free text.
- Every edit/update/deletion/deactivation/reactivation requires a meaningful operator remark.
- Cancellation, financial reversal, and other consequential corrections require reason and applicable cancellation date/time where the module defines them.
- Audit stores actor, timestamp, old/new values, deletion state.
- Mutation and audit event atomic.
- Audit immutable.
- **No hard delete or restore (DEC-003)** for user identities, companies, branches, business records, financial records, documents and audit records.
- Use controlled deactivation or soft deletion only where the applicable module requirements permit it.
- Soft delete requires explicit Delete permission and dependency checks.
- Do not invent one universal deletion workflow for every record type; follow module-specific rules. Unresolved lifecycle details remain Pending.
- Financial posted entries, approved invoices and contract snapshots follow stricter immutability rules.
- Cancellation is not deletion.

## 5. Company/data scope and masters

Shared Data=company-wide; Branch-wise Restricted=branch-wide. Party, Vehicle, Bank/Cash follow. Duplicate Parties across branches allowed. Station Master shared across Owner companies. Default transporter scope follows Data Visibility; station can have different default by company/branch; user can override; saved Bilty not affected by later default changes.
Goods Type, Truck Type, Tyre Layout, Document Type, Expense Categories and Package Type Owner-specific. Payment modes centrally seeded: Cash, Bank Transfer, UPI, Cheque, NEFT, RTGS, IMPS, Other. GST rates/TDS rules centrally managed.

## 6. Party and tax rules

Party roles: Customer, Truck Owner (`truck_owner`), Transporter (`transporter`), Driver, General Vendor, Pump Vendor. Parties with an active Customer role are eligible as Billing Customer, Consignor and Consignee. Consignor and Consignee remain transactional Bilty fields, not Party Master roles. **Truck Owner and Transporter are separate Party roles** sharing one `Party` identity, TDS rule evaluation, Bank Details, 194C(6) Declaration and Book Balance capability. Truck Master accepts **Truck Owner** parties only; Broker **Pay To Owner** inherits the selected Market Vehicle's Truck Owner; **Pay To Agency** accepts **Transporter** parties only; dual-role parties retain a single identity; downstream financial operations accept either eligible Payee role. Multiple roles allowed; role mandatory on creation; edit/remove with remark/audit; removing role retains details. No mandatory uniqueness across GST/PAN/mobile/email; no custom role fields; no common opening balance/balance type/credit limit.
Customer fields: Name*, Contact Person, Contact Number*, Email, GST, PAN, Is GST Applicable default Yes, State*, City*, Address.
Transporter: Name*, Email, GST, PAN*, PAN Status*, Contact Person, Contact Number*, State*, City*, Address, Declaration*, TDS%_, adjustment remark, optional one bank account, Short Name, Beneficiary ID, Number of Goods Vehicles.
Driver: Permanent/Market, Name_, Mobile*, License Number mandatory Permanent, Address, License Expiry. Permanent-only Joining Date, Aadhaar, PAN, Bank Name/Account/IFSC, Emergency Contact Name/Mobile, Monthly Payment Base.
General Vendor: Name*, Contact Person*, Contact Number*, Email, State, City, GST, PAN. Pump Vendor: Name*, Contact Person*, Contact Number*.
GST company config: Regular/Composition/Unregistered; FCM/RCM; GSTIN conditional. Party Is GST Applicable controls GST, no transaction override. Rate snapshot; intra CGST/SGST, inter IGST. Composition Bill of Supply/no GST. Unregistered no GST. RCM shows statutory notice and excludes GST from net payable per configured treatment. **Professional legal/tax validation required before production (external validation; Pending until validated).**
Transporter TDS: Owner declaration valid and <=10 goods vehicles=0%; >10=standard rate. Agency ignores declaration and applies standard rate by PAN/entity type. Invalid/inactive PAN=20%. Active PAN fourth char P/H=1%; C/F/A/B/J/L/T=2%. Manual override requires remark. April 1 declaration resets No and recalculates. Basis original loading weight or original fixed freight; unloading adjustments do not alter. Submission lock affects TDS only. Snapshot basis/rate/amount per Lorry Hire. TDS rules structured AND/OR, priority, active/inactive; no match config error; changes apply new transactions only. Validate legal rules before production.

## 7. Enquiry

External website enquiry uses token-authenticated webhook, enters central unassigned company queue and requires authorized branch assignment. Internal enquiry attaches current branch. Simplified customer-facing lifecycle advances automatically from business actions: `New → Quotation Requested → Quotations Received → Transporter Finalized` (persisted `selected`) `→ Booking Details Pending → Converted` (plus `On Hold`, `Cancelled`, `Rejected`); communication delivery status tracks separately and never fabricates delivery success. Customer resolution links authorized existing Customer Master records when reliably matched and otherwise retains submitted contact fields without auto-creating duplicate Customer Master records prior to operator selection or Quick Add. One vehicle type per enquiry; quantity may be multiple. Multiple goods rows. Active `Transporter`-role Parties only for quotation requests without confidential Customer Freight disclosure; manual quotation entry supported with or without prior request; one active quotation per transporter/enquiry with audited revisions (`remark` required). Finalized quotation supports optional negotiated `agreed_freight` (preserving original `quoted_freight`) and audited transporter changes that invalidate obsolete transporter-specific vehicle/driver/hire details while preserving Customer/Goods info. Whole enquiry conversion only; all requested vehicles arranged; no partial/split conversion. Under **ADR-016 (4 December 2026, superseding ADR-014 for Broker workflow)**, finalized **Broker** enquiry conversion atomically creates **both** the **Bilty** (`LorryReceipt`) and **Lorry Hire** (`LorryHire`) in a single transaction, inheriting the finalized Transporter as Agency Payee and keeping Customer and Transporter freight strictly separate (`Converted` only after both exist); OwnFleet enquiries continue converting to `LorryReceipt`/Trip without forcing Lorry Hire creation. Duplicate conversion prevented. Retain assignment, follow-up, status, communication and quotation history.

## 8. Unified LR

One LR foundation. Broker From/To optional open text, Consignor/Consignee required. OwnFleet From/To Station Master required, Consignor/Consignee optional. Partload From/To Station Master and Consignor/Consignee required. No loading/delivery address fields.
Goods: Goods Type, Package Type, units, actual/charged weight, rate type/rate/freight, optional goods value. Actual and charged weight separate/manual. Rate types Fixed, Per Package/Unit, Per KG, Per MT, Per Actual Weight, Per Charged Weight. Goods Value row-level and LR-level optional and not synchronized. Multiple EWBs; number required, date optional, Valid Until required. Freight per goods row; additional LR charges multiple positive amount/description; no LR discount.
Numbering Auto/Manual; scope follows Data Visibility; manual alphanumeric; duplicate check. Sequence adjustment requires remark/audit.
Editable until delivery; all goods delivered together; delivered locks entire LR. Cancellation before delivery blocked by active Trip/Lorry Hire; eligibility may reopen after relevant Lorry Hire cancellation. Pending-only soft delete with dependency checks.

## 9. OwnFleet Trip

One OwnFleet Bilty creates and binds one internal Trip atomically in a single transaction (no separate Trip creation page/workflow); Multi-Point Trips generate connected sibling Bilties sharing one `trip_id`. One vehicle and driver operate for the full trip; selecting an Own Vehicle auto-populates its Primary Driver and allows selecting a Permanent or Temporary driver as a trip-only substitute without altering Vehicle Master assignment.

**Trip Types (`One Way`, `Round Trip`, `Multi-Point`):**

- **One Way:** Loading/Unloading Station Master required, Consignor/Consignee optional, common goods grid & charges, Trip Planning, optional details; no return-leg or multi-point allocation fields.
- **One Way:** Sequential route legs (`trip_route_legs`) from Origin through optional intermediate stops to a final Destination that does **not** return to Origin. Intermediate stops alone do not make the Trip Multi-Point. Goods and freight follow the legacy per-segment arrangement on a single primary Bilty (PO OwnFleet Trip-Type Reconstruction, 1 December 2026).
- **Round Trip:** Sequential route legs Origin → one or more stops → Origin (final Destination is derived from Origin; the operator does not re-select Origin as Destination). Empty segments (`is_empty_leg`) need no cargo or Billing Customer. **PO-P4-ROUND-TRIP-CUSTOMER APPROVED (1 December 2026, Product Owner): per-segment Billing Customer** — each loaded segment may bill its own Customer (default: Receipt Details Billing Customer) and persists as its own sibling Bilty on the same internal Trip (`trip_sequence_no`, `trip_route_legs.lorry_receipt_id`) so the unified FTL invoice can bill each customer without double-billing. Historical Round Trips keep one customer for all segments (forward migration backfill).
- **Multi-Point:** Single Billing Customer per Trip. Pickups (`P001…`: Station, optional Consignor, Goods Type/Description, Weight MT, Pickup Date) and Drops (`D001…`: Station, optional Consignee) link via explicit Pickup→Drop allocations (Package Type, optional No. of Units, Actual/Charged Weight MT, Rate Type, Rate, Freight, optional Distance/EWB/Goods Value). Total pickup weight must equal total allocated drop weight before save. Each Pickup→Drop allocation generates one connected Bilty sharing `trip_id`, `trip_sequence_no`, `trip_pickup_code`, and `trip_drop_code`. **PO-P4-MULTIPOINT-CHARGES DECIDED (1 December 2026, Product Owner): keep Trip-level Additional Charges on the lead (first) Bilty only** — no proportional split.
- **Trip Schedule (OwnFleet reconstruction, 1 December 2026):** Bilty Date **is** the Trip Start Date. Operators do not enter Start Date, Start Time, or Expected End Time. Only Expected End Date is collected (must not precede Bilty Date). Internal timestamps may derive start-of-day / end-of-day consistently; historical timestamps on existing records are preserved.
- **Trip Type switching & structural lock:** Switching Trip Type preserves compatible Receipt Details, Vehicle/Driver, and Trip Planning, prompts for confirmation before discarding meaningful route/goods/allocation state, clears incompatible route fields, and is locked on Edit once expenses, advances, non-Pending Trip status, or invoices exist.
- **Trip Planning:** Grouped into Schedule (`start_at`, `expected_end_at`), Distance & Vehicle (`planned_starting_odometer`, `expected_distance` optionally synced from leg/allocation distances), Diesel Planning (`planned_mileage_km_per_liter`, auto `planned_diesel_liters = expected_distance ÷ efficiency` unless manually overridden, `diesel_rate_per_liter`, `diesel_budget = litres × rate`), Driver Advance (planning estimate only unless a Bank/Cash disbursement account is explicitly selected), and Notes. Planned figures are clearly badged and never post GL accounting entries.

Multi-point pickup/drop runtime rules:

- Pickup: Station, Consignor, Goods, Weight, Pickup Date.
- Drop: Station, Consignee, selected pickups, allocation weight, Rate, Freight, Distance, Package, EWB, Goods Value.
- Pickup can split across drops; drop can combine pickups.
- Total allocated weight per pickup must exactly equal original before completion; partial allowed Pending/In Progress on Trip workspace, while unified Multi-Point Bilty create/edit requires exact pickup-drop weight balance before generating sibling Bilties.
- Allocation >0; rate may be zero; freight may be zero per allocation but total freight must >0. Distance/package/EWB/Goods Value optional.
- Distance manual per pickup-drop; automated routing deferred. Pickup Date only; no Drop Date.
  Dispatch Pending→In Progress; starting odometer required, no comparison with last vehicle odometer. Departure datetime optional; blank defaults dispatch timestamp. Completion end odometer > start, actual arrival required/default current editable; distance=end-start. Expected end optional; if set Early/On Time/Delayed else N/A; company timezone.
  Cancel Pending/In Progress only Owner/Admin; cancellation date/time/reason; no cancellation odometer. Cancelled visible, income/expenses retained. Pending-only soft delete with Delete permission, even with expenses; exclude from normal lists/reports/operational calculations/profit but retain income/expense/docs/history. No restore. In Progress/Completed/Cancelled cannot soft-delete.
  Expenses multiple: category/date/amount, optional payment mode, Paid From Bank/Cash, remarks. Diesel litres/rate/odometer required; amount litres×rate. Trip mileage only if reliably attributable else Not Available. Vehicle mileage estimate from consecutive diesel entries without full/partial tank distinction, may fluctuate, not change configured mileage. Planned diesel quantity/rate optional; amount if both; planned efficiency optional; no planned distance. Trip profit=agreed LR freight+additional charges−trip expenses; GST not revenue.
  POD multiple, optional, after delivery; not required to complete. Supporting docs multiple. Global file rules.

## 10. Invoice engine

Completed OwnFleet LR individually or multiple completed uninvoiced LRs same customer. Separate particulars=LR lines; Combined=one freight line with annexure references. Custom positive charges with descriptions (detention, demurrage, halting, loading surcharge, other), included in invoice/GST.
Additional charges editable only Pending/no payments; lock after first payment; edit remark/audit.
Payment fields Amount Received, TDS 194C, Shortage/Damage Deduction, Discount (reason mandatory), Payment Date, Mode, optional Reference, Fill Net. Settlement=Amount Received+TDS+Deductions. Cannot exceed remaining balance. Cumulative TDS<=base freight. Payment immutable after save. Status Pending/Partial/Paid.
Invoice TDS 1% Individual/Transporter, 2% Company/Corporate; base freight excluding GST/additional charges; separate from transporter TDS. GST follows company config and snapshot.
Cancel only unpaid, reason mandatory. Cancelled/deleted unpaid LR may be reinvoiced. Separate Auto/Manual numbering.
Delete only latest eligible Pending/no-payment invoice in scope; second-last only after latest deletion. Shared Data latest company-wide; Restricted latest branch-wide. Number reusable after soft-delete; original record/audit retained; new internal ID; active-only duplicate check.

## 11. Broker/Market-Hired

Market vehicle Bilty→Lorry Hire→transporter vouchers→Memo/POD delivery→post-delivery adjustments→customer invoice.
Transporter freight per goods row corresponding LR row; rate type/rate/amount; Fixed Amount override. TDS rules as section 6; store Owner/Agency and original basis snapshot.
Vouchers multiple advance/final and partial. Modes Bank, Cash, Paid to Pump, Adjust in Advance. Bank/Paid to Pump Pending; Cash/Adjust in Advance In Progress. Daily page defaults today; multiselect; Pending→In Progress→Paid. Bulk only same transporter and vehicle; separate amount per voucher; common mode/type/date/remark. Transporter Book Balance auto-updates.
Lorry Hire cancellation Owner/Admin only; show freight/TDS/adjustments/payments/outstanding; ask settle: Yes transfers applicable outstanding to Transporter Book Balance; No retains against cancelled Lorry Hire. Reason/audit. Active Lorry Hire cannot delete. Cancelled Lorry Hire auto-soft-deleted if associated LR soft-deleted. Active Lorry Hire blocks LR deletion.
Bilty cancel only after Lorry Hire cancelled; delivered cannot cancel. Pending-only soft delete; active Lorry Hire blocks; cancelled Lorry Hire auto-soft-deleted with Bilty. In Progress/Delivered/Cancelled cannot soft-delete.
One POD/Memo number can attach multiple Bilties; bulk same-customer assignment; individual delivery record; multiple attachments.
Adjustments: detention adds transporter balance; deviations add transporter balance; misc expenses deduct transporter balance; unloading weight recalculates customer/transporter freight using lower loading/unloading unless fixed; shortage/damage deduct transporter balance and customer invoice. Multiple unloading adjustments preserve old/new weight/date/time/user/reason; original loading unchanged; latest unloading used; TDS original. Multiple shortage/damage retain type/quantity/rate/amount/date/reason/creator/time.
Customer invoice only after delivery/adjustments. Select Billing Customer. With POD/Memo section multi-select; without section individual; both on same invoice for same customer; prevent duplicates.
Linked Bilty: min 2; common group no/date/vehicle/payee/driver/reference; each independent LR/GR/invoice/customer/consignor/consignee/stations/goods/units/weight/rate/amount. Lorry Hire per Bilty before voucher payment. Group payment proportionate by each Lorry Hire outstanding after TDS/adjustments/prior payments; no over-allocation; separate voucher/payment per Lorry Hire.

## 12. Partload

**Excluded (DEC-005):** Partload Expense Management is out of scope. This does not restrict OwnFleet expense management (Rules §9 trip expenses/diesel and OwnFleet-related catalogue add-ons in §15).
Paid, To Pay, TBB, FOC. Charges Freight, Bilty Charge, Surcharge, Handling, Risk/Door Delivery, Cartage, custom, Less Advance. Cartage Cash/Due linked ledger. TBB freight may finalize later. GST liability Consignor/Consignee/Transporter/Exempted under company GST config; intra CGST/SGST, inter IGST. Multiple EWBs (number/validity), declared goods value, customer invoice number, Private Marka, Delivery At transporter. To Station auto-selects station default; manually change; later default changes do not alter saved Bilty.
Status Pending→In Transit on outgoing Challan (not Loading Report)→Inward/Delivery/Forward→Delivered via DR. Pending Bilty can cancel even with advance; retain history/reason. Delivered cannot cancel. Pending-only soft delete with dependencies.
Loading Report: date/from/to/truck/driver/remark; Pending and eligible inward/forward items; select physically loaded; print grouped by destination with Bilty/GR, Private Marka, Consignee, goods, packages/totals; generated on fly, not saved, no status change, multiple destinations.
Challan header From/To Station, Truck, Driver, Date, Auto/Manual No, Remark. To Station defaults transporter from Station Master, editable; Delivery At separate transporter. One Challan may contain Bilties assigned to different transporters. Auto totals: Weight, Nugs, To Pay, Paid/Advance, Crossing Freight, Cartage/Dalali/PF, GST. User enters Labour Commission, Kat, Home Delivery, Truck Freight, Cash Receive, Cash Paid. To Account any Party. Formula exactly:
`TOTAL = toPayAmount + crossingFreightTotal - labour_charge - kat - home_delivery_charge - truck_freight + cash_payment - cash_received`
Cash Receive=cash_received; Cash Paid=cash_payment. Do not invent transporter-wise settlement breakout.
Main Challan consolidates multiple regular Challans; sub-Challan belongs max one Main. Header Main No/date/from/to/remark; Truck/Driver stay on sub-Challan. Calculated totals include Weight, Nugs, To Pay, Paid/Advance, Crossing Freight, Cartage/Dalali/PF, GST, Labour, Kat, Home Delivery, Truck Freight, Cash Receive, Cash Paid, TOTAL, To Account. To Account and amounts auto-calc but editable; overrides persist. Number Auto/Manual, Data Visibility scope, alphanumeric manual, duplicate check, sequence changes remark/audit.
One Inward Register per incoming Challan. External manual; TruckBill QR/Exchange Code. Anyone can scan/enter; no login-based exchange authorization or sender revocation; code fetches data. Receiver reviews before create. Packages and Weight each one final editable value. Header Inward No/date/from/to receiving branch station/incoming Challan no/date/truck/driver/remark. Details GR/Bilty/date/from/to/consignor/consignee/goods/packages/weight/booking basis/freight/home delivery/Private Marka/Agent/disposition. Delivery if destination equals receiving branch station; otherwise Forward/Crossing. Forward independently with new vehicle/driver/transporter; original GR retained.
DR fields DR No/date/GR/mode Cash/Bank/Due/Consignee/Haste/Payment Due From/Freight/Handling/Delivery/Stationery/Demurrage/Other/Carriage/Subtotal/GST On Total Charge or Delivery Charge/GST/GST Pay By Consignor/Consignee/Transporter/Less/Total. GR popup shows inward detail. One DR/GR; one mode only. Cash→receiving branch cash; Bank→branch bank; Due→Payment Due From. Save auto-posts and marks GR Delivered. Final positive/negative Challan amount updates selected To Account party ledger; cash/bank changes only on actual payment. Party settlement separate from cash/bank. DR numbering common config Auto/Manual scope Data Visibility; sequence changes remark/audit. Edit with Edit/remark/audit/accounting. Delete with Delete/dependency/remark/soft delete; reverse entries/cash-bank and revert GR only if no downstream dependency; else block; preserve original and reversals.
Paid: full at booking Cash/Bank, no partial. To Pay: full at DR, no partial; DR Due is bulk invoice receivable, no immediate cash/bank. TBB invoice regardless of Bilty status; receivable when invoice created; partial/multiple payments. FOC all booking/freight charges zero (freight, bilty, surcharge, handling, risk/door, cartage, custom, less advance), no invoice/receivable. Bulk Invoice may include eligible To Pay and Due records; exclude invoiced; unified invoice rules.

## 13. Accounting

Central double-entry. Company books, branch attribution, FY April–March, chart of accounts/groups/ledgers, cost centres, opening balances. Vouchers Receipt, Payment, Contra, Journal, Sales, Purchase, Credit Note, Debit Note, Bank Reconciliation.
Posting intent: customer invoice Dr Customer / Cr revenue and GST; customer payment Dr bank/cash / Cr customer; invoice TDS Dr TDS receivable / Cr customer; Lorry Hire Dr freight expense / Cr transporter payable; transporter advance Dr advance / Cr bank/cash; transporter payment Dr payable / Cr bank/cash; transporter TDS Dr payable / Cr TDS payable; Trip expense Dr expense / Cr bank/cash/payable; Partload Paid Dr cash/bank / Cr income; To Pay DR Dr receivable / Cr income/GST; TBB invoice Dr Billing Customer / Cr income/GST; DR settlement according to mode. These mappings are posting intent and require accounting/tax review before production (**external validation required; Pending until validated**).
Reports: Account Ledger, Party Ledger, Cash Book, Bank Book, Day Book, Trial Balance, P&L, Balance Sheet, Receivables, Payables, Expense Summary, GST Summary, TDS Summary, Voucher Register, Bank Reconciliation.
Every posted voucher balances and is immutable. Correction by reversal/replacement. Source-linked idempotency. Closed period blocks unauthorized backdating. Cash/bank movement distinct from party-ledger settlement. Reports derive from ledger.

## 14. Files and storage

2 MB/file; JPG/JPEG/PNG/WEBP/PDF/DOC/DOCX/XLS/XLSX. Private S3, server validation, malware scan, authorized access. Failed upload no quota. Soft-deleted attachments retained and count toward quota. Replacement only releases old after new succeeds and old eligible for cleanup. Temporary uploads count after permanent attachment/storage. Periodic S3 inventory reconciliation.

## 15. Subscription rules

15-day trial first company per Owner only; subsequent no trial. Starts on successful company creation; Core Modules and module-scoped trial feature add-ons follow the CRM Lead Interested Products (multi-select Broker / OwnFleet / Partload) for the full active trial via the verified Lead → invitation → Owner → first Company association; invitation snapshots are historical only; Lead product changes during trial sync entitlements immediately without restarting/extending the trial or resetting credits; empty Lead product selection is blocked while a trial is active and never auto-expands to all modules; paid Active/PaidGrace entitlements come only from purchased subscription items and supersede any unexpired trial window (subsequent Lead edits must not alter paid entitlements); configurable capacity/usage limits apply; no trial grace; Owner Panel remains. Notifications activation, 7/3/1 days, expiry. See `docs/implementation/LEAD_BASED_TRIAL_ENTITLEMENTS.md`.
Paid grace configurable 10 days, view-only; after restriction; Owner Panel remains.
One company billing account/common renewal date. No base fee. Capacity: 2 branches incl HO, 3 seats each (6 total); extra branch ₹299/month including 3 seats; extra user ₹60/month or ₹650/year; additional truck ₹500/year prorated; Owner not billable.
Core plans/add-ons are configurable starting catalogue values, not hardcoded. Initial Core prices: Broker Micro 600 LR ₹5,000; Starter 1,200 ₹9,000; Growth 3,600 ₹12,500; Business 10,000 ₹30,000. OwnFleet Lite 5 vehicles ₹5,000; Starter 15 ₹10,000; Growth 50 ₹20,000; Business 100 ₹36,000. Partload Starter 2,000 ₹4,000; Growth 6,000 ₹9,000; Business 18,000 ₹25,000. Initial add-ons: Lorry Hire/Voucher ₹3,999; Invoice ₹3,999; Advanced Expense ₹2,499; Vehicle Documents ₹1,999; Tyre ₹3,999; Battery ₹1,999; Vehicle Maintenance ₹2,999; Spare Parts/Store ₹3,999; Workshop/Job Cards ₹3,999; Challan/Main Challan ₹1,999; Inward/DR ₹1,999; Accounting ₹5,999 yearly. GPS, messaging, compliance API, storage usage-based.
Bundle 0/10/15. Tenure monthly0, quarterly5, half-yearly8, yearly15, 3-year full advance25, 3-year annual instalments20. Eligible renewal 5%. Coupon percent/fixed/extra months. Monetary cap 30%; extra months excluded. Order base→bundle→tenure→renewal→coupon. Display list=base/0.75. Monthly/quarterly/half-yearly amount = annual × subscribed months/12, then tenure discount; yearly annual; 3-year annual×3 before discount.
Actual-day proration: annual price × remaining days / total days in annual term; include activation day; leap-aware; common date unchanged; round 2 decimals; apply discounts/GST after prorated base; activate after payment; preserve calculation. Mid-term second module gets 10% on new prorated item; third gets 15%; no retroactive repricing/refund.
Upgrade immediate/prorated; downgrade next renewal; add-on immediate after payment; module/add-on removal next common renewal no refund; all items renew together. Early renewal starts after current expiry. Capacity increases immediate after payment/prorated; decreases next renewal. Revalidate downgrade limits at effective date; if excess, retain current plan and notify.
Broker/Partload quotas prorated monthly 1/12, quarterly 3/12, half-yearly 6/12, yearly full; 3-year quota refreshes each 12-month year; fractional floor; coupon extra months grant prorated quota. Unused included/purchased credits carry indefinitely, separate ledgers; no transfer/cash value. 80/100 alerts; at 100 block new billable LR/Bilty. Broker top-up ₹10/LR min20 multiples10; Partload ₹4/Bilty min50 multiples10; prepaid only, Razorpay success.
OwnFleet active vehicles include idle/maintenance; sold/scrapped/retired/deactivated excluded; deactivation releases; reactivation requires capacity.
Other service rates/limits centrally configured; prepaid service-specific ledgers; successful billable consumption only; no postpaid. Purchased credits retained indefinitely but usable only when service active. At 100 block that service only; other modules continue. Reserve in-flight requests idempotently; failed operations release reservations.
Storage shared company-wide; 80% alert, 100% blocks new upload/storage-consuming operations; existing authorized files accessible. Additional capacity after payment, prorated. Count actual file sizes, including retained soft-delete attachments. Failed uploads do not count. Replacement old remains until new succeeds and cleanup eligible. Periodic reconciliation.
Price protection: active contract retains agreed price until renewal; new price applies new purchases immediately and existing at renewal; prefer 30-day notice; negotiated override explicit/audited.
Cancellation: Owner request, effective common renewal; active until paid-through subject to expiry rules; no refund/credit; withdrawable before renewal. Individual add-on same. Reactivation uses current catalogue, verified payment, explicit modules/add-ons and new common renewal date; data retained.
Subscription is company-bound/non-transferable. Ownership transfer leaves contract, modules, add-ons, price, renewal and payments unchanged; new Owner gets billing access; old loses it; pending payment remains company-associated. Deactivation/suspension does not pause term or renewal. Suspension immediately blocks Branch Panel, Owner Panel remains; reactivation authorized Internal Team/audit.
Contract snapshots immutable. Catalogue changes affect new purchases/renewals. Corrections authorized with reason/audit; agreed midterm changes explicit amendment/effective date.
Initial manual Razorpay renewals are delivered in **Phase 3** per `Phases.md` (DEC-001); no mandate/auto deduction for that delivery. Do not refer to subscription billing as “Phase 1.” Verify signature/webhook; successful payment activates; failure no extension. Successful webhook completes after browser close; retries idempotent. Payment and invoice number approval independent. Draft invoice after verified payment; proposed sequential number editable before approval; lifecycle Draft→Awaiting Number Approval→Approved/Issued→Emailed. Approval only invoice number; no rejection. Approved number locked even for Super Admin. Email failure does not reverse approval. Invoice issuer details centrally managed. Financial-year numbering configurable. No in-system refund initiation/reversal. External refund handled outside system; manual record adjustment with evidence/remark/audit, original preserved.
Reconciliation: webhooks primary; scheduled compare Order ID, Payment ID, company, amount, currency. Mismatch/unmatched/delayed to exception queue. Manual confirmation only with verifiable evidence, authorization, remark/audit.
Broker/Partload credits remain indefinitely; cannot consume while module inactive/restricted; reactivation restores. Service credits same, service-specific. Storage/usage visible in Owner Panel.

## 16. Communications

Central SMS/WhatsApp/Email platform. Provider status and billable status separate. Webhook signature verified/deduplicated. Consent/opt-out enforced. SMS applicable TRAI/DLT, WhatsApp approved templates/opt-in, email SPF/DKIM/DMARC. Templates versioned. Failed non-billable provider operation releases reservation. Provider-specific billable status is configurable. 80% alert; 100% block only exhausted service.

## 17. Assets

Vehicle documents: RC, Insurance, Fitness, PUC, National/State Permit, Road Tax, other configurable. Multiple history; renew creates new record; expired visible; reminders.
Tyres individually tracked; position from Tyre Layout; fitting/removal odometer and date; each reuse new cycle; cumulative history.
Batteries individually tracked; install/removal cycles, dates, odometer, reason, user, warranty.
Maintenance preventive/corrective; due by date/odometer; cost feeds Accounting once; downtime.
Inventory: part master, receipt/issue/return/adjustment/transfer/purchase return/job card issue; weighted average cost; prevent negative by default; adjustment permission/remark; damaged/expired separate.
Job Card: Draft/Open/Inspection/Work in Progress/On Hold/Completed/Closed; cancellation separate with reason. Labour, parts, external services, attachments, before/after photos, completion notes. Part issue decreases stock; return separate movement; external workshop may create vendor payable; no duplicate expense.

## 18. Acceptance

Every feature requires field validation, state transition tests, permission/tenant tests, audit/remark tests, cancellation/deletion dependency tests, accounting/reversal tests, entitlement tests, idempotency/retry tests, file/notification tests and operational monitoring. No production release without security, reconciliation, backup/restore and load certification.

## 18A. Geographic Master Enforcement

All Company, Branch, Party, Station and other Master-based geographic inputs must use valid State and City Master relationships. Custom State and City values are permitted exclusively for CRM Leads, including public website Lead submissions. Shared geographic services must not provide unrestricted text fallback for Master-based entities.

- When geography is optional, empty values remain permitted; any provided location must resolve to an active Master record with a valid State↔City relationship.
- Missing locations are created only through the shared Add State / Add City quick-create workflow (catalogue-safe State codes; duplicate City prevention).
- Denormalized State/City name columns on Master-based entities, where retained for presentation or search, must be derived from the selected Master records — never trusted from client free text.
- CRM Lead geography is stored as text without mandatory State/City foreign keys. Selecting a Master on a Lead form persists the Master name as text and does not invent a global Master from unmatched Lead text.

## 19. Codebase Cleanliness, Minimalism and Dead Code Elimination

These rules are permanent and mandatory for every implementation task.

### No unnecessary files

Do not create files without a clear implementation, testing, configuration or documentation purpose. Remove obsolete exclusive components, controllers, services, requests, utilities, types, routes, assets and duplicate documentation after verifying no valid consumer remains.

### No unnecessary database fields

Every column must have an identifiable business, technical, security or historical integrity purpose. Do not retain fields merely because a legacy system used them, a prior iteration needed them, a template expected them, they are hidden from the UI, or they might become useful someday. When a field becomes obsolete, migrate consumers and remove it through a safe forward migration.

### No hidden obsolete functionality

Removing a feature means removing its exclusive UI, routes, controllers, services, validation, permissions, types, configuration and tests. Do not hide a navigation entry or form field while retaining an unnecessary implementation. Preserve shared infrastructure and historical records where required.

### No duplicate implementations

Reuse existing domain services, form components, validation, query builders, authorization, API clients, confirmation frameworks and master-creation components. Do not create parallel implementations for the same business operation.

### No unnecessary lines of code

Remove unused imports, variables, functions, unreachable branches, obsolete commented-out code, redundant wrappers/transforms, duplicate validation and temporary debugging statements after a feature is replaced.

### No speculative architecture

Implement only approved requirements. Do not add abstractions, fields, feature flags or services for hypothetical future use without a documented reason. Prefer the simplest maintainable design that satisfies the approved rules.

### No excessive documentation

Maintain authoritative documents. Prefer updating an existing record over creating parallel progress/audit documents for small corrections. Avoid contradictory governing artefacts.

### No unnecessary dependencies

Review new packages before installation. Remove unused packages only after confirming no consumers. Prefer existing project capabilities. Do not remove required security, testing or build dependencies merely to reduce counts.

### Safe cleanup

Cleanliness must never compromise historical financial records, audit history, migration integrity, security, authorization, test coverage, public API compatibility, approved business rules or operational functionality. Do not delete legitimate defensive code to reduce line count.

### Mandatory cleanup before every task completion (Definition of Done)

Before completing any implementation task: review the full diff; remove unused imports/variables and temporary debug code; remove obsolete exclusive routes/components/helpers; review newly introduced database fields and duplicated business logic; update or remove obsolete documentation; run applicable static analysis and relevant tests. A feature is not complete if its replaced exclusive implementation remains unnecessarily in the codebase.

## 20. Operator UI layout and registers (permanent)

- **Full-width forms:** Page forms must use the available workspace content width. Do not leave half the viewport empty via unnecessary `max-w-*` clamps, nested half-grids, or parent columns that park read-only chrome beside the editable form. Use responsive 2–4 column field grids on desktop, wrap on tablet, single column on mobile. Tables, descriptions, role selectors and substantial sections use full width.
- **Registers:** Master and management registers must not permanently embed creation forms on the listing page. Pattern: heading, Add action beside the heading, compact filters, data table, pagination, row actions.
- **Creation surfaces:** Ordinary creation uses a dedicated page, modal or sheet appropriate to form complexity. Simple masters use modal/sheet; complex records use a dedicated page. Each entity has one authoritative reusable creation form shared with Quick Add.
- **Role-based forms:** Display only information applicable to the selected roles. Combine multi-role requirements without duplicate fields. Frontend and backend validation must share the same role-specific rules.
- **Operator language:** Operator-facing UI must not expose PRD/phase references, permission scopes, technical enum names, internal implementation notes or other development terminology. Use simple business descriptions only.

## 21. Mandatory Field Indicators (Permanent)

- Every mandatory input, select, textarea, searchable combobox and required selection across the portal must display a single red asterisk (`*`) via the shared `Label` component (`resources/js/components/ui/label.tsx`).
- Never hardcode `*` inside label copy or add ad-hoc inline asterisk markup on individual pages.
- Conditional mandatory indicators must dynamically mirror actual backend validation rules (such as GSTIN/GST rate for GST-registered profiles, Truck Owner for Market Vehicles, Truck Type & Tyre Layout for Own Vehicles, Driver Licence for Permanent Drivers, TDS override remark, financial mode dependencies, and required State/City selectors).
- Never mark optional fields as mandatory; preserve accurate `required` / `aria-required` attributes for accessibility and keyboard/screen-reader parity.

## 22. Centralized Subscription Entitlement Enforcement (Permanent)

- Active Company subscription status, subscribed Core modules (`broker`, `ownfleet`, `partload`), active add-ons and active Trial / Paid Grace / Restricted rules must resolve through one authoritative `CompanyCapabilityResolver` at Company scope — never Owner-wide when an Owner holds multiple Companies with distinct plans.
- Effective authorization requires all applicable gates: authenticated user, active Company/Branch workspace membership, User RBAC permission, active Company subscription capability, and resource ownership. User permissions must never override missing module entitlements; module entitlements must never override missing user permissions.
- Navigation, Vehicle ownership creation options, Master selectors/Quick Add, unified Bilty workflow, reports, exports and direct HTTP/API routes must enforce the centralized capability map.
- Subscription expiry, Paid Grace or module unavailability must preserve historical operational records, Masters, financial balances and audit trails for authorized read/reconciliation while blocking unauthorized new transactions.
- Capability and permission caches must be invalidated immediately upon subscription activation, renewal, trial start, add-on purchase or lifecycle transition.

## 23. Simplified Subscription Purchase, Platform Billing, Centralized RBAC & Accounting Add-On

- **Simplified Purchase & Explicit Company Scope:** Subscription purchase, module upgrades, and add-on additions use one compact explicit-Company purchase experience (`Select → Review → Pay → Activation`), backed exclusively by authoritative backend pricing, proration, GST calculation, and payment signature/webhook verification. Obsolete standalone catalogue/draft-management screens are removed.
- **Multiple Company Billing Profiles & Subscription Invoice Approval (Supersedes automatic issuance):** Internal Admin/CRM manages multiple Company Billing Profiles (`PlatformBillingProfile`) containing only the approved business fields (`Company Name`, `PAN`, `Company Logo`, `Contact Number`, `Email`, `Registered Address`, `City` & `State` Masters with Quick Add, `PIN Code`, `GSTIN`, `GST Rate` Master, `Bank Name`, `Account Holder Name`, `Account Number`, `IFSC Code`, `Website`, `Notes / Terms`), with no creation remark and mandatory edit remark plus previous/new value confirmation. Verified subscription/add-on payments immediately activate entitlements and create `Pending Approval` invoice records without automatically issuing approved invoices. Authorized Internal Team members review details, select a Billing Profile, manually enter an Invoice Number (unique per supplier registration and financial year), validate statutory GST issuance date windows and tax compatibility (blocking GST conflicts rather than altering paid amounts), and approve with concurrency locking to persist an immutable supplier/logo/customer/pricing/tax snapshot. Customer portals display `Invoice Pending Approval` and block invoice preview/PDF/email/direct URLs until approved, while keeping subscription invoices isolated from Customer transport invoicing.
- **Authoritative Role-Based Authentication Routing:** `PostLoginLandingResolver` is the sole authority for post-login redirects, resolving Internal Team directly to Internal Admin/CRM Dashboard (or authorized Internal intended URLs without requiring Customer identity/subscription/branch selection and clearing incompatible Customer workspace context), Customer Owner to Owner Panel, and Customer User to Branch selection or authorized Branch Panel while preserving single-active-session enforcement.
- **Centralized RBAC Management:** Internal Team Roles and Customer Roles are administered through one domain-separated Roles & Permissions interface with live permission comparison, mandatory audit remarks, immediate cache invalidation, strict non-escalation (administrators cannot grant permissions exceeding their own authority), last active Super Admin protection, and cross-domain isolation (Customer roles cannot receive Internal permissions). No-Freight View restrictions remain enforced across UI, APIs, Accounting, reports, exports, and drill-downs.
- **Accounting as Optional Paid Add-On:** Accounting (`accounting` add-on) is never auto-enabled by Core modules (`broker`, `ownfleet`, `partload`) and requires a positive configured catalogue price. Without active Accounting entitlement, transport workflows continue normally while Accounting navigation, manual vouchers, Accounting-only masters/reports, and new ordinary automatic GL postings are blocked. With active Accounting entitlement, `OperationalPostingBridge` / `OperationalAccountingPoster` records balanced, idempotent, company/branch-attributed GL entries; cutover opening balances support dry-run reconciliation without double recognition; expiry preserves historical GL records and allows controlled integrity reversals while catch-up preview/execution restores unposted eligible periods on renewal without duplication.

## 24. Subscription Administration, Party Master and Validation UX (Permanent)

- **Central subscription GST (supersedes the per-profile `GST Rate` field in §23):** One common subscription GST rate, selected from the GST Rate Master, applies to all subscription and add-on quotes, checkout and invoice approval. Billing Profiles no longer carry GST rate fields. Changing an existing rate requires an audit remark and confirmation; already quoted, paid or invoiced amounts keep their snapshotted rate.
- **Subscription catalogue administration:** Authorized Internal users maintain module plans and add-ons on the active catalogue. Creation needs no remark; every price edit requires a remark and previous/new value confirmation and is audited. Contracts, payment intents and invoices retain their own price snapshots, so edits never alter historical commercial records. Sales users (CRM view) may view the catalogue and use the calculator but cannot edit.
- **Subscription calculator:** The Internal calculator is a non-persistent estimate that uses the same authoritative pricing engine as Owner checkout (bundle and tenure discounts, capacity packs, common GST). It creates no subscription, quotation, payment or invoice record.
- **Party view and register:** The Party view shows only populated, role-relevant sections (basic, business/tax, driver, bank, and financial where authorized) without internal identifiers or permission details. The register shows Party Name with contact person, compact roles, contact number, location, GSTIN and status, with search, role, state, city and status filters and server-side pagination. Deletion requires confirmation and a mandatory remark.
- **Party roles via Edit only:** Roles are added or removed only through the Party Edit form, which reveals and validates the new role's mandatory fields. A role cannot be removed while existing operational or financial records depend on it; removed roles are deactivated (never deleted) with their details and audit history preserved.
- **Validation feedback:** Every rejected form submission must provide a visible, actionable explanation. Field errors must be associated with their corresponding inputs, and unmapped errors must appear in a shared form-level summary. Form values must be preserved.
- **Local test execution:** Full local test suites must only be executed when explicitly requested by the Product Owner.

## 25. Party Master, Market Vehicle and Station Corrections (Permanent)

- **TDS declaration:** The TDS Declaration Type is removed. Transporters record only **TDS Declaration Received — Yes / No**. TDS rule conditions may use `pan_status`, `declaration_valid`, `goods_vehicle_count`, `pan_fourth_char` and `entity_type` only. The zero-rate owner rule applies when the declaration is received and the transporter operates 10 or fewer goods vehicles. Historical Lorry Hire TDS snapshots are never rewritten.
- **PAN Status:** Only `Active` or `Inactive`, and the value may be absent. Legacy `valid` maps to `Active` and `invalid` to `Inactive`; any other legacy value is cleared. Unknown values are never treated as Active.
- **Party Short Name:** Every party has a dedicated Short Name. It starts as the Party Name and follows renames until the user customizes it. Centralized party search matches the Name and Short Name, ranking exact and prefix matches first. Documents always print the full legal name.
- **Party bank details:** Bank Name, Account Holder Name, Account Number, IFSC Code, Bank Short Name and Beneficiary ID are optional party-level fields for transporter, driver and vendor roles. They are visible only to users who may view financial details. Account numbers are masked on display, and leaving the account number blank on edit keeps the stored value.
- **Party confirmation:** Creation reviews the entered values in sections without a remark. Editing shows previous and new values with changes highlighted, lists added or removed roles, and requires a remark. A rejected submission returns to the form with values preserved and every error visible.
- **Market Vehicle (supersedes the Market Truck Owner requirement in §21):** Market vehicles record Truck Number (mandatory) plus optional Truck Owner, Truck Type, Driver and Registration Date. OwnFleet-only technical fields (vehicle type, make, model, manufacture year, chassis, engine, capacity, tyre layout) apply only to own vehicles. The Truck Owner is enforced at the operational transaction: a Bilty paying the vehicle owner requires one, otherwise Pay To Agency must be selected. A market vehicle's driver is independent of OwnFleet driver assignments.
- **Searchable selectors inside dialogs:** Searchable combobox panels must render inside the enclosing modal dialog or sheet so that keyboard input, focus and list scrolling work for nested Quick Add forms (for example, State selection in Station Quick Add).

## 26. Card and Page Header Standard (Permanent)

- Every page, card and record header uses the shared `AppCardHeader` layout, directly or through `PageShell`, `PageHeader`, `FbDetailCard`, `AppIndexListCard` or `AppFormSection`.
- **Left:** the record name or section title, with status and role badges and relevant secondary information. Status badges never sit in the actions area.
- **Right:** authorized actions, right-aligned and wrapping on narrow screens without overlapping the title. Record actions are icon-only `AppIconAction` controls with familiar icons (Back, View, Edit, Documents, Download, Print, Delete), an accessible label, a tooltip and consistent sizing. Destructive actions use destructive styling and a confirmation dialog, with a remark where the domain requires one.
- Only actions the viewer is authorized to use are rendered.

## 27. Freight Rate Type Order (Permanent)

- Selectable freight Rate Types use one authoritative catalog (`FreightRateTypeCatalog` / `freight-rate-type-options.ts`) in this order: **Per Charged Weight**, **Per Actual Weight**, **Fixed**, **Per Unit**.
- New rows default to **Per Charged Weight**. Persisted enum values and legacy `per_kg` / `per_mt` rows remain valid; historical freight amounts and KG/MT storage semantics are unchanged.

## 28. Numeric Input Scroll (Permanent)

- Shared `Input` blurs `type="number"` fields on mouse wheel so scroll does not change the value accidentally.
- Page and modal scrolling continue normally; wheel events are not blocked globally.

## 29. Mobile Number Standard (Permanent)

- Every Indian mobile field (Party/Driver/Transporter contact, Company, Branch, Owner settings, CRM Leads, Platform Billing Profiles, Enquiry customer phone, public lead and Website Enquiry API) accepts exactly **10 digits starting 6–9** when a value is provided. Optional fields remain optional.
- One authoritative backend rule (`App\Rules\IndianMobileNumber`) and one shared frontend input (`MobileNumberInput`): `type="tel"` with a numeric keyboard, digits only, at most 10 characters, never `type="number"`, and stored as text.
- External intake (public forms, Website API) may normalize separators and a `+91`/`91` prefix before validation. Stored values are never silently truncated; invalid values are rejected with an actionable error.
- Does not apply to GSTIN, PAN, bank account, licence, vehicle number, PIN code, landline or international contact fields.

## 30. Confirmation Dialog Standard (Permanent)

- All create, edit and destructive confirmations use the shared `ConfirmationDialog` shell (Rule 49). Its density follows the content: a compact single column for short reviews, and a wide two-column layout with tables for transactional documents.
- **Create:** sectioned label/value review, no remark, actions **Back to edit** and **Confirm**. Totals in financial summaries are emphasized and appear only to users who may view financial values.
- **Edit:** changed fields only, with previous and new values and a text change type (Changed / Added / Removed), plus the mandatory audit remark entered on the form. Highlighting follows Rule 46.
- **Delete / cancel:** lists the consequences and captures a mandatory reason inside the dialog (`MasterAuditRemarkDialog` wraps this variant).
- After a confirmed submit is rejected, the form stays open with values preserved and every error visible.

## 31. Manual Enquiry Route Derivation (Permanent)

- When the Consignor has an active master State and City, the enquiry **From** is derived from it on the server and the From State/City inputs are hidden. The **To** side follows the Consignee in the same way, independently. Submitted values for a derived side are ignored.
- When a party is absent or has no valid master location, that side's State and City are required inputs. Replacing a party on edit recomputes its side; stored enquiry route snapshots are otherwise unchanged. Website / API enquiry intake is unaffected.

## 32. Bilty Truck Selector and Pay To (Permanent)

- Truck options show the truck number as the primary text. Secondary text is **Own vehicle** for own vehicles; for market vehicles it shows only the recorded owner and `Driver: name`. Missing values are omitted, never fabricated.
- A market vehicle without a Truck Owner is paid to an **Agency**. Pay To switches to Agency automatically, the Truck Owner option is unavailable, and a valid Transporter agency is required. An agency is never chosen automatically. Changing the vehicle re-evaluates Pay To and clears an owner payee that no longer applies. The server enforces the same rules, and Lorry Hire inherits the Bilty payee.

## 33. Contextual Documents (Permanent)

- Document types are restricted per record by `DocumentTypeCatalog`: Bilty / Trip / Delivery (POD, Supporting, Shortage/Damage, Invoice Support), Vehicle (RC, Insurance, Fitness, Permit, PUC, Road Tax, Other, with number, issue date and expiry; expiry is required only for expiring types), and Party by active role (PAN, GST, TDS Declaration, Driving Licence, Other).
- Station and Bank/Cash documents are retired: existing files stay viewable and downloadable, while new uploads, replacements and deletions are rejected. `documents:retired-report` lists the retained files. A supporting upload never marks POD received.

## 34. Station Default Transporter and Portable Ordering (Permanent)

- The effective station default transporter is the Branch mapping, then the Company mapping, then none. Mappings never leak across companies or branches.
- Queries use portable SQL (`CASE` ordering rather than `NULLS FIRST/LAST`) so they run on PostgreSQL, MySQL and MariaDB.

## 35. Accounting Workspace (Permanent)

- **Accounting** opens a gateway grouped into Transactions, Masters, Financial Reports, and Compliance and Controls. It lists only implemented screens the viewer is authorized and entitled to open. The Day Book is its own report, filtered by Financial Year, date range and voucher type, with a New Voucher action. Accounting pages use an icon-only Back action instead of horizontal navigation bars.
- Company capability and permission lookups are memoized per HTTP request on top of the shared cache. Invalidation on activation, upgrade, add-on purchase or trial expiry takes effect immediately, and nothing is shared across requests or workers.

## 36. Voucher Payment and Memo / POD (Permanent)

- Transporter payments are recorded only through the Voucher Payment modal, opened from the Good Hires register (single or bulk selection, kept across pages) or from the Lorry Hire page. There are no standalone voucher create or bulk pages. A bulk payment needs the same Payee and Truck. Payment Type, Mode, Date and Remarks are shared, while amounts are entered per Lorry Hire. Payment Type is derived (Final when every row is paid in full, otherwise Advance) and the user can change it. All lines save in one transaction or none do. **Bank / Cash Account is optional** while creating a Voucher in Pending or In Progress status. Mark as Paid requires the applicable Bank Account (Bank mode) or Cash Account (Cash mode), optional transaction reference, and a dedicated payment confirmation; Cash/Bank accounting posts only on Paid realization. Adjust in Advance continues to use Book Balance and never requires an unrelated Bank/Cash Account. Creating a voucher already as Paid requires the account at creation. Active voucher amounts always reduce Lorry Hire outstanding immediately; marking Paid must not deduct again.
- A payment cannot exceed the Lorry Hire's remaining payable after existing and reserved payments. An Adjust in Advance payment also cannot exceed the transporter's available Book Balance: "Adjustment amount cannot exceed the available Book Balance of ₹X." In a bulk payment, the total adjustment is checked against the balance. The transporter is locked and the balance revalidated inside the transaction. The amount is never reduced or split silently, the balance never goes negative, and the posting stays Dr Transporter Payable / Cr Transporter Advance with no Bank or Cash leg. A voucher with the same hire, amount, mode and date needs explicit confirmation.
- Memo / POD is owned exclusively by the Bilty (`broker_deliveries` keyed to `lorry_receipt_id`). Lorry Hire displays and initiates the same workflow but never stores a separate Memo / POD. One memo number (optional memo date, not in the future) covers In Progress or Delivered, not-invoiced Bilties of the same Billing Customer from the Bilty Register, Bilty View, Lorry Hire View, Pending POD/Memo report or bulk assignment. **Assigning Memo / POD always marks each Bilty Delivered** (memo date) and keeps delivery status consistent across the Bilty and its associated Lorry Hire delivery panel. If the Bilty was already delivered, the existing delivery date is preserved and is never overwritten. A Bilty with a memo cannot take another. A memo number belongs to one customer, and once invoiced it cannot take more Bilties. One optional POD document, chosen through the styled upload field (selected filename with Replace and Remove), is shared by all selected Bilties. The dialog is titled **Memo / POD ID Assignment** for one Bilty and **Bulk Memo / POD ID Assignment** for several, and entered values are kept when moving between the form and its confirmation. A Bilty can still be delivered without a memo and take Memo / POD later; it then goes to the without-memo invoice section until a memo is assigned. Pending Memo / POD is a filter on the Good Hires register.
- **Mark as Delivered** (Lorry Hire / Bilty entry points, only while the Bilty can be delivered) asks "Do you have the POD / Memo details available?" with Cancel, **No — Mark as Delivered** (delivered today; the memo can be assigned later) and **Yes — Assign POD / Memo** (assigns Memo / POD and delivers on the Memo Date in one transaction). A POD / Memo is never required for delivery. A Bilty has one live delivery record; the Bilty is locked while delivering, so a repeated or concurrent Mark as Delivered without memo is rejected with "Lorry Receipt is already delivered." Post-delivery adjustments are available as soon as the Bilty is delivered.
- The Memo / POD dialog shows Memo / POD No., Memo Date and POD Document on one row and a Selected Bilties table (Bilty Number, Truck Number, Freight Rate, Bilty Amount, Shortage, Damage) with totals. Shortage and Damage are read-only there (0 when none) and are edited only in Lorry Hire Edit; money columns are hidden and redacted from the payload for No-Freight viewers.

## 37. Lorry Hire Edit and Custom Amount (Permanent)

- Transporter freight on each goods line is always Rate Type × Rate × inherited Bilty quantity (or Fixed amount). Custom Amount is **not** a freight override.
- **Custom Amount** follows legacy Freight Booking behavior: multiple hire-level rows, each with particulars (description) and a signed **Amount (+/−)**. Positive values add payable to the transporter; negative values recover from the transporter. Zero is rejected. Custom Amounts are excluded from the TDS basis; TDS continues to use loading-weight transporter freight (and Fixed lines as entered).
- Custom Amount totals feed **Net Payable**, outstanding, voucher payment limits, Book Balance semantics, profitability and accounting through `LorryHireCalculationService` alongside typed Freight Adjustments.
- Authorized users (`broker.lorry_hire.edit`) edit non-cancelled hires from the register, Lorry Hire page or Bilty using the same form as create. Editable fields: Hire Date, Rate Type, Rate, Custom Amount rows and Remarks. Payee, vehicle and shipment details change only through the Bilty.
- Edits require a mandatory remark and confirmation showing previous and new values (freight lines, Custom Amount rows, TDS and Net Payable), existing payments and revised outstanding. Each edit appends an immutable `LorryHireRevision` and audit entry.
- The hire is locked and revalidated in the transaction. Net Payable may not fall below amounts already paid, adjusted or reserved. TDS is frozen once fully settled or after the company **TDS Locking / Submission Day** (default day 3 of the month after the Bilty date; configurable 1–28 on the Company, Asia/Kolkata business dates, clamped to the month's last day). Changing the company day does not reopen historically locked periods. Vouchers and posted journals are never rewritten; accounting posts freight deltas on `hire_revised` and Custom Amount deltas separately. Cancellation reverses applicable journals.
- Incorrect historical per-line `custom_amount` freight overrides are corrected forward into signed Custom Amount rows (delta from calculated freight), never double-counted as extra payables.

## 38. Transporter Book Balance Management (Permanent)

- Transporter Book Balance covers eligible Party records holding the Transporter / Truck owner role and operates exclusively over the immutable `transporter_book_balance_entries` ledger — direct overwriting of transporter balances is forbidden.
- Authorized users access Book Balance from the Party Master register, the Party Details page, and the Transporter Book Balance directory/statement (`/broker/transporter-balances`), using **Book Balance** and **View Book Balance Statement** actions. Available Book Balance is surfaced prominently on each surface.
- Recording an independent transporter advance must not require an existing Lorry Hire. One shared modal (`BookBalanceDialog`) supports Advance Payment (independent of Lorry Hire), Refund / Recovery, Balance Adjustment (add or deduct with mandatory audit remark), and Opening Balance; no standalone Book Balance creation pages exist.
- The statement renders **Opening Balance**, **Transaction Date**, **Transaction Type**, **Particulars**, **Reference Number**, **Debit**, **Credit**, **Running Balance**, and **Closing Balance** derived strictly from the authoritative ledger.
- Deductions, recoveries, and `Adjust in Advance` voucher payments acquire a row lock on the transporter (`lockTransporter`) inside the database transaction and reject amounts exceeding available Book Balance. Balanced Accounting GL entries (`OperationalAccountingPoster`) are generated automatically only when the Accounting add-on is active; Book Balance workflows remain fully operational without Accounting.

## 39. Driver Master for Broker and Subscription Isolation (Permanent)

- Broker and OwnFleet subscribers reuse the unified Party entity with the `Driver` role (`PartyRoleType::Driver`) — never a duplicate Driver identity table.
- Both Broker and OwnFleet subscribers have access to the dedicated **Driver Master** register (`/drivers`), Add Driver (shared Party creation form with `Driver` role preselected and GST, transporter declaration, and business tax fields hidden for Driver-only records), View, Edit, and Delete (with mandatory audit remarks on edit and delete). Driving Licence number and expiry read from role attributes with a batch fallback to active `Driving Licence` party documents.
- Market Vehicle create/edit, Bilty creation, and applicable Broker workflows expose eligible Drivers and authorized inline Driver Quick Add without requiring OwnFleet.
- Driver Master (shared identity) is strictly separated from OwnFleet **Vehicle Drivers** permanent assignments, replacement history, and driver attendance (`ownfleet.vehicle_drivers` / `ownfleet.driver_attendance`). Broker-only companies cannot view or call OwnFleet assignment or attendance endpoints.

## 40. Blank Payment Amount Defaults (Permanent)

- Every new transporter payment entry surface opens with a blank payment amount (`''`) — never prefilled with outstanding payable, balance due, Book Balance, total freight, `0`, or any suggested figure. This applies to the single Voucher Payment modal, each selected row in the bulk Voucher Payment modal (where totals sum only explicitly entered valid positive amounts), Create Lorry Hire & Record Voucher (`?pay=1`), the Transporter Book Balance modal, and Linked Bilty Group payment. Closing and reopening a new payment modal resets amounts to blank.
- Client and server validation enforce that a positive payment amount is explicitly entered for every processed row (empty is never treated as zero), cannot exceed eligible Lorry Hire remaining payable, and for `Adjust in Advance` (including bulk aggregate) cannot exceed available Book Balance. Validation failures keep form inputs intact and show clear per-row and summary errors. Existing voucher edit screens continue displaying their persisted amounts.

## 41. Delivery-Dependent Lorry Hire Adjustments (Permanent)

- The six fixed transporter adjustments (Detention, Deviation, Misc. Expense, Unloading Weight, Shortage, Damage) are editable **only after** the linked Bilty is operationally delivered (LR status Delivered or Broker delivery Delivered). Undelivered hires hide the section, omit `fixed_adjustments` from submit payloads, and reject server-side mutation.
- Custom Amount rows remain available on edit per Rule 37 and are not gated by delivery. At most one active value per fixed adjustment type per hire; edits replace the prior value with audit history.

## 42. Pay To Confirmation and Branch Entry (Permanent)

- Market Bilty **Pay To** requires immediate compact confirmation when Owner or Agency is selected; cancellation resets Pay To and Payee Party to null without re-applying the agency default until the truck or Pay To changes again. Final Bilty save is blocked until the current Payee is confirmed.
- Branch workspace entry requires compact confirmation before `WorkspaceSession` activation (select-branch and equivalent entry surfaces). Cancellation leaves the current workspace unchanged. Branch exit continues through the explicit leave-branch action (sidebar); it clears operational session without logging the user out of TruckBill.

## 43. Context Confirmations, Toasts and Vehicle Numbers (Permanent)

- Confirmations use shared dialog primitives with explicit sizes (`compact`, `standard`, `large`, `extraWide`) and optional section tones (business, route, financial, success, destructive). Bulk Memo / POD and voucher payments use extra-wide layouts; Payee and branch entry use compact layouts.
- Success and failure feedback uses the shared Sonner toaster (`useFlashToast` + `flash.success` / `flash.error` / `flash.toast`); inline field validation is never replaced by per-field toasts.
- Vehicle registration numbers normalize to uppercase without separators and validate through `IndianVehicleRegistration` / `IndianVehicleRegistrationRule` on every create and update path (Vehicle Master, quick add, HTTP validation). Supported patterns include standard state series and Bharat `##BH####AA` series.
- Lorry Hire create/edit shows the linked Bilty's Consignor and Consignee (read-only) and one Hire Charges table per goods row: Goods, Weight, read-only Customer Rate and Customer Freight from the Bilty, then the editable Transporter Rate Type and Rate and the calculated Transporter Freight. Below it, four cards sit in one row on laptop and desktop: TR Rate, TDS (percentage and amount, amber), Balance (green when positive) and Profit / Loss (green or red). Profit / Loss is customer freight minus the transporter liability **before** TDS withholding (freight ± Custom Amounts and adjustments); TDS is never profit. Customer freight columns and Profit / Loss appear only when the viewer may see freight amounts (No-Freight View).

## 44. Broker operational presentation and voucher balances (Permanent)

- Bilty goods summary badges use the four-column flex row at desktop widths (Weight, Units, Freight, Total). Good Hires register balance column shows **Balance Due** (`remaining_payable`), which equals Net Payable minus Total Active Voucher Amount.
- Pay To confirmation integrates a non-blocking TDS declaration warning with **Update declaration** (Party edit) and **Confirm Payee**; Payee Type on Lorry Hire is read from the persisted Bilty `intended_payee_type`.
- The Pay To confirmation shows the payee profile from the Party Master and the TDS preview endpoint, grouped as General (Party Name, Short Name, Payee Type, Contact Person, Contact Number, City and State, Truck Number), Tax (PAN, PAN Status, Declaration Received, Goods Vehicle Count, Applicable TDS Rate), Bank (bank name, holder, masked account number, IFSC and other payment details) and Financial (Available Book Balance). Empty values and sections are hidden. Bank details need freight visibility (No-Freight View hides them), and Book Balance needs the Book Balance capability and view permission. **Declaration Not Submitted** appears as a non-blocking warning only when Pay To is Owner.
- Voucher balances: `LorryHireCalculationService::summarize()` is the sole authority. **Balance Due** = Net Payable − **Total Active Voucher Amount** (Pending, In Progress and Paid). Active vouchers reduce balance on creation; changing only voucher status must not change Balance Due or **remaining_payable**. Paid, in-progress and pending status breakdowns exist for voucher history only. Operational summaries show Transporter Freight, TDS, Net Payable, Total Voucher Amount, Balance Due and Negative Adjusted Amount — not separate reserved or available balances. Voucher edit amount changes balance by the difference; delete or cancel restores the amount. Cash/Bank accounting postings still follow payment realization (Pending is not a completed bank transaction). Status transitions use idempotent same-state no-ops; voucher show/history refresh via Inertia POST without full page reload.
- Memo ID may be corrected after delivery with mandatory audit remark (`BrokerDeliveryService::correctMemoNumber`) without reversing delivery. Freight adjustment entry drafts clear only after successful save.
- Weight, quantity, rate, percentage and money presentation follow Rule 45. Date cells use `text-nowrap` via `DisplayDate`.

## 45. Display Number Formatting (Permanent)

- Every screen, dashboard, register, form, view, confirmation and payment dialog, financial summary, report, printed document and server-generated message formats numbers through the shared formatters: `resources/js/lib/display-format.ts` (frontend) and `App\Support\Formatting\DisplayNumberFormatter` (server). Ad-hoc `toFixed`, `toLocaleString`, raw decimal strings and local formatter copies are not allowed for display.
- **Amount:** Indian grouping with exactly 2 decimals (₹1,58,400.00), including whole amounts and server messages.
- **Rate:** exactly 2 decimals (₹2,640.00).
- **Percentage:** up to 2 decimals with trailing zeros removed (1%, 2.5%, 2.75%).
- **Weight and Weight per Unit:** in MT, up to 3 decimals with trailing zeros removed (60 MT, 25.125 MT). KG storage is converted for display only (60000 KG shows as 60 MT).
- **Units / Quantity:** whole numbers without decimals; fractional quantities show up to 3 decimals.
- This is presentation only. Database precision, stored values and calculations are unchanged, and values are never rounded to their display precision before a calculation.

## 46. Confirmation Highlighting Standard (Permanent)

- Every confirmation (Party Master, Pay To, Vehicle Master, Bilty, Linked Bilty, Lorry Hire, Voucher and Combined Payment, Memo / POD, Invoice, Customer Receipts, OwnFleet, Partload, Accounting, Subscription and platform billing) is rendered by the shared `ConfirmationDialog` shell (Rule 49). Highlighting comes from one rule set in `resources/js/components/form-confirmation/highlight.ts`, keyed on the field label and value; screens do not add their own colour styling. An explicit `tone` or `bold` on a field overrides the shared rule.
- Treatments: TDS amber and bold; GST, IGST, CGST and SGST blue and bold; Declaration Not Submitted amber warning; Inactive PAN red; Active PAN green; Customer Freight blue and bold; Transporter Freight bold; Total Amount prominent; Net Payable green, bold and prominent; Book Balance green and bold; Outstanding amber and bold; deductions and recoveries red; Profit green; Loss red; Cancelled status red.
- Values are grouped into sections with subtle semantic backgrounds. Totals (Total Amount, Grand Total, Net Payable and equivalents) appear in a prominent totals band. Colour is never the only signal: every highlighted value keeps its text and label. Number formatting follows Rule 45.
- **Edit confirmations:** every modified field is highlighted with its previous value (struck through) and revised value. Changed money amounts and tax percentages are highlighted, and numeric changes carry an **Increased** or **Decreased** badge. The mandatory **Edit Remark** is shown.
- Highlighting never reveals data. Values hidden by financial visibility rules, including No-Freight View, stay hidden.

## 47. Optional No. of Units (Permanent)

- In Bilty and Linked Bilty goods, **No. of Units** is optional: no required indicator, blank initial value, and blank is accepted. When entered it must be a positive whole number. **Weight per Unit** is optional.
- **Exception:** when the Rate Type is **Per Unit**, No. of Units is mandatory. The frontend shows the required indicator and blocks submit, and the server rejects the save ("Enter the No. of Units — it is required when the Rate Type is Per Unit.") in both the HTTP validation and `LorryReceiptService`.
- Actual Weight = No. of Units × Weight per Unit only when both are entered. Otherwise Actual and Charged Weight are entered independently and are never overwritten by a derivation.
- Quantities already stored on historical Bilties are preserved unchanged.

## 48. Authoritative Operational Reconstruction Principles (Permanent)

- **Vehicle-first Bilty (`§5–§11`):** `/lorry-receipts/create` renders only Truck selection, Quick Add Vehicle, and navigation controls before a valid Truck is chosen. Selecting a Market Vehicle reveals the Broker Bilty; selecting an Own Vehicle reveals the OwnFleet Bilty with embedded Trip planning and Driver assignment. Server validation derives `workflow_context` authoritatively from Vehicle Master ownership and never trusts client workflow flags.
- **Unified FTL without separate Trip creation (`§12–§13`):** Broker and OwnFleet share the unified FTL Bilty Register (`/lorry-receipts`). Standalone Trip Create / Start Trip / Active Trips workflows are permanently removed; OwnFleet Bilty creation atomically creates the internal Trip, and operators continue through **Manage Expenses** and **Bilty Edit / View / Print**. Historical `/trips` and `/lorry-receipts/{lr}/create-trip` endpoints redirect only.
- **Separate Truck Owner and Transporter roles (`§3`):** Truck Owner (`truck_owner`) and Transporter (`transporter`) remain distinct Party roles sharing identical TDS, Bank Details, Declaration, and Book Balance capabilities while enforcing Truck Master (Truck Owner only), Pay To Owner (inherited Truck Owner), and Pay To Agency (Transporter only).
- **Independent Partload (`§20`):** Partload is strictly excluded from unified FTL Bilty entry/registers and operates its own dedicated workflow (`/partload/bilties`, Pending Loading, Challan, Main Challan, In Transit, Inward, Pending Delivery, Delivery Receipt, Invoices, Reports) sharing only Masters, Permissions, Subscriptions, and Accounting.
- **Unified FTL customer invoice (`§10–§11`):** Broker and OwnFleet Bilties are invoiced on one screen (`/invoices/ftl/create`). Only the Customer selector (Customer-role Parties in branch scope) shows until a customer is chosen; then that customer's Delivered Broker and OwnFleet Bilties not on an active invoice load, grouped by Memo / POD with **NO POD** last (POD / Memo is optional), with Bilty, group and all selection. Invoice Details (Invoice Date defaults to today; Invoice Number is auto-generated and may be edited to a unique manual number) and the server-calculated summary appear after a selection. Creation revalidates and locks the Bilties, recalculates, marks them Invoiced and posts accounting idempotently in one transaction. Edit keeps the number and customer, is limited to invoices without payments or customer TDS, and requires an audited Edit Remark. Partload invoicing stays independent. Round Off stays 0.00 with no rounding (PO-FTL-ROUNDOFF Accepted, 1 December 2026). OwnFleet particulars mode, invoice-level custom charges and invoice TDS (rate from customer PAN; basis = base freight excluding GST/invoice charges) are on the unified create/edit screen (PO-FTL-OWNFLEET-EXTRAS Accepted, 1 December 2026; same semantics as Rules §10 trip invoices).
- **Immediate active Voucher deduction (`§2, §17`):** Every active Voucher (`Pending`, `In Progress`, `Paid`) immediately reduces operational Lorry Hire Balance Due (`remaining_payable` / `outstanding_amount`). Actual Cash/Bank/Adjust-in-Advance GL postings still trigger only on actual realization (`Paid`).
- **Global numeric precision (`§10`):** Editable inputs as well as read-only displays enforce Amount max 2 decimals, Rate max 2 decimals, Percentage max 2 decimals, Weight and Weight per Unit max 3 decimals, and Units as integers (no raw 4-decimal rate strings on editable inputs), while preserving database storage and calculation accuracy.
- **Planning budgets vs Accounting (`§21`):** OwnFleet planning budgets (`diesel_budget`, `planned_diesel_litres`, `planned_driver_advance`) never post GL accounting expenses; only actual realized Expenses, Advances, Invoices, Payments, Book Balances, and Partload settlements post atomically and idempotently when Accounting is subscribed.

## 49. Global Confirmation Dialog Standard (Permanent)

Extends Rule 43 (sizes and toasts) and Rule 46 (highlighting); Rule 45 governs number formatting. Every confirmation uses the shared shell `ConfirmationDialog` (`resources/js/components/form-confirmation/confirmation-dialog.tsx`) and its primitives with an operation-specific layout; the legacy `FormConfirmationDialog` adapter has been removed (`docs/implementation/CONFIRMATION_DIALOG_INVENTORY.md`).

- **Size and fit:** sizes are `compact`, `medium`, `large`, `xl` and `fullscreen`. Standard confirmations show their full content without scrolling at 1280×800, 1366×768, 1440×900 and 1920×1080, using compact multi-column layouts. Critical information is never truncated, collapsed or set in tiny type. Very large sets (bulk Memo / POD, combined payments) use `fullscreen` with in-dialog pagination.
- **Tone, colour and action label:** Create blue — **Confirm & Create**; Edit amber — **Confirm & Update**; Payment green — **Confirm Payment**; Delivery green — **Confirm Delivery**; Invoice blue; Delete red — **Confirm Delete**; Cancel red — **Confirm Cancellation**; Status change context-specific; Financial adjustment amber. The dismiss action is **Back to Edit** (Delete, Cancel and Status use **Go Back**, which receives initial focus for destructive tones).
- **Financial highlighting (Rule 46):** Customer Freight and GST blue bold; Transporter Freight and Rate bold; TDS and Outstanding amber bold; Total prominent; Net Payable, Payment and positive Book Balance green bold; deductions, Loss, negative balances and Inactive PAN red; Profit and Active PAN green; Declaration Not Submitted amber warning. Totals appear as summary cards.
- **Edit confirmations:** a Field | Previous | Revised comparison lists only changed fields, highlights them, marks added and removed rows, shows the financial difference, and shows the mandatory Edit Remark where the form has one. Immutable fields are not listed as changes.
- **Delete and Cancel:** identify the record, state consequences and financial impact, require a remark, and use the red action. **Status change:** show current and new status, effective date and consequences.
- **Formatting:** amounts, rates and percentages at most 2 decimals; weights at most 3 decimals in MT; integer units; Indian currency; dates DD-MM-YYYY. Raw IDs, enum values and 4-decimal rates never appear.
- **Interaction:** Back to Edit preserves every entered value; duplicate submits are blocked and the confirm action shows a loading state; the dialog cannot be dismissed while processing; server errors stay visible inside the dialog; the dialog closes only after success or an explicit dismiss; success uses the shared toast. Form dropdowns never render above a confirmation: open `SearchableCombobox` panels close when a dialog mounts, and the confirmation stays on the dialog layer so popovers inside it remain usable.
- **Security:** confirmations never widen access. No-Freight View users receive no freight values in confirmation payloads, hidden elements or summary cards; no cross-company data or unauthorized bank details are shown. Payee compliance (TDS, PAN, declaration) shows only data already returned by the authorized preview endpoint.

## 50. Quick Add Form Standard (Permanent)

Layout only: Quick Add forms keep their existing business fields, validation, authorization and confirmations. Design.md §3 "Quick Add Form Standard" defines the shared components and widths.

- **One foundation:** every Quick Add sheet uses the shared `QuickAddSheet` shell with a compact header, a scrollable field area and an always-visible footer containing **Cancel** and one operation-specific action: **Create Account**, **Create Station**, **Create {Catalogue item}**, **Create Tyre Layout**, **Create State**, **Create City** or **Create Ledger**. Party, Driver and Truck keep their sectioned review, so their action is **Review & Create**.
- **Fields:** labels above inputs; a red asterisk on mandatory fields; errors directly under the field; related fields grouped; short fields share a row and long fields (address, remarks, previews) span the full width.
- **Bank / Cash Account:** one Account Information section: Account Type | Account Name, Bank Name | Account Holder, Account Number | IFSC. The bank fields appear only for Bank; conditional validation and account-number masking are unchanged.
- **Truck:** Market vehicles use one two-column grid (Truck Number, Truck Type, Truck Owner, Driver, Registration Date); Truck Number is the only mandatory Market field. Own vehicles use the sections Vehicle Information, Driver Assignment, Registration Details, Vehicle Specifications and Tyre Layout. The Truck Owner role filter and the nested Quick Adds are unchanged.
- **Party:** sections General Information, Contact Information, Address, Tax and Compliance, role details and Bank Details. The originating selector assigns the role and the sheet shows it read-only. Truck Owner and Transporter show PAN, PAN Status, Declaration, vehicle count and the live TDS preview.
- **Driver:** sections Personal Information, Contact Information, Driving Licence, Address and Bank Details. Broker context assigns Temporary and hides Driver Type; OwnFleet context offers both types.
- **Station:** Station Name full width, then State and City side by side; no Station Code.
- **Nested behaviour:** the originating dropdown closes before the sheet opens; the sheet layers above the parent page, dialog or sheet; parent values are preserved and the parent form is never submitted; the created record is selected in the originating field and focus returns to that field.
- **Confirmations:** a Quick Add keeps its existing confirmation until it is migrated to the Rule 49 foundation. Returning from the confirmation preserves every entered value, and the sheet closes only after creation succeeds.
