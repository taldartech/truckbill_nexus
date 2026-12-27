# RBAC Permission Matrix

**Date:** 27 December 2026  
**Branch:** `development`  
**Scope:** Implemented TruckBill Nexus permissions, default roles, seeder behaviour, and authorization corrections.

This document is the operational RBAC matrix for the current application. Governing product rules remain in `docs/governing/PRD.md` §6 and `docs/governing/Rules.md`. Earlier phase matrices remain historical records.

## Roles reviewed

| Role                  | Domain                 | Default grants                                                                                                                                    |
| --------------------- | ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------- |
| Super Admin           | Internal identity flag | Unrestricted internal access. Not a Permission Master role. Last active Super Admin cannot be deactivated or demoted.                             |
| Admin                 | Internal               | Configurable. Seeds with no permissions.                                                                                                          |
| Sales Executive       | Internal               | Configurable. Seeds with no permissions. CRM and onboarding grants are recommended, not automatic.                                                |
| Support Executive     | Internal               | View and reply on platform support tickets.                                                                                                       |
| Support Manager       | Internal               | Support executive grants plus assign, manage, and reports.                                                                                        |
| Support Admin         | Internal               | Support manager grants plus configuration.                                                                                                        |
| Admin                 | Customer               | Operational view, create, edit, cancel, print, export, freight, and operational settings. Delete and sensitive financial approvals stay explicit. |
| Operator              | Customer               | View, create, print, and freight. No edit, cancel, delete, or export.                                                                             |
| Viewer                | Customer               | View, print, and freight. No create or mutation.                                                                                                  |
| Operator – No Freight | Customer               | Operator operational grants without freight, accounting, or fleet-cost visibility.                                                                |
| Viewer – No Freight   | Customer               | Viewer grants without freight, accounting, or fleet-cost visibility.                                                                              |

Customer Admin is not Company Owner. Owners receive every customer-domain permission on owned companies through `PermissionResolver`, subject to subscription entitlements and business rules. Branch users receive only the permissions of their active branch role.

## Catalogue

| Domain   | Registered codes |
| -------- | ---------------: |
| Customer |              117 |
| Internal |               44 |
| Total    |              161 |

Every `PermissionCodes` constant is registered by `RbacSeeder`. No permission code checked by the application was missing from the catalogue.

### Explicit-only sensitive permissions

These are registered and never assigned to a default customer role:

- Delete codes, including `platform.operations.delete`, `enquiry.delete`, `lr.delete`, `trip.delete`, `general_expense.delete`, `invoice.delete`, and `partload.delivery_receipt.delete`
- `lr.number.adjust`
- `branch.accounting.approve`
- `branch.accounting.reverse`
- `branch.accounting.view_financial`
- `fleet.financial.approve`

Financial statements also require `platform.operations.view_freight`. Accounting navigation already requires freight visibility.

### Internal permissions that stay unassigned by default

Internal Admin and Sales Executive remain configurable. Super Admin must grant these explicitly:

- CRM: `internal.crm.view`, `internal.crm.create`, `internal.crm.edit`, `internal.crm.manage`
- Onboarding: `internal.onboarding.view`, `internal.onboarding.manage`
- Users, GST, TDS, platform masters, subscription billing, direct-payment verification, promo management, RBAC settings, audit, and ULIP administration

Recommended Sales Executive grants, for authorized review only: CRM view/create/edit and onboarding view. Do not auto-grant payment verification, platform configuration, RBAC management, ULIP administration, or audit export.

Internal roles cannot receive customer-domain permissions. Customer roles cannot receive internal-domain permissions.

## Customer action matrix

| Action                      | Admin                           | Operator | Viewer | Operator – No Freight | Viewer – No Freight |
| --------------------------- | ------------------------------- | -------- | ------ | --------------------- | ------------------- |
| View                        | Yes                             | Yes      | Yes    | Yes                   | Yes                 |
| Create                      | Yes                             | Yes      | No     | Yes                   | No                  |
| Edit                        | Yes                             | No       | No     | No                    | No                  |
| Delete                      | Explicit only                   | No       | No     | No                    | No                  |
| Cancel                      | Yes, with business restrictions | No       | No     | No                    | No                  |
| Print                       | Yes                             | Yes      | Yes    | Yes                   | Yes                 |
| Export                      | Yes                             | No       | No     | No                    | No                  |
| View freight                | Yes                             | Yes      | Yes    | No                    | No                  |
| Manage operational settings | Yes                             | No       | No     | No                    | No                  |
| Financial approval          | Explicit only                   | No       | No     | No                    | No                  |
| Accounting reversal         | Explicit only                   | No       | No     | No                    | No                  |
| View financial statements   | Explicit only                   | No       | No     | No                    | No                  |

