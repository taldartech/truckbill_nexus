# UX Before / After Comparison

**Baseline commit:** `0ac1262bdd6d71f65dda3b49eb8fdaa5a847a58a` (inspected in disposable worktree `/tmp/nexus-ux-baseline`; history not modified)  
**After tree:** current `HEAD` (local)  
**Captured:** **2026-12-11** Playwright re-run (rows 1, 4–6 measured); **2026-12-10** rows retained where not re-measured. Partload reconstruction estimates unchanged (not measured).

## Method (honest)

| Layer                     | What it measures                                                         | How                                                                                                                                                              |
| ------------------------- | ------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Measured (Playwright)** | Inertia visits, XHR/fetch/document requests, automated journey wall time | `tests/e2e/ux/workflow-interaction-measurement.spec.ts` + `tests/e2e/fixtures/ux-journey-metrics.ts` → `storage/app/e2e/ux-before-after/measurements-after.json` |
| **Estimated (baseline)**  | Action clicks & transitions on settlement / filter hunts                 | Worktree code inspection + `docs/implementation/UX_WORKFLOW_SIMPLIFICATION_REGISTER.md` → `storage/app/e2e/ux-before-after/baseline-action-estimates.json`       |
| **Estimated (after)**     | Action clicks where UI changed but DOM click capture is unreliable       | Same register rules, applied to current React controllers/pages                                                                                                  |
| **Unchanged**             | Full broker / ownfleet settle chains                                     | UX foundation did not remove confirmations or skip invoice/payment dialogs                                                                                       |
| **N/A**                   | Human operator minutes                                                   | Only Playwright duration is recorded (includes `expect` waits; not comparable to trained operators)                                                              |

**DOM click / keyboard / field counters:** Playwright-driven interaction did not populate browser `sessionStorage` counters consistently in this app (reported as `0` in the JSON artifact). **Do not use those fields for before/after claims.** Action-click columns below use the documented estimation rules unless noted.

**E2E blockers on after tree (measurement attempts, not UX regressions):**

- OwnFleet settlement: `createTripInvoiceForLr` — bilty absent from unified FTL eligible list (`tests/e2e/ownfleet/complete-workflow.spec.ts` also fails).
- Partload settlement: payment confirmation dialog stuck after successful POST (`tests/e2e/partload/complete-workflow.spec.ts` — see `docs/implementation/CI_230_RECOVERY_REGISTER.md`).

---

## Summary table

Action clicks = opens page / dialog / confirmation (not keystrokes in fields).  
`Δ` only shown where both sides are comparable.

| #   | Scenario            | Action clicks (before → after) | Page transitions / Inertia (before → after) | Field entry                            | Repeated data | Network (after measured) | Journey duration | Before source | After source              |
| --- | ------------------- | -----------------------------: | ------------------------------------------: | -------------------------------------- | ------------- | -----------------------: | ---------------- | ------------- | ------------------------- |
| 1   | Broker settlement   |        18–20 → **18–20** (Δ 0) |             7 est. → **9 measured** Inertia | Unchanged (forms)                      | Unchanged     |                   **31** | **18.0 s** PW†   | Estimated     | Measured PW + est. clicks |
| 2   | OwnFleet settlement |              17 → **17** (Δ 0) |               6 est. → **N/A** (e2e failed) | Unchanged                              | Unchanged     |                      N/A | N/A              | Estimated     | Unchanged / N/A measure   |
| 3   | Partload settlement |       19–20 → **13–16 est.**\* |                    11 est. → **7–8 est.**\* | Unchanged                              | Unchanged     |  N/A (failed at payment) | N/A              | Estimated     | Estimated\*               |
| 4   | Awaiting Lorry Hire |               3 → **1** (Δ −2) |               1 est. → **1** post-dashboard | 0 → 0                                  | 0             |                   **7**‡ | **2.8 s** PW‡    | Estimated     | Measured PW + est. clicks |
| 5   | Open Lorry Hires    |               2 → **1** (Δ −1) |               1 est. → **1** post-dashboard | 0 → 0                                  | 0             |                   **7**‡ | **3.0 s** PW‡    | Estimated     | Measured PW + est. clicks |
| 6   | Master Quick Add    |                2 → **2** (Δ 0) |                                       0 → 0 | Unchanged                              | Unchanged     |                    **6** | **2.4 s** PW     | Estimated     | Measured PW               |
| 7   | Invoice creation    |                4 → **4** (Δ 0) |            3 est. → **8 measured** Inertia§ | Unchanged                              | Unchanged     |                   **27** | **15.9 s** PW§   | Estimated     | Measured PW + est. clicks |
| 8   | Customer payment    |                3 → **3** (Δ 0) |                 0 → **8 measured** Inertia§ | `NumericInput` on amount (same fields) | Unchanged     |                   **28** | **16.8 s** PW§   | Estimated     | Measured PW + est. clicks |

