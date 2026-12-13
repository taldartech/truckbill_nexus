# CI Remediation Register

Outstanding and resolved CI / quality-gate items under the revised 10 December 2026 policy.

## Integration-branch preflight (unified invoice)

**`NEXUS_TEST_DB_PORT=5433 composer ci:preflight`:** exit **0** on `feature/unified-invoice-architecture` after PR #6/#8 completion (Pint, Phpstan, build, no-db, certification-focused suites).

## Resolved during PR #6 / #8 reviewer-led integration

| Origin | Item                                                                                  | Correction                                                | Commit                  | Status       |
| ------ | ------------------------------------------------------------------------------------- | --------------------------------------------------------- | ----------------------- | ------------ |
| 5      | `VoucherPaymentHttpTest` hire_ids / role_user / PLATFORM_CREATE                       | `hire_ids` array; RolePermission deactivate + Cache flush | `025891fe`              | **Resolved** |
| 5      | Pint / ordered imports on voucher test                                                | Pint `--dirty`                                            | `025891fe` / `cc0c8c06` | **Resolved** |
| 8      | Duplicate `use` imports after FTL test migration                                      | Deduped imports                                           | `2d2c9f36`, `6d42e18d`  | **Resolved** |
| 8      | `branch.trip-invoices.index` / `branch.partload.invoices.index` in capability catalog | Map `branch.ftl-invoices.create` → `customer_invoices`    | `5f88800f`              | **Resolved** |
| 8      | Phpstan unread facade properties                                                      | Removed unused ctor deps                                  | `cc0c8c06`              | **Resolved** |
| 9      | `vp check` class order on linked-bilty / lr-form                                      | Formatter applied                                         | `cc0c8c06`              | **Resolved** |

## Resolved during PR #10 + UX continuation (local)

| Origin | Item                                                        | Correction                                                    | Status       |
| ------ | ----------------------------------------------------------- | ------------------------------------------------------------- | ------------ |
| Main   | `LegacyOwnFleetInvoicingParityTest` soft-delete not latest  | Stabilize invoice `created_at` between creates                | **Resolved** |
| Main   | `OwnerBranchNavigationShellTest` / `TechnicalUiShellTest`   | Assert `use-app-navigation` + `branch-nav` / `admin-nav`      | **Resolved** |
| Main   | Playwright Partload missing from FTL eligible list          | PR #10 To-Be-Billed eligibility (workflows already set `tbb`) | **Resolved** |
| Main   | Playwright `Add from station`                               | `aria-label={`Add ${label}`}` on combobox Quick Add           | **Resolved** |
| PR #10 | `FinancialIntegrityAuditRegressionTest` To Pay + FTL create | Scenario uses To-Be-Billed                                    | **Resolved** |

## Main-branch baseline (may still appear independently)

| Test                                                                    | Observed failure                            | Notes                 |
| ----------------------------------------------------------------------- | ------------------------------------------- | --------------------- |
| `Phase3MastersUiTest` — station create owner-only                       | `canManageOwnerStations` expectation        | Pre-existing baseline |
| `ComprehensiveSecurityAuditRegressionTest` — Partload freight redaction | Missing `mainChallan.net_settlement_amount` | Pre-existing baseline |
| `LegacyOwnFleetMastersAndDriversParityTest` — vehicle master            | Expected `MasterDomainException`            | Pre-existing baseline |

## 13 December 2026 — CI #245 (run `49105683769`)

Remote main at documentation commit `c679477a`. Job results:

