# Phase 10 — Final Corrective Operational, Financial & Security Acceptance

**Directive:** Phase 10 Final Operational, Financial & Security Certification (Parts A–L)  
**Initial remote HEAD (CI #196 green):** `811623cf09609eca1b7cd033aaa25d1efefc4d70`  
**Phase 11:** Not started  
**Push:** Not performed (absolute no-push policy)

---

## 1. Findings — Root Cause & Disposition

| ID                 | Root cause                                                                                                                                                                                                    | Disposition                                                                                                                               |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| **P10-FIN-001**    | `vehicleCostAnalysis()` summed TripExpense + completed maintenance **and** currently-installed tyre lifecycle purchase/cost, inflating operating cost and risking double-count of trip-attributed maintenance | **Confirmed & fixed** — authoritative sources by stable identity; tyre/battery lifecycle analytical only; period km from odometer history |
| **P10-SEC-001**    | Many services checked `company_id` only; Job Card mutations lacked branch binding; tyre/battery install could drain unauthorized store; reports were company-wide                                             | **Confirmed & fixed** — `FleetAssetAccess` resource asserts + store-branch permission + report scoping / expense gate                     |
| **P10-CON-001**    | Job Card / maintenance completion preconditions evaluated before `lockForUpdate`                                                                                                                              | **Confirmed & fixed** — lock then revalidate inside audited transaction                                                                   |
| **P10-INV-001**    | `cancel()` restored all issued-not-returned parts, inventing stock for consumed materials                                                                                                                     | **Confirmed & fixed** — unused-only return; completed cards blocked; asset ops require force + corrective note                            |
| **P10-CON-002**    | Stock date/backdate checked before balance lock; reservations weakly bound                                                                                                                                    | **Confirmed & fixed** — revalidate under lock; reservation source binding                                                                 |
| **P10-FIN-002**    | Purchase return vs WA cap / transfer rounding / retread stock identity gaps                                                                                                                                   | **Confirmed & fixed** — supplier credit vs inventory reduction + variance; exact transfer totals; retread stock flag                      |
| **P10-REP-001**    | Export used `perPage: 10000` truncation                                                                                                                                                                       | **Confirmed & fixed** — cursor/chunked full export; added stock/job-card report types                                                     |
| Accounting cutover | Entitlement alone could auto-post without cutover awareness                                                                                                                                                   | **Hardened** — `ensureCutoverState` + `isPostableOperationalDate`                                                                         |
| Enquiry MV freight | Even split of transporter agreed freight when per-vehicle omitted                                                                                                                                             | **Corrected + Pending** — explicit per-vehicle hire accepted when reconciled; even split retained; **PO-P10-ENQ-MV-FREIGHT** Pending      |
| Browser cert       | Navigation smoke only                                                                                                                                                                                         | **Extended** — operational Playwright journeys + CI stages                                                                                |

---

## 2. Corrective Commit Sequence

| SHA        | Message                                                                               |
| ---------- | ------------------------------------------------------------------------------------- |
| `6097f0e7` | `fix(fleet-reporting): reconcile authoritative vehicle operating costs`               |
| `d6f49215` | `fix(security): enforce fleet asset branch store and resource authorization`          |
| `f3376cc5` | `fix(workshop): make maintenance and job card transitions concurrency-safe`           |
| `081d0c8f` | `fix(workshop): prevent phantom stock restoration on job card cancellation`           |
| `ee5f4736` | `fix(inventory): serialize stock date validation and reservation settlement`          |
| `1e08ae94` | `fix(inventory): reconcile purchase returns transfers and serialized asset valuation` |
| `ecc1b891` | `fix(fleet-reports): complete authorized scalable fleet reporting and exports`        |
| `e0d9e86d` | `fix(accounting): respect accounting activation cutover for fleet posting`            |
| `19a60c1f` | `fix(enquiry): reconcile explicit multi-vehicle transporter freight allocations`      |
| `9b0ad485` | `test(e2e): certify actual phase ten asset and maintenance transactions`              |

_(Docs / certification-focused registration / preflight commit follows.)_

---

## 3. Vehicle Operating Cost Reconciliation

Mandatory core scenario: maintenance ₹5,000 (trip-attributed, no duplicate TripExpense) + diesel ₹10,000 + FASTag ₹2,000 = **₹17,000**. Document fee ₹1,500 raises period total to ₹18,500. Installed tyre purchase ₹8,000 remains **analytical only**. Period cost/km uses odometer delta (1,000 km → ₹18.5000/km); without a reporting window, cost/km is **N/A**.

---

## 4. Verification Distinctions

| Layer                  | Evidence                                                                                                                |
| ---------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| Navigation smoke       | `fleet-assets-phase10.spec.ts`                                                                                          |
| Backend Feature        | OwnFleetAssets Pest (PG 49; MySQL 49) + new corrective tests                                                            |
| Actual E2E browser     | `fleet-assets-phase10-transactions.spec.ts` (5 journeys); evidence `storage/app/e2e/phase10-fleet-assets-transactions/` |
| Concurrency            | Job card / stock ledger tests + `--group=concurrency` OwnFleetAssets                                                    |
| Local MySQL            | Disposable `:3307` OwnFleetAssets suite                                                                                 |
| Remote MySQL / browser | Workflow jobs added in `.github/workflows/tests.yml` (Pending remote run until PO push)                                 |

---

## 5. Remaining Genuine Business-Policy Decisions

1. **PO-P10-ENQ-MV-FREIGHT** — Whether multi-vehicle transporter hire **must** be entered per vehicle (vs even split of one agreed total).
2. Purchase-return valuation variance posts to **Stock Adjustment & Write-off** when supplier credit exceeds WA inventory reduction — confirm chart treatment if PO wants a dedicated variance ledger.
3. Statutory capitalization / tax depreciation remains out of scope (ADR / governing Pending).
4. Remote CI certification of new MySQL OwnFleetAssets + Playwright transaction jobs — **Pending push**.

---

## 6. Phase 11

**Not started.**

---

## 7. Gate Results (local corrective)

| Gate                                            | Result                            |
| ----------------------------------------------- | --------------------------------- |
| PostgreSQL OwnFleetAssets (port 5433, 8-worker) | 49 passed / 808 assertions        |
| MySQL 8.4 OwnFleetAssets (port 3307)            | 49 passed / 768 assertions        |
| Certification-focused 8-worker                  | 137 passed / 2,127 assertions     |
| OwnFleetAssets concurrency group                | 7 passed                          |
| composer ci:preflight (NEXUS_TEST_DB_PORT=5433) | Exit 0                            |
| Playwright operational journeys                 | 5 / 5 local                       |
| Remote CI MySQL + browser stages                | Workflow updated; Pending PO push |
