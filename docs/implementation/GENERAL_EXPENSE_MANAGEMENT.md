# General Expense Management

**Status:** Implemented (local)  
**Date:** 19 December 2026  
**Authorization:** Product Owner `/goal` request for General Expense Management (overrides Pre-Phase 11 feature freeze for this named slice).

## Scope delivered

- Branch CRUD for general expenses **not** linked to Trip or Truck (`general_expenses`).
- Fields: Expense Date, Amount, Payment Mode, Bank/Cash Account, Paid To (optional, max 20), Remarks.
- Index filters: Date Range and Payment Mode. Default range is today plus the previous 6 days. Page-based entry count and total use `DecimalMoney` rather than floating-point sums. Report Paid To search is case-insensitive.
- General Expense Report: From/To, Payment Mode, Bank, Paid To search; metric cards for entries and expenses total; columns Date, Mode, Bank, Paid To, Amount, Remark; Excel export of the filtered rows.
- Soft delete + audit (`AuditedTransaction` / `AuditWriter`).
- Accounting: Payment voucher Dr **General Business Expenses** (Indirect Expenses) / Cr bank-cash GL; `posting_purpose` = `general_expense`. Appears in P&L / Day Book / Cash-Bank Book when Accounting is active.
- Trip expenses remain OwnFleet-base and unchanged.

## Entitlement / RBAC

| Item        | Value                                        |
| ----------- | -------------------------------------------- |
| Capability  | `ownfleet.general_expenses`                  |
| Module      | OwnFleet (no add-on)                         |
| Permissions | `general_expense.view\|create\|edit\|delete` |

## Assumptions (documented)

1. Commercial gate is the OwnFleet module. Advanced Expense is not required.
2. General expenses have no expense-type master or type field.
3. v1 requires a paid mode plus a visible bank/cash account. Cash mode requires a cash account. Non-cash modes other than Other require a bank account. Paid To is optional. No vendor credit payable.
4. All general expenses map to a single Indirect Expenses ledger: **General Business Expenses**.
5. Expense Summary report (governing list) remains a separate Phase 11 report backlog item; this slice includes a dedicated General Expense Report.

## Key paths

- Service: `app/Domains/OwnFleet/GeneralExpense/GeneralExpenseService.php`
- HTTP: `app/Http/Controllers/Branch/GeneralExpenseController.php`
- UI: `resources/js/pages/branch/general-expenses/{index,form,report}.tsx`
- Schema: `database/migrations/2026_12_17_150000_create_general_expenses_table.php`
- Tests: `tests/Feature/OwnFleet/GeneralExpenseTest.php`
- Demo: Company A has OwnFleet; one Office Rent fixture

## Verification

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=<isolated_test_db> \
  DB_USERNAME=root DB_PASSWORD= \
  php artisan test --compact tests/Feature/OwnFleet/GeneralExpenseTest.php
```