Default grant counts after this review:

| Role                           | Grants |
| ------------------------------ | -----: |
| `customer.admin`               |    105 |
| `customer.operator`            |     68 |
| `customer.viewer`              |     34 |
| `customer.operator_no_freight` |     63 |
| `customer.viewer_no_freight`   |     30 |

Operator create-like operational actions include enquiry assign/convert, quotation select/broadcast, trip dispatch/complete, challan dispatch, delivery management, and inventory purchase/issue/transfer. Edit, cancel, delete, export, voucher status/bulk, stock adjustment, and settings management stay off Operator.

## Module coverage

Default grants follow the action matrix for implemented modules:

- FTL / Broker: enquiry, quotation, bilty, lorry hire, vouchers, memo/POD, linked bilties, book balance, invoices, payments, reports
- OwnFleet: bilty, trips, dispatch/completion, trip expenses through trip permissions, general expenses, invoices, payments, reports
- Partload: bilty, loading/inward/challan/main challan, delivery receipt, pending delivery/forwarding, in-transit, invoices, reports
- Fleet and assets: documents, tyres, batteries, maintenance, job cards, stores, inventory, purchases, transfers, adjustments, fleet expenses, fleet reports
- Accounting: workspace view, voucher create, reports, ledger management for Admin, Tally export for Admin. Approval, reversal, and financial statements remain explicit
- Masters and settings: masters currently authorize through platform view/create/edit/delete. `masters.*` codes are registered and assigned by action, while runtime master checks still use the platform codes
- Support tickets: customer support view/create/reply follow the role matrix
- Reports: `reports.view` is a default view grant. `reports.export` and `platform.operations.export` are Admin export grants. Report export endpoints now require an export permission

## Owner Panel and Branch Panel

Session-based panel separation is unchanged.

- Owner Panel access is the Company Owner designation, not the customer Admin role.
- Branch Panel operational actions require an active branch session, an active membership and assignment, an active role, and the matching permission.
- Deactivated branches, roles, memberships, and assignments do not authorize access.
- Subscription entitlements and enabled modules still gate navigation and mutation.
- Cross-company and unassigned-branch access remains denied.

## No-Freight restrictions

`platform.operations.view_freight` is the freight visibility permission. No-Freight default roles do not receive it.

Backend redaction, not CSS-only hiding, is required on list, view, search, dashboard, print, PDF, report, export, and Inertia/API payloads. This review closed these confirmed leaks:

- Partload inward list and show freight totals and line freight
- Partload stationery PDF ignored the actor and trusted a client `hide_freight` flag
- Lorry hire register sorting by freight or outstanding amount
- Trip profit payload `total_expenses`
- Partload inward edit payloads
- Quick Bilty lifecycle transporter-freight detail
- Job card unit cost and labour amounts

Existing redaction on bilty, invoice, print, dashboard, and profitability reports remains in place. Operator – No Freight can still create operational records. Amounts they type on an authorized entry form are data entry; stored freight is redacted on later reads.

Accounting screens stay unavailable to No-Freight roles because accounting requires freight visibility.

## Issues found and corrections

| Issue                                                                                                                  | Correction                                                                                                                     |
| ---------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------ |
| Default customer roles received only platform and support codes, so module screens were unusable after a fresh install | Fresh default roles now receive the implemented module matrix                                                                  |
| `RbacSeeder` used record counts as a baseline and re-inserted missing default grants on every run                      | Reseed registers catalogue rows and assigns defaults only when the default role is created                                     |
| Reseed could restore a revoked grant because uniqueness is active-only                                                 | Existing role assignments are left unchanged, including deactivated pivots                                                     |
| Seeder did not invalidate the permission cache                                                                         | A real default-grant insert bumps the global permission generation                                                             |
| Invoice soft-delete authorized cancel                                                                                  | Soft-delete now requires the workflow delete permission. Broker invoice delete uses explicit `platform.operations.delete`      |
| Partload inward delete authorized create                                                                               | Delete now requires `platform.operations.delete`                                                                               |
| Operational report exports reused view permission                                                                      | Broker, OwnFleet, Partload, accounting, and general-expense exports require an export permission                               |
| GST, TDS, and State/City admin screens accepted any internal identity                                                  | Screens and mutations now require the matching internal permission. Super Admin still bypasses Permission Master               |
| GST/TDS services checked customer `platform.operations.manage_settings`                                                | Mutations now check the internal GST/TDS permission                                                                            |
| Party default charges were gated by the `customer.admin` role slug                                                     | Charges now require Company Owner or `platform.operations.manage_settings`                                                     |
| Report export buttons remained visible to roles that the server now refuses                                            | Broker, OwnFleet, Partload, general-expense, and accounting screens hide export actions unless the actor has export permission |

