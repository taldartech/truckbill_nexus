# Development Branch Integration Report

**Date:** 20 December 2026  
**Integrator:** Cursor agent (local)  
**Working branch:** `development`  
**Pre-merge `development` SHA:** `7035609ff59b568e7ed6293d156d2b0c8dc22d47`  
**Recorded `main` SHA:** `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a`  
**Remote publication:** Not performed. TruckBill absolute no-push policy remains in force. Product Owner must push `development` before GitHub Actions can run.

---

## 1. Scope and constraints

- Current branch confirmed as `development`. Working tree was clean at the start of this batch. No stashes were present.
- Latest remotes were fetched. Source branch SHAs were recorded and were unchanged after integration.
- Merge order: `main` → `general_expense` → `quick_search` → `bulk_upload`.
- All merges used `--no-ff` so contributor history is preserved.
- `main` and the three source branches were not modified, rebased, force-pushed, or deleted.
- Corrections and enhancements were made only on local `development`.

### Source SHAs

| Branch            | SHA                                        | Author / PR                                                                                   |
| ----------------- | ------------------------------------------ | --------------------------------------------------------------------------------------------- |
| `main`            | `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a` | Shalin Devpura; production print / uniqueness                                                 |
| `general_expense` | `1eab1a603f3d577223db91432459e58a5dfa476e` | Rohit Suthar; no pull request                                                                 |
| `quick_search`    | `8ce86fd4986b49f45f2f45afe67cc146842a95ac` | Rohit Suthar; [PR #21](https://github.com/taldartech/truckbill_nexus/pull/21) → `development` |
| `bulk_upload`     | `1417385f452be5870c18dc2a5abe496bcfebd403` | charu; [PR #20](https://github.com/taldartech/truckbill_nexus/pull/20) → `main`               |

PR #21 CI: `ci` failed on Larastan; mysql / playwright-fleet-phase10 / playwright-partload succeeded. No review comments.  
PR #20 CI: `ci` failed on Frontend check; mysql Phase 5/6 slice failed; playwright-partload failed; playwright-fleet-phase10 succeeded. No review comments.  
`general_expense` had no associated pull request.

---

## 2. Merge sequence

1. **`main`** — latest production OwnFleet print, GST payable-by, copy signatures, and typed print labels. Soft-delete-aware uniqueness was already present on both `main` and pre-merge `development`.
2. **`general_expense`** — isolated OwnFleet accounting slice; landed before search/upload so later UI work sits on the posted expense model.
3. **`quick_search`** — read-only LR search/overview; depends on unified LR, invoices, and challans already on `development`.
4. **`bulk_upload`** — Party / Station / Vehicle import; last because it reuses master create services and uniqueness rules.

---

## 3. Per-branch results

| Branch            | Functionality                                                                 | Issues Found                                                                                                                                                                | Corrections                                                                                                                                                           | Enhancements                                                                                                               | Legacy Verification                                                                                                      | Tests                                                       | Merge Status      |
| ----------------- | ----------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ | ----------------------------------------------------------- | ----------------- |
| `main`            | OwnFleet Trip Bilty print, GST payable-by, copy signatures, typed print label | Add/add conflict on `OwnFleetBiltyPrintHotfixTest.php`; conflict on `DocumentPrintAttachmentService.php`                                                                    | Kept development single-bilty print assertions and print payload fallbacks; LC Number, LC Date, and Seal Number preserved                                             | None beyond merge                                                                                                          | Print still shows recorded bilty goods rather than trip route tags                                                       | OwnFleet print hotfix tests passed                          | Merged `eb53991d` |
| `general_expense` | Branch CRUD, report, cash/bank posting, reverse on update/delete              | Cash mode could pay from a bank account; page totals used float; Paid To search was case-sensitive; demo fixture paid cash from a bank account                              | Cash mode requires `account_kind=cash`; other non-Other modes require bank; `DecimalMoney` totals; case-insensitive Paid To; demo expense posts from the cash account | Duplicate posting remains guarded by `source_type` + `source_id` + `posting_purpose=general_expense`                       | Legacy OwnFleet monthly expenses have no payment-account posting; Nexus follows approved general-expense v1 (paid only)  | `GeneralExpenseTest` 8 passed on Postgres and MySQL         | Merged `3f0486c2` |
| `quick_search`    | Unified LR search and overview across Broker / OwnFleet / Partload            | Search was LR-number only; oversized queries; invoice/challan leakage risk; related deleted records; PR Larastan failures; missing lookup index                             | Tenant/branch/soft-delete scoping; permission-gated invoice and challan matching; query max 100; related vehicle/party/invoice/challan search from 2 characters       | 250ms debounce, match hints, loading/empty/error, keyboard navigation; index `lorry_receipts_company_branch_lr_number_idx` | Legacy OwnFleet search is trip-number based and Partload is bilty-number based; Nexus follows approved unified LR search | `QuickBiltySearchTest` 15 passed on Postgres and MySQL      | Merged `211f0a23` |
| `bulk_upload`     | Party / Station / Vehicle CSV+XLSX import                                     | In-file unique keys reserved before row validation; failed station/party rows could create cities; vehicle uniqueness ignored soft-deleted rows; broad exception swallowing | Unique keys reserved after full validation; city create moved to save; `whereNull('deleted_at')` on vehicle uniqueness; catch unique/validation/runtime only          | Same create services as manual master entry; row-level errors and import summary retained                                  | Templates and field guides compared with Party / Station / Truck masters; Nexus validation services remain authoritative | Party 12, Vehicle 5, Station 6 passed on Postgres and MySQL | Merged `0552d273` |

---

## 4. Merge conflicts and resolutions

| Location                             | Conflict                                      | Resolution                                                                                          |
| ------------------------------------ | --------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| `DocumentPrintAttachmentService.php` | `main` print payload vs development fallbacks | Kept development fallbacks and verified Seal / print metadata still resolve                         |
| `OwnFleetBiltyPrintHotfixTest.php`   | Add/add from `main` and development           | Kept development single-bilty goods assertions                                                      |
| Remaining three merges               | No textual conflicts                          | Auto-merged; ULIP, GST/MCA, Party Master, print, GST/TDS, and uniqueness files were inspected after |

No incoming branch overwrote simplified `UlipService`, GST/MCA integrations, ULIP visibility, Broker / OwnFleet / Partload workflows, configurable print formats, unified Party Master, searchable selects, or company/branch permissions.

---

## 5. Database migrations

| Migration                                                                          | Source                 | Notes                                                  |
| ---------------------------------------------------------------------------------- | ---------------------- | ------------------------------------------------------ |
| `2026_12_17_150000_create_general_expenses_table`                                  | `general_expense`      | New branch-scoped expense table                        |
| `2026_12_18_054335_add_lc_and_seal_fields_to_lorry_receipts_and_invoice_lines`     | already on development | LC / Seal preserved                                    |
| `2026_12_18_124341_release_soft_deleted_lorry_receipt_document_number_allocations` | `main` / development   | Soft-deleted LR numbers reusable                       |
| `2026_12_18_133907_convert_soft_delete_business_uniqueness_to_active_indexes`      | `main` / development   | Active-only uniqueness                                 |
| `2026_12_18_134235_convert_remaining_soft_delete_uniqueness_indexes`               | `main` / development   | Remaining active-only uniqueness                       |
| `2026_12_19_133454_add_quick_bilty_search_indexes`                                 | post-merge enhancement | Non-unique `(company_id, branch_id, lr_number)` lookup |

Fresh and upgrade migrations succeeded on disposable PostgreSQL 18 (`127.0.0.1:5434`) and MySQL 8.4 (`127.0.0.1:3307`), including the new search index. DatabaseSeeder idempotency passed. `LocalDemoWorkspaceSeeder` remains the only demo seeder.

---

## 6. Corrections and enhancements after merge

### Business logic

- General expenses require a cash account for Cash and a bank account for other paid modes except Other.
- Demo general expense now pays from the demo cash account.
- Bulk upload unique keys are reserved only after a row fully validates.
- Station and Party bulk upload create a missing city only when the row is saved.
- Vehicle registration uniqueness ignores soft-deleted trucks, matching manual create.

### Security and isolation

- Quick Bilty Search stays company + branch scoped, excludes soft-deleted LRs, and opens an auto-selected LR only inside the same tenant.
- Invoice and challan matching require the corresponding view permissions.
- Related vehicle, party, invoice, and challan hits skip deleted rows.
- Search query length is capped at 100 characters (HTTP 422).
- Bulk upload continues to require master create permission and reuses domain create services.

### Performance and UI

- Added `lorry_receipts_company_branch_lr_number_idx`.
- Search UI: `maxLength` 100, 250ms debounce, Searching status, match hints, empty prompt hidden while typing, keyboard list navigation.

### Financial integrity

- General expense create posts one Payment voucher; update reverses then re-posts; soft delete reverses.
- Trip expenses remain a separate posting purpose.
- Report and page totals use `DecimalMoney`.

### Test clock

After 18:30 UTC the company calendar date in Asia/Kolkata is the next day. Three tests filtered or dated records with UTC `now()` and failed. They now use the company business date. Assertions were not weakened.

---

## 7. Preserved development functionality

| Capability                                    | Status after integration                                       |
| --------------------------------------------- | -------------------------------------------------------------- |
| Simplified single-file ULIP (`UlipService`)   | Untouched by the four merges                                   |
| GST and MCA integrations                      | Untouched                                                      |
| ULIP feature visibility and AWS proxy support | Untouched                                                      |
| Broker, OwnFleet and Partload workflows       | Search/overview added; operational flows retained              |
| Configurable print formats                    | `main` print corrections kept with development fallbacks       |
| GST and TDS calculations                      | Untouched                                                      |
| Unified Party Master                          | Bulk upload reuses Party create                                |
| Searchable select components                  | Untouched                                                      |
| Company and branch permissions                | Search, expenses, and upload remain permission-gated           |
| Soft-delete-aware uniqueness                  | Present; vehicle bulk/create now honour active-only uniqueness |
| Accounting safeguards                         | General expense posting uses existing poster + purpose guard   |
| LC Number, LC Date, Seal Number               | Present on LR 8 demo record and print paths                    |

---

## 8. Legacy verification

Sibling `_legacy_refs` were read and not modified:

- OwnFleet Quick Search: trip-number lookup. Nexus uses unified LR search plus authorized related fields.
- Partload Quick Search: bilty-number lookup. Nexus uses the same unified surface.
- OwnFleet monthly / general expenses: no bank-cash posting in the inspected legacy screens. Nexus posts Dr General Business Expenses / Cr cash-bank per approved v1.
- Party / Station / Truck masters: bulk templates follow current Nexus required/optional fields and create-service validation rather than legacy upload architecture.

Where Nexus requirements differ from legacy behaviour, Nexus requirements were followed.

---

## 9. Regression testing

Disposable databases only. Host Postgres `5432` parallel worker databases are not owned by the test role, so Pest used Docker Postgres 18 on `5434`. MySQL used Docker MySQL 8.4 on `3307`. Parallel Pest used automatic process detection (`php artisan test --parallel`) with no hardcoded process count. Playwright used the project `workers: 1` setting.

| Check                                                             | Result                                                               |
| ----------------------------------------------------------------- | -------------------------------------------------------------------- |
| Laravel Pint `--test`                                             | Passed                                                               |
| Larastan / PHPStan                                                | Passed, 0 errors                                                     |
| PostgreSQL parallel Pest                                          | 2374 tests, 2371 passed, 3 skipped, 25946 assertions                 |
| PostgreSQL financial concurrency                                  | 19/19                                                                |
| MySQL CI slices + merged modules + LegacyParity 532 + concurrency | Passed after company-date test fix; OwnFleetAssets 42/42             |
| Fresh Postgres migrate + seed + idempotent reseed                 | Passed, including `2026_12_19_133454_add_quick_bilty_search_indexes` |
| Existing Postgres schema upgrade                                  | `Nothing to migrate`                                                 |
| Fresh MySQL migrate + seed + TDS reseed                           | Passed                                                               |
| Existing MySQL schema upgrade                                     | `Nothing to migrate`                                                 |
| `npm run check`                                                   | 1110 files formatted; 664 files lint-clean                           |
| `npm run types:check`                                             | Passed                                                               |
| `npm run build`                                                   | Passed                                                               |
| Playwright smoke                                                  | 4/4                                                                  |
| Playwright Direct Payment                                         | 5/5                                                                  |
| Playwright Support                                                | 10/10                                                                |
| Playwright Phase 10 fleet smoke                                   | 1/1                                                                  |
| Playwright Phase 10 fleet transactions                            | 5/5                                                                  |
| Playwright Partload                                               | 10/10                                                                |
| `npm audit --audit-level=high`                                    | 0 vulnerabilities                                                    |
| `composer audit`                                                  | No advisories                                                        |

Browser QA on the disposable demo workspace verified Quick Bilty Search (max length, vehicle hits, empty state), general expense cash-account validation, party bulk-upload dialog, and LC / Seal / OwnFleet print content.

---

## 10. Pending issues

1. Agent did not push. GitHub Actions on `development` cannot run until the Product Owner pushes.
2. Open PRs #20 and #21 remain open until the Product Owner closes them.
3. General expense v1 has no category master and no due/credit payable, matching the approved slice.
4. Bulk upload commits successful rows and reports failed rows; it is not a single all-or-nothing file transaction.
5. Broker report default date range still uses server `now()` rather than `CompanyBusinessClock`. Explicit company-date filters work; default-range parity after 18:30 UTC is a residual product follow-up.
6. An earlier session command ran `migrate:fresh` against the local default database and wiped application data. Schema was later remigrated. Restore remains a Product Owner decision. Subsequent verification used disposable `5434` / `3307` only.
7. Classic Broker LR print still does not surface LC / Seal; Standard / OwnFleet print paths do.

---

## 11. Commit SHAs

Merge spine:

| SHA                                        | Message                                                                         |
| ------------------------------------------ | ------------------------------------------------------------------------------- |
| `7035609ff59b568e7ed6293d156d2b0c8dc22d47` | Pre-merge `development`                                                         |
| `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a` | `main` (unchanged)                                                              |
| `eb53991deb4f42d292229fe64074333f8414750e` | merge: integrate main production fixes into development                         |
| `3f0486c2795ecf2caef705cb28717343fbc8fa28` | merge: integrate general_expense into development                               |
| `211f0a232e9f6141fadf9c17379a0799c62a34bd` | merge: integrate quick_search into development                                  |
| `0552d273c12ea5fe73140c6efa3b7a8b4a1aa25d` | merge: integrate bulk_upload into development                                   |
| `de544c2c37b1ae3c78ba9f4b697c6f89548e7a48` | fix(ownfleet): require matching cash or bank accounts for general expenses      |
| `4335090e050e84e6fb9257942906bdc9cde09cbb` | fix(master): keep bulk upload uniqueness and city creation aligned with create  |
| `64fec49f56b2017626f1523e2995041ed8a49b5a` | fix(search): isolate Quick Bilty related matching and add a lookup index        |
| `377cccc3c3e57046653cf8d5de56a6f930e1ed7b` | fix(ui): debounce Quick Bilty search and show match states                      |
| `0b45edd9fd11f1a50917e1c3ddc0ea72834611fb` | test: cover merged expense, search, bulk upload, and company-date windows       |
| `9b730f4aad664d65ea97041d5a946331cfed041e` | docs: record development integration of main, expenses, search, and bulk upload |

---

## 12. Final local status

- Local branch: `development`
- Local tip: `9b730f4aad664d65ea97041d5a946331cfed041e`
- `origin/development` remains `7035609f` until the Product Owner pushes.
- `main` / `origin/main`: `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a`
- Source branches unchanged at the SHAs in §1.
- No push, force-push, or remote publication was performed.
