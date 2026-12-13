# Partload Module Reconstruction Register

**Directive:** Complete Partload/Parchun workflow replacement from legacy source.  
**Legacy (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Evidence:** `storage/app/e2e/partload-module-reconstruction/`  
**Initial HEAD:** `2a7f5d12c95213dc841861803c886e7b7338f172`  
**Order:** Bilty → Loading Report → Challan → Main Challan → Inward → Delivery Receipt

Do **not** treat existing Nexus Partload code or tests as source of truth.

| Module           | Legacy Analysis | Workflow | UI     | Browser | Financial | Responsive | Print  | Commit     | Status   |
| ---------------- | --------------- | -------- | ------ | ------- | --------- | ---------- | ------ | ---------- | -------- |
| Bilty            | Actual          | Actual   | Actual | Actual  | Actual    | Actual     | Actual | `a8b50f8f` | Complete |
| Loading Report   | Actual          | Actual   | Actual | Actual  | N/A       | Actual     | Actual | `65fe4632` | Complete |
| Challan          | Actual          | Actual   | Actual | Actual  | Actual    | Actual     | Actual | `09987f86` | Complete |
| Main Challan     | Actual          | Actual   | Actual | Actual  | Actual    | Actual     | Actual | `f6104511` | Complete |
| Inward           | Actual          | Actual   | Actual | Actual  | Actual    | Actual     | N/A    | `0e970e0e` | Complete |
| Delivery Receipt | Actual          | Actual   | Actual | Actual  | Actual    | Actual     | Actual | `bf6e615e` | Complete |

## Draft Challan removal

**Removed completely.** Runtime statuses: **Created → In Progress → Completed → Cancelled**.

- Save Challan → `created` + Bilty `In Transit` (no Draft record)
- Main Challan save → children `in_progress`
- Inward completion → challan `completed`
- Migration `2026_12_11_174500_remap_partload_challan_statuses.php`

## Follow-up corrective commits

- `ba3ceefb` — register update after Main Challan
- `f049e752` — TBB freight not collectable on Delivery Receipt + e2e Customer-role consignor
- `6802aa1c` — Pre-Phase 11: FOC zero freight/charges/advance; cancel blocked while challan occupies bilty; challan totals DecimalMoney; Draft wording removed from unified invoice test comments

## Commit sequence

1. `refactor(partload): reconstruct bilty from legacy` — `a8b50f8f`
2. `refactor(partload): reconstruct loading report from legacy` — `65fe4632`
3. `refactor(partload): remove draft and reconstruct challan` — `09987f86`
4. `refactor(partload): reconstruct main challan from legacy` — `f6104511`
5. `refactor(partload): reconstruct inward from legacy` — `0e970e0e`
6. `refactor(partload): reconstruct delivery receipt from legacy` — `bf6e615e`
7. `test(partload): certify complete legacy operational workflows`
8. `docs(partload): record module-level reconstruction acceptance`

## Payment-term matrix (Delivery Receipt)

| Term         | Freight collection                   |
| ------------ | ------------------------------------ |
| Paid         | At booking — not on DR               |
| To Pay       | On DR (Cash / Bank / Due)            |
| To Be Billed | Unified customer invoice — not on DR |
| FOC          | Not collected                        |

## Verified browser journeys

- Playwright `tests/e2e/partload/complete-workflow.spec.ts` — passed
- Playwright confirmation-dialogs + workspace-smoke — passed (after `f049e752`)

## Certification

- PostgreSQL Partload Feature+LegacyParity: **145 passed**
- Playwright key Partload specs: **3 passed** (complete-workflow, confirmation-dialogs, workspace-smoke)
- `NEXUS_TEST_DB_PORT=5433 composer ci:preflight`: **exit 0**
- MySQL 3307: **unavailable** in this environment (not executed)