\*Partload **after** estimate assumes operators follow `PartloadPrimaryOperationResolver` CTAs on **bilty show** and **challan show** (inward prefill, optional Main Challan open, invoice/payment deep links) instead of sidebar register hops. **Label-only — not measured.** E2E helpers still use sidebar paths.

†Broker settlement duration from 2026-12-11 run (`measurements-after.json` `journeyDurationMs`: 18006).

‡Playwright segment includes login + branch entry before dashboard (3 Inertia visits in 2026-12-11 artifact). **Post-dashboard** attention path: **1** action click, **1** Inertia visit (deep link with `without_lorry_hire=1` / `status=open`). Durations: awaiting **2800** ms, open hires **3028** ms.

§Invoice/payment rows from **2026-12-10** run only (not re-executed 2026-12-11 — serial spec stopped after OwnFleet failure). Include LR + hire + deliver setup; not isolated invoice-only timing.

**No 25% full-path reduction claimed.** Filter-hunt micro-journeys (rows 4–5) drop **50–67%** of **action clicks** (3→1 and 2→1). Full broker settle (row 1) is **unchanged** on estimated action clicks.

---

## Scenario notes

### 1 — Broker settlement

Happy path: LR → hire → voucher → deliver → FTL invoice → receive payment (no memo/POD detour).  
**Unchanged** on confirmations and dialog count. `NumericInput` on voucher/combined payment amounts does not reduce steps.

### 2 — OwnFleet settlement

Dashboard OwnFleet metrics gained `href` deep links (same pattern as broker). Trip → invoice → payment sequence unchanged. Playwright measurement **not completed** (FTL eligibility).

### 3 — Partload settlement

Baseline bilty show had static lifecycle text only (`/tmp/nexus-ux-baseline/.../partload/bilties/show.tsx`). After reconstruction: bilty + challan show `primaryOperation` (+ Main Challan branch on draft challan). Estimated savings when CTAs are used: **~4–6** action clicks and **~3–4** Inertia visits on the full TBB path (see `UX_WORKFLOW_SIMPLIFICATION_REGISTER.md` Partload reconstruction table), without removing confirmations.

### 4 & 5 — Awaiting hire / Open hires

| Step                    | Before (est.)                                                             | After (est.)                                                                                                      |
| ----------------------- | ------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| Reach filtered register | Sidebar → Bilty → manual ownership / hire filters **or** unlinked metrics | Dashboard `MetricCard` `href` with `ownership=market&without_lorry_hire=1` or `status=open`                       |
| Clicks                  | 3 / 2                                                                     | 1 / 1                                                                                                             |
| Evidence                | Baseline dashboard metrics not links (`dashboard.tsx` worktree)           | `tests/e2e/branch/dashboard-attention-deep-links.spec.ts`, `tests/Feature/Ux/OperationalRegisterFilterUxTest.php` |

### 6 — Master Quick Add

Searchable select + `+ Add` sheet predates this UX delta. Layout/accessibility improvements (`aria-label`, `data-quick-add-control`) — **no** action-click reduction claimed.

### 7 & 8 — Invoice / Customer payment

Unified FTL invoice flow unchanged in step count. Amount fields on invoice show use `NumericInput` (`broker/invoices/show.tsx`) — fewer spinner keys, same required fields.

---

## Evidence locations

| Artifact                                              | Path                                                             |
| ----------------------------------------------------- | ---------------------------------------------------------------- |
| After Playwright metrics (Inertia, network, duration) | `storage/app/e2e/ux-before-after/measurements-after.json`        |
| Baseline action-click estimates                       | `storage/app/e2e/ux-before-after/baseline-action-estimates.json` |
| Estimation rules & register baselines                 | `docs/implementation/UX_WORKFLOW_SIMPLIFICATION_REGISTER.md`     |
| Measurement harness                                   | `tests/e2e/fixtures/ux-journey-metrics.ts`                       |
| Measurement spec                                      | `tests/e2e/ux/workflow-interaction-measurement.spec.ts`          |
| Dashboard deep links (screenshots)                    | `storage/app/e2e/global-ux-certification/dashboard/`             |
| Baseline worktree (read-only)                         | `/tmp/nexus-ux-baseline` @ `0ac1262b`                            |

### Commands used (after tree)

```bash
git worktree add /tmp/nexus-ux-baseline 0ac1262bdd6d71f65dda3b49eb8fdaa5a847a58a
npm run build
E2E_REQUIRE_DEMO=1 PLAYWRIGHT_USE_SYSTEM_CHROME=1 \
  npx playwright test tests/e2e/ux/workflow-interaction-measurement.spec.ts \
  -g 'Awaiting|Open Lorry|Quick Add|Broker settlement|Invoice creation|Customer payment'
```

---

## Not claimed

- Percent improvement on full broker / ownfleet / partload settlement wall-clock time.
- Partload end-to-end measured clicks after primary CTA adoption (e2e blocked at payment dialog).
- OwnFleet measured network/time on after tree until FTL eligibility e2e is green again.
- Removal of financial confirmations to inflate click savings.