Unused or weakly enforced codes remain registered: `masters.*` runtime checks still use platform codes; `platform.operations.print` and `platform.operations.cancel` are catalogue actions while many screens authorize print through the module view/print code; `internal.users.edit` is registered for configurable assignment.

Internal Admin still receives CRM access through the existing Internal Admin role policy in CRM screens. That access is not converted into automatic Permission Master grants.

## Seeder execution and upgrade

Fresh installation:

```bash
php artisan db:seed --class=RbacSeeder
```

Safe to repeat. Repeated execution does not create duplicate permissions or roles, change IDs, delete custom roles, change user-role assignments, restore revoked grants, reactivate deactivated permissions or roles, or overwrite customized default-role grants.

Existing installations that still have the historical platform-and-support baseline are **not** upgraded by ordinary reseed. Review first:

```bash
php artisan rbac:upgrade-default-roles
```

Apply only to default roles whose active grants still exactly match that legacy baseline:

```bash
php artisan rbac:upgrade-default-roles --apply
```

Roles that differ from both the legacy baseline and the current matrix are reported and left unchanged. Newly introduced permission codes are registered on reseed and are not silently granted to existing roles.

Do not run destructive migrate or seed commands against production or the developer database `nexus`.

## Developer instructions for a new permission

1. Add a stable code to `PermissionCodes` and the matching catalogue method.
2. Register the name, description, module, and submodule in `RbacSeeder`.
3. Add the code to `DefaultRolePermissionMatrix` only when the role matrix allows that action. Keep delete and sensitive financial permissions explicit.
4. Enforce the code on the server. Hide or disable the corresponding UI from the same server permission payload.
5. Redact freight and financial amounts in the backend when the actor lacks freight visibility.
6. Add Pest coverage for grant, denial, and reseed safety.
7. Update this matrix.

Do not add a second RBAC architecture, hardcoded role-name checks, or a new package.

## Test verification

Disposable databases only. Developer database `nexus` on port 5432 was not migrated or seeded.

| Run                                                                                 | Result                     |
| ----------------------------------------------------------------------------------- | -------------------------- |
| PostgreSQL `:5433` `tests/Feature/Rbac`                                             | 40 passed, 1937 assertions |
| PostgreSQL `:5433` no-freight, invoice delete, GST/TDS, geography, and seeder tests | 32 passed, 957 assertions  |
| MySQL `:3307` matrix and no-freight/export authorization tests                      | 12 passed, 302 assertions  |
| Pint, PHPStan, `npm run types:check`, `npm run check`, and `npm run build`          | Passed                     |

Covered behaviours include catalogue registration, default grants, custom-role preservation, reseed idempotency, revoked and deactivated persistence, viewer/operator denials, internal GST denial, domain isolation, cache generation bump on upgrade, and legacy-baseline upgrade versus customized roles.

## Remaining decisions

- Whether `masters.*` should replace platform codes for master screens. Runtime checks still use platform permissions.
- Whether Sales Executive should receive the recommended CRM and onboarding grants. They are not assigned automatically.
- Internal Admin must be granted GST, TDS, and location permissions before those screens open. Super Admin access is unchanged.
- Existing production roles that were customized, or that no longer match the legacy baseline, need authorized review before any grant is added.
- Remaining secondary financial payloads should continue to use `FreightAmountPresentation` whenever a new screen is added. Confirmed leaks found in this review were corrected at the backend.
- Local demo custom roles in `LocalDemoWorkspaceSeeder` are fixtures, not production defaults, and still grant some explicit delete and financial permissions for demonstration.
