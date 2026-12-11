# UX Before / After Comparison

**Baseline commit:** `0ac1262bdd6d71f65dda3b49eb8fdaa5a847a58a` (worktree `/tmp/nexus-ux-baseline` **Unavailable** — registered but path missing; no DOM re-measure on baseline in this pass)  
**After tree:** current `HEAD` (local)  
**Captured:** **2026-12-11** Playwright re-run with repaired DOM instrumentation (`tests/e2e/fixtures/ux-journey-metrics.ts` v2).

## Method (honest)

| Layer                     | What it measures                                                         | How                                                                                                                                                              |
| ------------------------- | ------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Measured (Playwright)** | DOM clicks, field `input` events, keydown (excl. modifiers/Tab), Inertia visits, XHR/fetch/document requests, journey wall time | `tests/e2e/ux/workflow-interaction-measurement.spec.ts` + `ux-journey-metrics.ts` → per-scenario `storage/app/e2e/ux-before-after/after-*.json` merged to `measurements-after.json` |
| **Estimated (baseline)**  | Action clicks & transitions on settlement / filter hunts                 | Worktree code inspection + `docs/implementation/UX_WORKFLOW_SIMPLIFICATION_REGISTER.md` → `storage/app/e2e/ux-before-after/baseline-action-estimates.json`       |
| **Estimated (after)**     | Where UI differs but baseline DOM re-run was not executed                | Same register rules on current React controllers/pages                                                                                                           |
| **Unchanged**             | Steps that foundation did not remove                                     | UX foundation did not remove confirmations or skip invoice/payment dialogs                                                                                       |
| **N/A**                   | Human operator minutes                                                   | Only Playwright duration is recorded (includes `expect` waits; not comparable to trained operators)                                                              |

**DOM counters:** Reliable when `activateUxJourneyMeter(page)` is called immediately before the measured segment (excludes login / LR setup). A **deterministic self-test** (`assertUxJourneyMeterSelfTest`) runs in the spec before scenario tests and must pass.

**Harness fix (root cause):** `sessionStorage` listener flag prevented listener re-attachment on each Inertia document; `click` + `pointerup` double-counted; inactive meter counted setup traffic. Fixed: per-`document` listener flag, `click` only, active gate, `sessionStorage` hydrate on every navigation.

**E2E blockers on after tree (measurement attempts, not instrumentation):**

- OwnFleet settlement: `createTripInvoiceForLr` — bilty absent from unified FTL eligible list (`tests/e2e/ownfleet/complete-workflow.spec.ts` also fails).
- Partload settlement: `createDeliveryReceiptFromPending` — `lrIdentifier.match is not a function` when passing bilty number array (helper expects string); payment dialog issue may remain downstream.

Parallel workers can race demo login; re-run flaky rows with `--workers=1` if needed.

---

## Summary table

Action clicks (baseline) = register estimate (opens page / dialog / confirmation, not keystrokes).  
**Measured clicks** = Playwright DOM `click` events in the active meter segment.

| #   | Scenario            | Action clicks (before → after) | Measured DOM clicks (after) | Page transitions / Inertia (before → after) | Field entry (after measured) | Network (after measured) | Journey duration | Before source | After source              |
| --- | ------------------- | -----------------------------: | --------------------------: | ------------------------------------------: | ---------------------------- | -----------------------: | ---------------- | ------------- | ------------------------- |
| 1   | Broker settlement   |        18–20 → **18–20 est.** (Δ 0) |                      **21** |             7 est. → **9 measured** Inertia | 23 inputs, 1 repeat          |                   **31** | **17.5 s** PW†   | Estimated     | **Measured**              |
| 2   | OwnFleet settlement |              17 → **17 est.** (Δ 0) |                         N/A |               6 est. → **N/A** (e2e failed) | N/A                          |                      N/A | N/A              | Estimated     | N/A measure               |
| 3   | Partload settlement |       19–20 → **13–16 est.**\* |                         N/A |                    11 est. → **7–8 est.**\* | N/A                          |  N/A (e2e failed)        | N/A              | Estimated     | Estimated\* / N/A measure |
| 4   | Awaiting Lorry Hire |               3 → **1 est.** (Δ −2) |                       **1** |               1 est. → **2** Inertia‡       | 0                            |                   **6**‡ | **2.9 s** PW‡    | Estimated     | **Measured**              |
| 5   | Open Lorry Hires    |               2 → **1 est.** (Δ −1) |                       **1** |               1 est. → **2** Inertia‡       | 0                            |                   **6**‡ | **7.8 s** PW‡    | Estimated     | **Measured**              |
| 6   | Master Quick Add    |                2 → **2 est.** (Δ 0) |                       **1**§ |                                       0 → **1** Inertia | 0                            |                    **5** | **5.3 s** PW     | Estimated     | **Measured** (partial UI) |
| 7   | Invoice creation    |                4 → **4 est.** (Δ 0) |                       **3**¶ |            3 est. → **9** Inertia¶          | 1 input                      |                   **30** | **23.5 s** PW¶   | Estimated     | **Measured** (invoice segment) |
| 8   | Customer payment    |                3 → **3 est.** (Δ 0) |                       **3**¶ |                 0 → **8** Inertia¶          | 3 inputs                     |                   **28** | **21.1 s** PW¶   | Estimated     | **Measured** (payment segment) |

