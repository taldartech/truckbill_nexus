# Partload Bilty Workflow Verification Report

**Date:** 2026-12-14  
**Scope:** Index / View / Create / Edit against approved Partload Bilty specification  
**Verdict:** **Partial — not complete.** Core create structure, KG weights, TBB→Consignor, cartage/GST 0%, and delete guards align; residual searchable-select and full E2E/Playwright gaps remain.

## Field-by-field compliance (Create / Edit)

| Spec area                                                                        | Status   | Notes                                                             |
| -------------------------------------------------------------------------------- | -------- | ----------------------------------------------------------------- |
| §1 Bilty Details (Number, Date, Payment, Stations, Consignor, Consignee)         | Verified | Single section; no Billing Customer field                         |
| Payment Paid / To Pay / TBB only                                                 | Verified | FOC removed from create options; enum retained for historical FOC |
| No Consignor Customer-role requirement                                           | Verified | Backend + UI                                                      |
| §2 Goods Name, Packing, No. of Pkg, Act/Chg KG, Frt Type/Rate, Goods Frt         | Verified | Labels + Fixed / Charged Weight / Actual Weight / Package         |
| Weight freight rate × KG                                                         | Verified | `weight_kg` semantics; ADV-WEIGHT-KG                              |
| §3 Charges sequence + Cartage Cash/Due + Account                                 | Verified | Account only when Due                                             |
| GST Liability By hidden at 0%                                                    | Verified |                                                                   |
| §4 Additional: Marka, Delivery At, Weight Actual KG, Declared Value, Invoice No. | Verified | Weight Actual readonly sum                                        |
| §5 E-Way Bills multi add/remove                                                  | Verified | Own section                                                       |
| Confirmation without Billing Customer label                                      | Verified | Invoice Party only for TBB                                        |
| Index searchable consignor/consignee                                             | Verified |                                                                   |
| View mirrors goods Frt Type + additional fields                                  | Verified |                                                                   |
| Print Act / Chg Wt (KG)                                                          | Verified | partload-bilty + bilingual blades                                 |

## Remaining discrepancies

| Item                                                                           | Severity               | Notes                                                                    |
| ------------------------------------------------------------------------------ | ---------------------- | ------------------------------------------------------------------------ |
| Payment / Frt Type / Cartage / Advance / GST liability still native `<select>` | Major                  | Spec asks Search & Select for all applicable selects                     |
| Index Payment / Status filters native                                          | Minor                  |                                                                          |
| Extra Description column on goods rows                                         | Minor                  | Useful; not in strict column list                                        |
| Full Playwright E2E suite                                                      | Blocker for “complete” | Project has no Playwright plugin; browser MCP spot-checks only           |
| Formal screenshot package of all four pages                                    | Pending                | Create verified live; Index/View/Edit screenshots not packaged this pass |
| FOC historical edit path                                                       | Accepted               | Backend + Pest retain FOC rules; not offered on new create               |

## Corrections implemented (this batch)

- Merged Booking + Parties → **Bilty Details**; renumbered Goods / Charges / Additional / E-Way
- Removed unsaved Paid “Received in” UI; FOC off create payment options
- Partload Frt. Type labels; goods field labels per spec; Weight Actual (KG)
- Confirm/View: drop Billing Customer except TBB Invoice Party (Consignor)
- Index: SearchablePartySelect for consignor/consignee; `parties_options` URL
- Print: Act / Chg Wt (KG) on standard + bilingual Partload bilty templates

## Tests

- Pest: `PartloadBiltyCartageGstAndInvoiceRulesTest`, `PartloadBiltyBillingCustomerDefaultsTest`, `PartloadWeightKgParityTest`, `PartloadFocFreightTest` — **23 passed**
- `npm run types:check` — passed
- Browser (owner.alpha, Mumbai HO): Create shows sections 1–5, Payment Paid/ToPay/TBB only, Goods Name / Frt. Type / Weight Actual (KG)

## Modified files (primary)

- `resources/js/pages/partload/bilties/partload-bilty-form.tsx`
- `resources/js/pages/partload/bilties/show.tsx`
- `resources/js/pages/partload/bilties/index.tsx`
- `resources/js/components/partload/partload-bilty-confirmation-dialog.tsx`
- `app/Http/Controllers/Branch/PartloadBiltyController.php`
- `resources/views/print/template/partload-bilty.blade.php`
- `resources/views/print/template/partload-bilingual.blade.php`
- `docs/PARTLOAD_LEGACY_PARITY_MATRIX.md`
- This report

## Database

No new migrations in this bilty-structure batch (KG semantics migration already applied earlier).

## Do not declare complete while

Searchable selects for remaining enums, packaged Index/View/Edit/Print screenshots, and full scenario E2E remain open.
