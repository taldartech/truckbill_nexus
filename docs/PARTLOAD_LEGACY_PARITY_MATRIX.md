# Partload Legacy Parity Matrix

**Directive:** Complete Partload (Parchun/PTL) legacy replication.  
**Legacy source of truth (read-only):** `legacy/truckbill_partload` (mirror: `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`)  
**Started:** 2026-12-14  
**Status legend:** Pending | Partial | Verified | Blocked | Approved deviation

## Discovery totals (measured)

| Metric | Count | Evidence |
| --- | ---: | --- |
| Legacy expanded routes | **250** | `legacy/truckbill_partload/routes/web.php` |
| Legacy Vue pages | **106** / **147** files under Pages | `resources/js/Pages/**/*.vue` |
| Legacy significant JS assets | **26** | `public/js` + `resources/js` utils/composables |
| Legacy print blades | **6** (+ bilty-copy partial) | `resources/views/prints` |
| Legacy controllers | **47** | `app/Http/Controllers` |
| Nexus `branch.partload.*` routes | **50** | `routes/web.php` |
| Nexus Partload pages | **34** | `resources/js/pages/partload/**` |

Cross-refs: `docs/implementation/PARTLOAD_AUTHORITATIVE_SCREEN_MAPPING.md`, `PARTLOAD_WORKFLOW_MISALIGNMENT_REGISTER.md`, `PARTLOAD_MODULE_RECONSTRUCTION_REGISTER.md`, `PARTLOAD_PRINT_FORMAT_MAPPING.md`.

## Approved deviations (do not reverse)

| ID | Topic | Status |
| --- | --- | --- |
| ADV-01 | Main Challan To Account / Total Balance removed (PL-WF-017) | Verified |
| ADV-02 | Unified TBB customer invoice (`broker_invoices` / FTL) — no `partload_invoices` | Verified |
| ADV-03 | Partload Billing Customer field removed; payer derived from pay mode | Verified |
| ADV-04 | Consignor need not have Customer role for bilty or TBB invoice | Verified (2026-12-14) |
| ADV-05 | Paid / To Pay not invoice-eligible; TBB → Consignor | Verified |
| ADV-06 | Pending Loading / In Transit / Pending Delivery are secondary pools | Verified |
| ADV-07 | Agents/Groups as dedicated masters omitted — Party Master / catalogues | Approved |
| ADV-08 | Challan To Account retained (settlement party) | Verified |
| ADV-WEIGHT-KG | Partload weights always KG (legacy Actual Wt(Kg)); Broker/OwnFleet keep MT UI | Verified (2026-12-14) |

## Functionality tracking (individual items)