\*Partload **after** estimate assumes operators follow `PartloadPrimaryOperationResolver` CTAs on **bilty show** and **challan show** instead of sidebar register hops. **Label-only — not measured.** E2E helpers still use sidebar paths.

†Broker settlement: `journeyDurationMs` **17471**; meter active for full settlement after branch login.

‡Dashboard micro-journeys: meter active from operations dashboard — **1** measured click; **2** Inertia (card navigation + register). Durations: awaiting **2919** ms, open hires **7762** ms.

§Quick Add: only party trigger click recorded (`+ Add` not present or not clicked in this run).

¶Invoice/payment: meter activated immediately before FTL invoice or receive-payment helper; Inertia/network totals still include background responses during that segment.

**Baseline DOM clicks:** **Unavailable** (baseline worktree path missing; no `0ac1262` browser re-run).

**No 25% full-path reduction claimed.** Filter-hunt micro-journeys (rows 4–5) show **1** measured click vs **3/2** baseline estimates. Full broker settle (row 1) measured **21** clicks vs **18–20** estimate (within automation noise, same step count).

---

## Scenario notes

### 1 — Broker settlement

Happy path: LR → hire → voucher → deliver → FTL invoice → receive payment (no memo/POD detour).  
**Unchanged** on confirmations and dialog count. Measured **21** clicks / **23** field inputs for full automated path.

### 2 — OwnFleet settlement

Dashboard OwnFleet metrics gained `href` deep links (same pattern as broker). Playwright measurement **not completed** (FTL eligibility).

### 3 — Partload settlement

Baseline bilty show had static lifecycle text only (`0ac1262` tree). After reconstruction: bilty + challan show `primaryOperation`. Estimated savings when CTAs are used: **~4–6** action clicks — **not measured** (e2e failed at DR helper).

### 4 & 5 — Awaiting hire / Open hires

| Step                    | Before (est.)                                                             | After (measured)                                                                                                  |
| ----------------------- | ------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| Reach filtered register | Sidebar → Bilty → manual filters **or** unlinked metrics                  | Dashboard `MetricCard` `href` — **1** click from operations dashboard                                             |
| Clicks                  | 3 / 2                                                                     | **1** / **1**                                                                                                     |
| Evidence                | Baseline dashboard metrics not links                                      | `tests/e2e/branch/dashboard-attention-deep-links.spec.ts`, measured JSON                                          |

### 6 — Master Quick Add

Searchable select + `+ Add` sheet predates this UX delta. This run recorded trigger open only (**1** click).

### 7 & 8 — Invoice / Customer payment

Segment-isolated counters: **3** clicks each. Amount fields use `NumericInput` — measured as `input` events where filled.

---

## Evidence locations

| Artifact                                              | Path                                                             |
| ----------------------------------------------------- | ---------------------------------------------------------------- |
| After Playwright metrics (merged)                     | `storage/app/e2e/ux-before-after/measurements-after.json`        |
| Per-scenario rows                                       | `storage/app/e2e/ux-before-after/after-<scenario>.json`          |
| Baseline action-click estimates                       | `storage/app/e2e/ux-before-after/baseline-action-estimates.json` |
| Estimation rules & register baselines                 | `docs/implementation/UX_WORKFLOW_SIMPLIFICATION_REGISTER.md`     |
| Measurement harness                                   | `tests/e2e/fixtures/ux-journey-metrics.ts`                       |
| Measurement spec                                      | `tests/e2e/ux/workflow-interaction-measurement.spec.ts`          |
| Baseline worktree (read-only)                         | **Unavailable** (`git worktree` entry stale)                     |

### Commands used (after tree, 2026-12-11)

```bash
php artisan serve --port=8000   # when PLAYWRIGHT_SKIP_WEBSERVER=1
E2E_REQUIRE_DEMO=1 PLAYWRIGHT_SKIP_WEBSERVER=1 PLAYWRIGHT_USE_SYSTEM_CHROME=1 \
  npx playwright test tests/e2e/ux/workflow-interaction-measurement.spec.ts

# Flaky demo login under parallel workers:
E2E_REQUIRE_DEMO=1 PLAYWRIGHT_SKIP_WEBSERVER=1 PLAYWRIGHT_USE_SYSTEM_CHROME=1 \
  npx playwright test tests/e2e/ux/workflow-interaction-measurement.spec.ts \
  -g 'Awaiting|Broker settlement' --workers=1
```

---

## Not claimed

- Percent improvement on full broker / ownfleet / partload settlement wall-clock time.
- Partload or OwnFleet end-to-end measured clicks until e2e helpers are green.
- Baseline-tree DOM measurements (worktree unavailable).
- Removal of financial confirmations to inflate click savings.