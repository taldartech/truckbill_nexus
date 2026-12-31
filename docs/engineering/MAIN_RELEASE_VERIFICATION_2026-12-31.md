# Main branch release verification — 31 December 2026

Local integration of PR #33 (`celender_fix`) and `development` into `main`. GitHub CI is not claimed until the Product Owner pushes. No push was performed.

## Integration

- Integration branch: `release/main-2026-12-31`, created from local `main` `0fa6d608`.
- PR #33 merged first (`3d1bf3e2`), then `development` (`71732ff3`).
- Merge conflicts: `docs/engineering/IMPLEMENTATION_LOG.md`, `resources/js/components/date-range-filter-fields.tsx`, `resources/js/components/ui/input.tsx`.
- Conflict resolution kept development file-input highlighting and wrapping filters, plus PR #33 calendar visibility and date-range `to_date` naming.

## Corrections

- Date and datetime inputs keep calendar icons and values visible with overflow-safe minimum widths.
- Shared `DateRangeFilterFields` keeps From/To side by side from `sm` up and wraps on phones. Bilty Register and fleet document expiry filters use that control.
- Security: `vite-plus` 1.12.0, Vite core 8.4.5000, `ws` 8.23.4. Composer patched transitive packages only.
- Print Larastan: nullable invoice lines without Bilties, signature pixel reads, and unreachable print conditions. No PHPStan ignore rules.

## Local verification

- `npm audit --audit-level=high`: 0 vulnerabilities.
- `composer audit --no-dev`: no advisories.
- `npm run check`, `npm run types:check`, `npm run build`, Pint, and Larastan: passed.
- Targeted Pest on PostgreSQL `:5433`: FTL invoices, bulk expense upload, WhatsApp messaging, RBAC matrix, Super Admin migration, Internal Users, CRM access and legacy-lead command tests, and print/PDF suites, including custom invoice lines without a Bilty.
- Browser: Create Custom Invoice, FTL Create Invoice, Bilty Register, Archived Bilties, Owner dashboard custom dates, CRM follow-up datetime, Internal User edit, and party bulk-upload file input. Viewports included 1440, 1280, and 390 widths.

## Production database

- Run forward `php artisan migrate` so existing Super Admins receive `internal.super_admin` and `users.is_super_admin` is dropped after assignment.
- Preserve users, credentials, permissions, and CRM assignments. Seeders remain idempotent.
- Do not run destructive migrate/seed commands. Do not re-run `crm:migrate-legacy-leads`.
- Local existing database `nexus` already has the Super Admin role migration applied: no `is_super_admin` column, one Super Admin role, one assignment, 12 users, 5 CRM leads, no pending migrations.

## Remaining gate

GitHub Actions on `main` after the Product Owner push. Local `main` is prepared for that push.