| Module | Legacy Screen | Legacy Source | Functionality | Rebuilt Source | UI | Script | Logic | Tests | Browser | Status | Remarks |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Ops | Bilty Create | `Bilties/Create.vue` | Approved: Details→Goods→Charges→Additional→E-Way; Paid/ToPay/TBB; KG | `partload/bilties/partload-bilty-form.tsx` | Partial | Partial | Verified | Pest cartage/billing/KG (23) | Verified owner create 2026-12-14 (sections + Frt types + Weight Actual) | Partial | FOC off create; Billing Customer gone; searchable enums residual — see `PARTLOAD_BILTY_WORKFLOW_VERIFICATION.md` |
| Ops | Weights (all screens) | Actual/Charged Wt(Kg); rate × KG | All weights KG in UI/storage/calc/print/report | Partload pages + prints + reports + migration + Partload invoice `weightDisplay=kg` | Verified | Verified | Verified | Pest `PartloadWeightKgParityTest` | Verified (owner bilty create + pending-loading 2026-12-14) | Verified | ADV-WEIGHT-KG; Broker/OwnFleet remain MT UI |
| Ops | Bilty Create | `usePartyChargeDefaults.js` | Auto charges from consignor; % of freight refresh | `party-charge-defaults.ts` + bilty form | Verified | Verified | Verified | — (FE util) | — | Verified | Fixed + percentage; consignor-only; freight refresh |
| Ops | Bilty status | `In Transit` string | Label In Transit for in-progress | `LrStatus::partloadLabel()` + bilty index map | Verified | Verified | Verified | Pest list | — | Verified | PL-WF-022 largely closed in list/detail |
| Ops | Loading Report | `LoadingReports/Create.vue` | Print-only; Add For/ALL; unified GR select; KG; no persistence | `loading-reports/create.tsx` + print | Partial | Partial | Verified | Pest filter `loading report` (10) | Pending formal screenshots | Partial | Pool no longer frozen by deep-link stations; marka autofill; see `PARTLOAD_LOADING_REPORT_VERIFICATION.md` |
| Ops | Challan Create | `Challans/Create.vue` | Route/Vehicle; loading lines; charges; To Account; **Delivery At** | `challans/challan-form.tsx` | Partial | Partial | Verified | Pest `PartloadChallanDeliveryAtTest` | Verified (owner.alpha 2026-12-14; operator create 403) | Partial | **PL-WF-015** Delivery At SearchablePartySelect on create; evidence PNG in agent store |
| Ops | Challan save | `ChallanController` | Bilty → In Transit on save | `PartloadChallanService` | Verified | Verified | Verified | Pest | — | Verified | PL-WF-003 |
| Ops | Main Challan | `MainChallans/Create.vue` | Linked challans; no To Account/Balance | `main-challans/main-challan-form.tsx` | Partial | Partial | Verified | Pest | — | Partial | ADV-01 |
| Tx | Inward | `InwardRegisters/Create.vue` | Manual + challan GR; mandatory GR fields | `inwards/create.tsx` | Partial | Partial | Verified | Pest inward GR assert | — | Partial | GR mandatory fields aligned (Agent via Party Master) |
| Tx | Delivery Receipt | `DeliveryReceipts/Create.vue` | GR from inward; To Pay collection | `delivery-receipts/create.tsx` | Partial | Partial | Verified | Pest DR | — | Partial | |
| Tx | Invoice | `Invoices/Create.vue` | TBB by consignor | `/invoices/ftl/create` | Verified | Verified | Verified | Pest FTL/Partload | Browser | Verified | ADV-02/04/05 |
| Reports | Bilty/Challan register | `ReportController` + `Reports/*.vue` | Ops registers | `partload/reports` + `PartloadOperationalReportService` | Partial | Partial | Partial | Pest `PartloadOperationalReportTest` (3) | — | Partial | Truck freight/advance/balance; bilty Truck No.; default range = calendar month; customer billing Nexus-only |
| Print | 6 formats | `prints/*.blade.php` | Bilty/Challan/MC/LR/DR/Invoice | print templates + Inertia print | Partial | N/A | Partial | DocumentPrint tests; Challan Delivery At on print Inertia payload (`PartloadChallanDeliveryAtTest`) | PNG evidence | Partial | Visual PO sign-off Pending |
| Masters | Agents | `Agents/*` | Agent searchable on Delivery At | Party Master (Transporter/Customer/Consignee/Vendor) | Partial | Partial | Partial | — | — | Approved deviation | ADV-07 |
| Masters | Groups | `Groups/*` | Goods groups | Not in Nexus | — | — | — | — | — | Approved deviation | ADV-07 |
| WF | Multi CTA | Sidebar menus | Multiple next steps | `nextOperations` on bilty show | Verified | Verified | Verified | Pest `PartloadBiltyNextOperationsTest` | — | Verified | PL-WF-013 Corrected |
| WF | MC child status | `MainChallanController` | Child In Progress on MC link | Created until MC dispatch | — | — | Deferred | — | — | Blocked | PL-WF-004 needs PO |

## Open / in-progress blockers

1. **PL-WF-015** — Delivery At Corrected; browser create Verified as owner; operator create remains 403 (permission).
2. **PL-WF-004** — Main Challan child status timing Deferred (PO).
3. Ops ledger report shells → Accounting redirects (legacy already redirects).
4. Full browser side-by-side of every legacy Vue page vs Nexus — **not complete**.
5. Global searchable-select residual (~150 master/filter natives) — separate audit.
6. Bilty charge-default % refresh / remaining Partial UI rows.

## This batch work log (2026-12-14)

| Change | Files | Status |
| --- | --- | --- |
| Parity matrix created | `docs/PARTLOAD_LEGACY_PARITY_MATRIX.md` | Done |
| Challan `delivery_at_party_id` | migration, model, service, controller, form, show, print, print attachment | Implemented; Pest pass; browser Pending |
| Prior bilty Customer-role fix | LorryReceiptService, FtlInvoiceService, PartyOptionQuery | Verified (Pest 40) |
| PL-WF-013 multi next-step CTAs | `PartloadPrimaryOperationResolver`, bilty show, `PartloadBiltyNextOperationsTest` | Corrected |
| Loading Report Add For / station groups | `loading-reports/create.tsx`, challan ALL label | Partial→improved |
| PL-WF-013 nextOperations | resolver + bilty show + Pest | Corrected |
| Party charge % defaults | `party-charge-defaults.ts` + bilty form | Verified |
| Ops reports truck hire columns + month default | `PartloadOperationalReportService` + controller + Pest | Improved |
| Document print Delivery At notes | `DocumentPrintDataProvider` | Fixed |
| Partload weights → KG | UI + prints + reports + `weight_kg` semantics migration | Verified |
| Residual MT on Partload dialogs + FTL invoice when `entryCopy=partload` | confirmation dialogs + `ftl-*` weightDisplay=`kg` | Verified |
| Bilty workflow reconstruction (approved spec) | Form sections/labels/FOC/print/index filters/view | Partial — enums SearchableSelect + full E2E Pending |

## Migration readiness verdict

**Not migration-ready.** Core ops vertical exists and many workflows were reconstructed earlier, but the matrix still has Partial/Pending rows, Delivery At verification incomplete, report/print visual PO sign-off incomplete, and full screen-by-screen browser certification incomplete.

Do **not** declare Partload complete while open matrix rows remain.
