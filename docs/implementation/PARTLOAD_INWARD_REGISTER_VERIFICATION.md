# Partload Inward Register — Workflow Verification

**Date:** 2026-12-14  
**Scope:** External transporter GR capture (legacy Inward Register parity)  
**Status:** Partial — core workflow reconstructed; formal screenshot packaging / Playwright suite Pending

## Requirements vs implementation

| Requirement                                                         | Result | Evidence                                                                             |
| ------------------------------------------------------------------- | ------ | ------------------------------------------------------------------------------------ |
| No internal Partload Bilty required for Inward GR                   | Met    | `partload_inward_lines.lorry_receipt_id` nullable; `createExternal` never creates LR |
| External challan no/date (no TruckBill challan FK)                  | Met    | Header `challan_number` / `challan_date`; `partload_challan_id` null                 |
| Field sequence: Inward Details → Add Entry → Entries → Summary      | Met    | `partload-inward-register-form.tsx` sections 1–3                                     |
| Basis Paid / To Pay only (no TBB)                                   | Met    | Controller + service validation                                                      |
| Auto Delivery / Forward by station ID (line To vs register To)      | Met    | `resolveDisposition($lineTo, $inwardTo)`                                             |
| Totals: packages; delivery freight; crossing freight (HDC excluded) | Met    | `applyRegisterTotals`; Pest example 25 / ₹800 / ₹1,900                               |
| Weights in KG                                                       | Met    | `weight_kg` only                                                                     |
| Searchable selects (stations, truck, parties, goods, agent, basis)  | Met    | Form uses Searchable* components                                                     |
| Confirm before save                                                 | Met    | `PartloadInwardConfirmationDialog`                                                   |
| Edit with audit remark; lock processed lines                        | Met    | `edit_remark` required; challaned/DR lines locked                                    |
| Delete with remark; block when processed                            | Met    | `destroy` + index confirm                                                            |
| Delivery GRs → Delivery Receipt                                     | Met    | `PartloadDeliveryReceiptService` external GR sources                                 |
| Forward GRs → Challan                                               | Met    | `partload_inward_line_ids` on challan create/update                                  |
| Loading Report may include Forward GRs without status change        | Met    | Loading report pool; print-only                                                      |
| Agent required (Party Transporter)                                  | Met    | UI + service                                                                         |

## Legacy vs rebuilt

| Legacy                                         | Nexus                                                                            |
| ---------------------------------------------- | -------------------------------------------------------------------------------- |
| Free-text `gr_no` on `inward_register_details` | `gr_number` on `partload_inward_lines`                                           |
| Disposition vs **branch station**              | Disposition vs **Inward To Station** (approved override)                         |
| Basis includes TBB/FOC                         | Paid / To Pay only (approved)                                                    |
| Agent master                                   | Party role Transporter                                                           |
| Challan via `inward_register_detail_id`        | `partload_challan_lines.partload_inward_line_id`                                 |
| Electronic receive of own challan as primary   | External Add Entry is primary UI; `createFromChallan` retained for compatibility |

## Automated tests

```
php artisan test --compact --filter='external|InwardReconstruction|ChallanService'
```

Focused suites cover external multi-line create, disposition/totals, TBB rejection, delete guard, create Inertia props, challan attach/cancel for external forward GR, and delivery receipt reconstruction.

## Browser verification

- Create page: Inward Details + Add Entry + Entries table + Summary (packages / delivery / crossing freight).
- Formal before/after screenshot packaging and Playwright journey: **Pending**.

## Remaining gaps

1. Formal screenshot / Playwright packaging for Index → Create → Edit → Delete.
2. Electronic receive-from–own-Challan is no longer the default create UI (retained via API when `partload_challan_id` posted).
3. Accounting journal for crossing (`inward.agent_crossing`) remains under ADR-010 Pending — freight totals stored; no duplicate posting invented.
4. Do **not** mark Inward Register complete / migration-ready while gaps remain.

## Commit hashes

| Commit     | Message                                                                   |
| ---------- | ------------------------------------------------------------------------- |
| `2a78eec5` | feat(partload): support external inward GR lines without bilty FK         |
| `588c23dd` | feat(partload): implement external inward GR create, update and delete    |
| `51dbae37` | feat(partload): reconstruct inward register form with legacy Add Entry UI |
| `bb912d5a` | feat(partload): wire inward register HTTP to external GR workflow         |
| `4eb077bd` | feat(partload): integrate external inward GRs with challan and delivery   |
| `ae5a83f1` | test(partload): verify inward register external GR workflow               |
| `9c7624ae` | docs(partload): update inward register legacy parity evidence             |
| `c6cf53b9` | docs(partload): record inward register verification commit SHAs           |
| `86fc146c` | style(partload): format inward register UI after reconstruction           |

Local only — no push.
