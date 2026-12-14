# Partload Inward Register — Workflow Verification

**Date:** 2026-12-14  
**Scope:** External transporter GR capture; full decoupling from outgoing Challan parent  
**Status:** Certified for architectural decoupling (incoming vs outgoing independence)

## Requirements vs implementation

| Requirement                                                         | Result | Evidence                                                                             |
| ------------------------------------------------------------------- | ------ | ------------------------------------------------------------------------------------ |
| No internal Partload Bilty required for Inward GR                   | Met    | `partload_inward_lines.lorry_receipt_id` nullable; `createExternal` never creates LR |
| External challan no/date (no TruckBill challan FK)                  | Met    | Header `challan_number` / `challan_date`; column `partload_challan_id` **dropped**   |
| Field sequence: Inward Details → Add Entry → Entries → Summary      | Met    | `partload-inward-register-form.tsx` sections 1–3                                     |
| Basis Paid / To Pay only (no TBB)                                   | Met    | Controller + service validation                                                      |
| Auto Delivery / Forward by station ID (line To vs register To)      | Met    | `resolveDisposition($lineTo, $inwardTo)`                                             |
| Totals: packages; delivery freight; crossing freight (HDC excluded) | Met    | `applyRegisterTotals`                                                                |
| Weights in KG                                                       | Met    | `weight_kg` only                                                                     |
| Searchable selects (stations, truck, parties, goods, agent, basis)  | Met    | Form uses Searchable* components                                                     |
| Confirm before save                                                 | Met    | `PartloadInwardConfirmationDialog`                                                   |
| Edit with audit remark; lock processed lines                        | Met    | `edit_remark` required; challaned/DR lines locked                                    |
| Delete with remark; block when processed                            | Met    | `destroy` + index confirm                                                            |
| Delivery GRs → Delivery Receipt                                     | Met    | `PartloadDeliveryReceiptService` external GR sources                                 |
| Forward GRs → Challan                                               | Met    | `partload_challan_lines.partload_inward_line_id`                                     |
| Loading Report may include Forward GRs without status change        | Met    | Loading report pool; print-only                                                      |
| Agent required (Party Transporter)                                  | Met    | UI + service                                                                         |
| No Receive Inward CTA on outgoing Challan                           | Met    | Removed from challan show / in-transit / primary resolver                            |

## Legacy vs rebuilt

| Legacy                                         | Nexus                                                              |
| ---------------------------------------------- | ------------------------------------------------------------------ |
| Free-text `gr_no` on `inward_register_details` | `gr_number` on `partload_inward_lines`                             |
| Disposition vs **branch station**              | Disposition vs **Inward To Station** (approved override)           |
| Basis includes TBB/FOC                         | Paid / To Pay only (approved)                                      |
| Agent master                                   | Party role Transporter                                             |
| Challan via `inward_register_detail_id`        | `partload_challan_lines.partload_inward_line_id`                   |
| Electronic receive of own challan              | **Removed** — Inward is external receive only via `createExternal` |

## Relationship diagram (post-decouple)

```
Outgoing:  Internal Bilty ──► Partload Challan ──► Main Challan (optional)
Incoming:  External Challan meta (typed) ──► Inward Register ──► Delivery GR ──► Delivery Receipt
                                               └──────────────► Forward GR ──► Our Outgoing Challan ──► Main Challan
```

Forward allocation key: `partload_challan_lines.partload_inward_line_id` (kept).  
Removed: `partload_inward_registers.partload_challan_id`, `partload_inward_lines.partload_challan_line_id`.

## Migration

`2026_12_14_085035_decouple_partload_inward_from_challan_parent.php`

- Backfills typed challan header from linked challan when `challan_number` empty.
- Drops FK/unique/`partload_challan_id` on inward registers.
- Drops electronic lineage column `partload_inward_lines.partload_challan_line_id`.
- Historical electronic inwards retain typed header only; they are **not** proven external receipts — reconcile manually if operational truth matters.

## Automated tests

```
php artisan test --compact tests/Feature/Partload/PartloadDeliveryReceiptReconstructionTest.php
php artisan test --compact tests/Feature/Partload/PartloadInwardReconstructionTest.php
```

Delivery Receipt reconstruction: external GR create, Paid rejection, To Pay collection timing, cash/bank validation, GST, print payload, HTTP store/update without LR.

## Remaining gaps

1. Formal Playwright journey packaging for Index → Create → Edit → Delete (browser evidence in certification report).
2. Accounting journal for crossing (`inward.agent_crossing`) remains under ADR-010 Pending.
3. Historical electronic inward rows may need manual reconciliation before production cutover.

## Commit hashes

| Commit     | Message                                                                     |
| ---------- | --------------------------------------------------------------------------- |
| `77578f11` | refactor(partload): decouple partload inward registers from challan parents |
| `c5853e4d` | fix(partload): separate incoming and outgoing document relationships        |
| `362249d7` | test(partload): verify independent incoming and outgoing workflows          |
| `7d15924d` | docs(partload): correct operational workflow and parity matrix              |

## Browser verification (2026-12-14)

| Check                                               | Result                                            |
| --------------------------------------------------- | ------------------------------------------------- |
| Inward create: free-text Challan No. / Date         | Pass                                              |
| Inward create: no internal Challan dropdown / FK UI | Pass                                              |
| Challan show: no Create Inward / Receive Inward CTA | Pass                                              |
| Evidence                                            | `storage/visual-certification/partload-decouple/` |
