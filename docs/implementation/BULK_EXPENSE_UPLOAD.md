# Bulk Expense Upload

**Status:** Integrated onto `development` from PR #30  
**Date:** 28 December 2026  
**Authorization:** Product Owner request for Bulk Expense Upload, simplified to Fuel and FASTag.

## Scope delivered

- Branch screen `/expense-imports` with compact **Fuel** and **FASTag** cards, each with **Upload file** and **Template** actions. The chosen card sets the expense category. **Back** sits on the right of the green header.
- CSV, XLS and XLSX statements always open on the **Match columns** step with the recognised columns preselected. Fuel requires a **Fuel date**. FASTag requires **Date from** and **Date to**, and the end date cannot be more than 7 days after the start date. **Preview rows** builds the preview. **Back** returns from the preview to **Match columns** before any row is imported, and from **Match columns** to the upload screen.
- Preview shows Ready, Invalid, Unmatched, Duplicate, Possible duplicate, Failed and Imported rows with row-level messages that name the file row. Rows are corrected in place. Search appears for files with more than 10 rows.
- Commit creates trip expenses through `TripExpenseService::add()`, which posts the existing accounting vouchers. Remaining rows of a batch can be imported later.

## Templates

| Kind   | Mandatory                           | Optional                                                       |
| ------ | ----------------------------------- | -------------------------------------------------------------- |
| Fuel   | Date & Time, Vehicle Number         | Litres, Rate, Amount, Transaction ID, Fuel Station, Vendor Due |
| FASTag | Date & Time, Vehicle Number, Amount | Transaction ID, Toll Plaza                                     |

Fuel needs Amount, or both Litres and Rate. When two of the three are given, the third is calculated. A provided Amount is kept as billed. The downloaded workbook contains the data sheet only.

## Automation

- **Provider statements:** header rows are found below statement preambles; common fuel-card and FASTag column names are recognised; totals, balances, recharges, credits, refunds, failed transactions and zero or negative amounts are ignored. Single-vehicle statements take the vehicle from the preamble. Mappings are reused for later files with identical headers.
- **Dates:** DD/MM/YYYY by default; MM/DD/YYYY is used when the file proves it. Preview keeps only the chosen fuel date or FASTag date range. Rows on other dates are counted separately and are not shown.
- **File size:** uploads are limited to 10 MB. The statement is read up to 10,000 sheet rows, including skipped zero-amount lines. Preview is rejected when more than 2,000 expense rows remain after skipped rows and other dates are removed.
- **Vehicles:** full registration, unique last four digits, or a masked registration.
- **Trips:** eligible trips follow the `TripExpenseService` date window. Overlaps are narrowed by departure and arrival time, then expected end date, then active status. Remaining ambiguity is resolved by the user in the preview.
- **Payment:** one optional **Paid from** account per upload, suggested from the previous upload of the same kind or a matching account name. The payment mode follows the account kind.
- **Vendor (Fuel):** vendors are the branch-visible pump vendors, general vendors and transporters. A Fuel Station matching a vendor name, ignoring case and extra spaces, is linked to that vendor. A blank Fuel Station uses the optional **Default fuel pump** chosen for the upload. Editing a row replaces its Fuel Station with a vendor chosen from a searchable list.
- **Vendor Due (Fuel):** `Yes` records the expense as credit payable to the row's vendor and posts the existing Purchase voucher against Vendor Payables. `No` or blank records it as paid from the **Paid from** account. `Yes` without a linked vendor, or any other value, marks the row invalid.
- **Remarks:** location, time and transaction ID.

## After import

- Editing a diesel expense keeps its stored amount while litres and rate stay unchanged. Changing either recalculates the amount.
- Imported rows are labelled **Edited** when the expense amount, date, vendor or vendor-due status later changes, and **Deleted** when the expense is removed.
- A **Deleted** row can be selected and imported again from the same upload. It returns to **Imported** once that transaction is imported again, from this upload or a later one.
- Upload history shows the current total beside the imported total when they differ.
- **Manage Expenses** stays available on delivered and invoiced OwnFleet bilties. Cancelled trips remain locked and are excluded from bulk matching.

## Duplicates

- Transaction ID is unique per company and kind.
- Without an ID, vehicle, date/time and amount identify the transaction. Overlaps between files with and without IDs are also caught.
- A manually entered expense with the same trip, date, category and amount marks the row as a possible duplicate. It is imported only when explicitly selected.
- A transaction that was already imported is shown as **Imported** and cannot be edited. Repeats within the same file stay **Duplicate**.
- A fingerprint is released when its expense has been deleted.

## Entitlement / RBAC

| Item            | Value                                                      |
| --------------- | ---------------------------------------------------------- |
| Capability      | `ownfleet.trip_expenses`                                   |
| Nav             | `bulk_expense_upload`                                      |
| Permissions     | `TRIP_VIEW` to open, `TRIP_EDIT` to import                 |
| Freight amounts | Amount and rate follow `platform.operations.view_freight`  |
| Business dates  | `CompanyBusinessClock` / company timezone                  |
| Panel context   | Session branch workspace, same as other Branch Panel pages |

## Key paths

- Domain: `app/Domains/OwnFleet/ExpenseImport/`
- HTTP: `app/Http/Controllers/Branch/ExpenseImportController.php`
- UI: `resources/js/pages/branch/expenses/bulk-upload.tsx`, `resources/js/components/ownfleet/expense-import/`
- Schema: `database/migrations/2026_12_23_163000_create_expense_import_tables.php`
- Tests: `tests/Feature/OwnFleet/BulkExpenseUploadTest.php`, `tests/Unit/ExpenseValueNormalizerTest.php`, `tests/Unit/ExpenseColumnMapperTest.php`

## Notes

1. Preview never creates financial records. Commit revalidates rows, then writes each expense, its fingerprint and the row status in one transaction.
2. `TripExpenseService::add(..., keepStatementAmount: true)` is used only by bulk import, so new manual diesel expenses keep calculating amount from litres × rate.
3. Only Fuel and FASTag batches are created.
4. Spreadsheet reading uses existing Zip/CSV/OLE helpers. No new Composer package was added. Expense statements may contain up to 10,000 sheet rows so skipped zero-amount lines can pass the previous 5,000-row master-import cutoff.
5. More than 50 selected rows are committed on the existing queue. Preview rows, duplicate checks and selected-row updates run in chunks of 500.

## Verification

```bash
php artisan test --compact tests/Unit/ExpenseValueNormalizerTest.php tests/Unit/ExpenseColumnMapperTest.php
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=<isolated_test_db> \
  DB_USERNAME=root DB_PASSWORD= \
  php artisan test --compact tests/Feature/OwnFleet/BulkExpenseUploadTest.php
```