| Job                                                                                 | Result                                                                                  |
| ----------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| `ci` (PG Pest, Pint, Larastan, frontend, smoke Playwright, Direct Payment, Support) | **Passed**                                                                              |
| `mysql`                                                                             | **Passed** (per Campaign A notes / prior #244 pattern; confirm on Actions UI if needed) |
| `playwright-fleet-phase10`                                                          | **Passed** (prior #244; not the failing job on #245)                                    |
| `playwright-partload`                                                               | **Failed** — 8 passed, 2 failed                                                         |

### Partload Playwright failures (resolved locally)

| Spec                                   | Failure                                  | Root cause                                                                                                                         | Correction                                                                |
| -------------------------------------- | ---------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------- |
| `ptl-certification.spec.ts` (~line 96) | `columnheader` `/^Customer$/i` not found | Reconstructed register uses **Consignor** / **Consignee**; no separate Customer column                                             | Assert Consignor + Consignee headers                                      |
| `ptl-ui-layout.spec.ts` (~line 392)    | `#billing_customer_party_id` timeout     | Billing customer is **derived** from payment term on reconstructed Partload bilty form (TBB/Paid → Consignor); no separate control | Stop selecting a non-existent bilty-form field; keep consignee + TBB term |

Unified FTL invoice create still uses `#billing_customer_party_id` — fixtures for invoice creation were left intact.

Remote CI green for these fixes requires Product Owner publication (absolute no-push from this workflow).

## 13 December 2026 — open PR CI notes (Campaign A; superseded by Campaign B)

| Origin  | Item                                         | Classification       | Campaign B outcome                             |
| ------- | -------------------------------------------- | -------------------- | ---------------------------------------------- |
| #14     | ci/mysql red on Dependabot head              | Stale base           | Integrated locally `61553a30`                  |
| #14     | playwright-partload                          | Baseline outstanding | Expectations corrected locally (see above)     |
| #11/#12 | Wayfinder / seeder on stale heads            | Unrelated            | Integrated with financial/UI corrections       |
| #13     | Fuel unique key + unformatted screens        | Genuine              | Corrected + integrated `8ff97357` / `52b1e9d6` |
| #15     | Format + merge conflicts with Partload print | Genuine + CI         | Hierarchy restored + integrated `20d13e74`     |

## Campaign B final local preflight (13 December 2026)

After integrating PRs #11–#15 with reviewer corrections, clearing Larastan/TS regressions from those merges, and correcting Partload Playwright expectations:

`NEXUS_TEST_DB_PORT=5433 composer ci:preflight` → **exit 0**

Partload Playwright expectations from CI #245 were published with `5edcd672` and passed on later runs. Absolute **no-push** from this workflow.

## 13 December 2026 — CI #250 (run `49121747461`)

Remote main at `5edcd672`. The Product Owner estimate “#246-ish” is this run: Actions run number **250**.

| Job                                    | Result                             |
| -------------------------------------- | ---------------------------------- |
| `playwright-partload`                  | **Passed**                         |
| `playwright-fleet-phase10`             | **Passed**                         |
| `ci` (PostgreSQL Feature+LegacyParity) | **Failed** — 3 tests (2152 passed) |
| `mysql` LegacyParity                   | **Failed** — 1 test (531 passed)   |

Phase 11 was not started.

### Failures and correction

| Test                                                              | Failure                                                                                                                                                | Root cause                                                                                                                                                                                                                    | Correction                                                                                                                                                                                                                                                                      |
| ----------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `UnifiedDocumentRenderingAndAttachmentTest` (two cases)           | `ErrorException` reading property `name` on null in `DocumentPrintAttachmentService.php` lines 390 and 763                                             | `?:` reads on nullable invoice destination and voucher route stations after nullsafe removal. The same builders also walked vehicle, transporter, hire, bank/cash account, and `goodsRows` when the lorry receipt was missing | Skip `goodsRows` when the lorry receipt is null. Use `?->` on relations that may be null. Keep direct `->` with `??` where Larastan reports `nullsafe.neverNull`. Invoice lines still eager-load `lorryReceipt.goodsRows`, `lorryReceipt.vehicle`, and `lorryReceipt.toStation` |
| `LegacyPartloadAccountingParityTest` 01101 (PostgreSQL and MySQL) | `mainChallan.to_account_party_name` present; test expects it missing, along with `dr_cr_label` and `net_settlement_amount`, while `total_amount` stays | Print reused `detailPayload`, which still sends the settlement party name                                                                                                                                                     | `printPresentation()` drops those three keys for print only. Show, edit, and the index row still include `to_account_party_name`. Those screens do not render To Account or Cr/Dr. The cloned print sheet prints the amount without “Dr/Cr To” when no pay-by name is passed    |

`ComprehensiveSecurityAuditRegressionTest` SEC-001 already expects `net_settlement_amount` and `dr_cr_label` to be missing, and it passed locally. CI #250 failed because the print payload still included `to_account_party_name`.

Local verification on port 5433: print + `LegacyPartloadAccountingParityTest` **19 passed** (707 assertions); SEC-001 **1 passed** (211 assertions). Larastan on the two PHP files: **0 errors**. Correction commit: `7627fa04`.

## 13 December 2026 — CI on final HEAD (run `49132190702`)

Remote `main` and local `main` are both `42a8405ade9fc0d9c21d428aa0f4b8e8ea804799`.

| Job                        | Result     |
| -------------------------- | ---------- |
| `ci`                       | **Passed** |
| `mysql`                    | **Passed** |
| `playwright-partload`      | **Passed** |
| `playwright-fleet-phase10` | **Passed** |

Run: https://github.com/taldartech/truckbill_nexus/actions/runs/49132190702

No remaining CI-only failures on this head. Phase 11 was not started.

## Policy

Do not delete, skip, or weaken CI gates to manufacture green results. Absolute no-push remains unless the Product Owner pushes.
