# Partload Module Reconstruction Register

**Directive:** Complete Partload/Parchun workflow replacement from legacy source.  
**Legacy (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Evidence:** `storage/app/e2e/partload-module-reconstruction/`  
**Initial HEAD:** `2a7f5d12c95213dc841861803c886e7b7338f172`  
**Order:** Bilty → Loading Report → Challan → Main Challan → Inward → Delivery Receipt

Do **not** treat existing Nexus Partload code or tests as source of truth.

| Module           | Legacy Analysis              | Workflow    | UI          | Browser | Financial   | Responsive | Print      | Commit | Status      |
| ---------------- | ---------------------------- | ----------- | ----------- | ------- | ----------- | ---------- | ---------- | ------ | ----------- |
| Bilty            | In progress (Stage 1 parity) | In progress | In progress | Pending | In progress | Pending    | Pending    | —      | In progress |
| Loading Report   | Pending                      | Pending     | Pending     | Pending | Pending     | Pending    | Pending    | —      | Pending     |
| Challan          | Pending                      | Pending     | Pending     | Pending | Pending     | Pending    | Pending    | —      | Pending     |
| Main Challan     | Pending                      | Pending     | Pending     | Pending | Pending     | Pending    | Pending    | —      | Pending     |
| Inward           | Pending                      | Pending     | Pending     | Pending | Pending     | Pending    | Applicable | —      | Pending     |
| Delivery Receipt | Pending                      | Pending     | Pending     | Pending | Pending     | Pending    | Pending    | —      | Pending     |

## Draft Challan removal (Stage 3 gate)

Must be fully removed from enums, DB defaults/constraints, services, UI, seeders, factories, tests — not hidden. Deferred until Stage 3 after Bilty and Loading Report complete.

## Commit sequence (planned)

1. `refactor(partload): reconstruct bilty from legacy`
2. `refactor(partload): reconstruct loading report from legacy`
3. `refactor(partload): remove draft and reconstruct challan`
4. `refactor(partload): reconstruct main challan from legacy`
5. `refactor(partload): reconstruct inward from legacy`
6. `refactor(partload): reconstruct delivery receipt from legacy`
7. `test(partload): certify complete legacy operational workflows`
8. `docs(partload): record module-level reconstruction acceptance`
