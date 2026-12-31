# RBAC Permission Matrix

**Date:** 28 December 2026  
**Branch:** `development`  
**Scope:** Implemented TruckBill Nexus permissions, default roles, seeder behaviour, and existing-installation upgrades.

This document is the operational RBAC matrix for the current application. Governing product rules remain in `docs/governing/PRD.md` §6 and `docs/governing/Rules.md`. Earlier phase matrices remain historical records. The customer matrix below supersedes the previous default RBAC matrix.

## Roles reviewed

| Role                  | Domain                 | Default grants                                                                                                                     |
| --------------------- | ---------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| Super Admin           | Internal identity flag | Unrestricted internal access. Not a Permission Master role. Last active Super Admin cannot be deactivated or demoted.              |
| Admin                 | Internal               | Day-to-day CRM, customer management, support, authorized subscription administration, and platform masters.                        |
| Sales Executive       | Internal               | CRM lead creation, updates, follow-ups, and permitted onboarding visibility.                                                       |
| Support Executive     | Internal               | View and reply on platform support tickets.                                                                                        |
| Support Manager       | Internal               | Support tickets, assignments, escalations, and reports.                                                                            |
| Support Admin         | Internal               | Complete support module administration, including configuration.                                                                   |
| Admin                 | Customer               | View, create, edit, delete, print, export, freight, accounting, reports, masters, and operational settings in authorized branches. |
| Operator              | Customer               | View, create, print, and freight. No edit, cancel, delete, or export.                                                              |
| Viewer                | Customer               | View, print, and freight. No create or mutation.                                                                                   |
| Operator – No Freight | Customer               | Operator operational grants without freight, accounting, or fleet-cost visibility.                                                 |
| Viewer – No Freight   | Customer               | Viewer grants without freight, accounting, or fleet-cost visibility.                                                               |

Customer Admin is not Company Owner. Owners receive every customer-domain permission on owned companies through `PermissionResolver`, subject to subscription entitlements and business rules. Branch users receive only the permissions of their active branch role.

## Catalogue

| Domain   | Registered codes |
| -------- | ---------------: |
| Customer |              117 |
| Internal |               44 |
| Total    |              161 |

Every `PermissionCodes` constant is registered by `RbacSeeder`.

### Sensitive permissions that stay explicit

These remain registered and are not assigned to a default customer role:

- `lr.number.adjust`
- `branch.accounting.approve`
- `branch.accounting.reverse`
- `fleet.financial.approve`

Customer Admin receives operational Delete permissions by default. Delete still requires the matching Delete permission, module dependency checks, mandatory remarks, and audit logging. Role names never grant Delete at runtime.

Sending WhatsApp documents requires `communications.whatsapp.send` and the owner's authorization for that user. `communications.whatsapp.history` shows WhatsApp messages on documents.

Financial statements require `branch.accounting.view_financial` and freight visibility. Customer Admin receives `branch.accounting.view_financial` as part of accounting administration.

### Internal permissions that stay restricted

Super Admin may still customize internal role permissions. Default Internal Admin does **not** receive:

- Internal user create, edit, or lifecycle management
- Direct subscription payment verification
- RBAC / system settings management
- ULIP configuration
- WhatsApp settings and template mapping (`internal.whatsapp.manage`)
- Audit export
- Promo-code management

Internal roles cannot receive customer-domain permissions. Customer roles cannot receive internal-domain permissions.

## Customer action matrix

| Action                      | Admin                           | Operator | Viewer | Operator – No Freight | Viewer – No Freight |
| --------------------------- | ------------------------------- | -------- | ------ | --------------------- | ------------------- |
| View                        | Yes                             | Yes      | Yes    | Yes                   | Yes                 |
| Create                      | Yes                             | Yes      | No     | Yes                   | No                  |
| Edit                        | Yes                             | No       | No     | No                    | No                  |
| Delete                      | Yes                             | No       | No     | No                    | No                  |
| Cancel                      | Yes, with business restrictions | No       | No     | No                    | No                  |
| Print                       | Yes                             | Yes      | Yes    | Yes*                  | Yes*                |
| Export                      | Yes                             | No       | No     | No                    | No                  |
| View freight                | Yes                             | Yes      | Yes    | No                    | No                  |
| Manage operational settings | Yes                             | No       | No     | No                    | No                  |
| Financial approval          | Explicit only                   | No       | No     | No                    | No                  |
| Accounting reversal         | Explicit only                   | No       | No     | No                    | No                  |
| View financial statements   | Yes                             | No       | No     | No                    | No                  |

\*Print without restricted freight information.

Default grant counts after this correction:

| Role                           | Grants |
| ------------------------------ | -----: |
| `customer.admin`               |    113 |
| `customer.operator`            |     68 |
| `customer.viewer`              |     34 |
| `customer.operator_no_freight` |     63 |
| `customer.viewer_no_freight`   |     30 |
| `internal.admin`               |     35 |
| `internal.sales_executive`     |      4 |
| `internal.support_executive`   |      2 |
| `internal.support_manager`     |      5 |
| `internal.support_admin`       |      6 |

Operator create-like operational actions include enquiry assign/convert, quotation select/broadcast, trip dispatch/complete, challan dispatch, delivery memo/POD management, adjustment and payment recording, and inventory purchase/issue/transfer. These are operational workflow actions, not general edit or delete. Edit, cancel, delete, export, voucher status/bulk, stock adjustment, and settings management stay off Operator.

## Module coverage

Default grants follow the action matrix for implemented modules:

- FTL / Broker: enquiry, quotation, bilty, lorry hire, vouchers, memo/POD, linked bilties, book balance, invoices, payments, reports
- OwnFleet: bilty, trips, dispatch/completion, trip expenses through trip permissions, general expenses, invoices, payments, reports
- Partload: bilty, loading/inward/challan/main challan, delivery receipt, pending delivery/forwarding, in-transit, invoices, reports
- Fleet and assets: documents, tyres, batteries, maintenance, job cards, stores, inventory, purchases, transfers, fleet expenses, fleet reports
- Accounting: workspace view, voucher create, reports, ledger management, Tally export, and financial statements for Admin. Approval and reversal remain explicit
- Masters and settings: masters currently authorize through platform view/create/edit/delete. `masters.*` codes are registered and assigned by action, while runtime master checks still use the platform codes
- Support tickets: customer support view/create/reply follow the role matrix
- Reports: `reports.view` is a default view grant. `reports.export` and `platform.operations.export` are Admin export grants
- CRM, Support, Dashboard, ULIP, Bulk Upload, Print, and Export continue to enforce the matching permission on the server

## Owner Panel and Branch Panel

Session-based panel separation is unchanged.

- Owner Panel access is the Company Owner designation, not the customer Admin role.
- Branch Panel operational actions require an active branch session, an active membership and assignment, an active role, and the matching permission.
- Deactivated branches, roles, memberships, and assignments do not authorize access.
- Subscription entitlements and enabled modules still gate navigation and mutation.
- Cross-company and unassigned-branch access remains denied.
- Operator and Viewer restrictions apply to direct HTTP requests.

## No-Freight restrictions

`platform.operations.view_freight` is the freight visibility permission. No-Freight default roles do not receive it.

Backend redaction, not CSS-only hiding, is required on list, view, search, dashboard, print, PDF, report, export, and Inertia/API payloads. Operator – No Freight can still create operational records. Amounts they type on an authorized entry form are data entry; stored freight is redacted on later reads.

Accounting screens stay unavailable to No-Freight roles because accounting requires freight visibility.

## Roles & Permissions register

The register displays the count of active, non-deactivated permission assignments whose permission records are also active. Default roles show their approved description. A default role with no grant history is marked **Needs initialization**.

## Seeder execution and upgrade

Fresh installation:

```bash
php artisan db:seed --class=RbacSeeder
```

Safe to repeat. Repeated execution does not create duplicate permissions or roles, change IDs, delete custom roles, or change user-role assignments. Unmodified or uninitialized system roles are repaired to the approved matrix. Customized roles, including roles whose grants were deliberately revoked, are left unchanged.

Existing installations should register any new catalogue rows, then review and apply:

```bash
php artisan db:seed --class=RbacSeeder
php artisan rbac:upgrade-default-roles
php artisan rbac:upgrade-default-roles --apply
```

The dry run reports current permission count, expected permission count, missing permissions, unexpected permissions, roles requiring initialization, and customized roles requiring review.

The upgrade command recognizes:

- the historical platform-and-support baseline
- the previous implemented module matrix, which withheld Customer Admin Delete
- previously unconfigured Internal Admin and Sales Executive roles with no grant history

Reset one system role to the approved defaults without recreating user assignments:

```bash
php artisan rbac:upgrade-default-roles --reset=customer.admin
php artisan rbac:upgrade-default-roles --reset=customer.admin --apply
```

Do not run destructive migrate or seed commands against production or the developer database `nexus`.

## Production commands after deployment

```bash
php artisan db:seed --class=RbacSeeder
php artisan rbac:upgrade-default-roles
php artisan rbac:upgrade-default-roles --apply
```

Review any customized roles reported by the dry run before using `--reset=<slug> --apply`.

## Developer instructions for a new permission

1. Add a stable code to `PermissionCodes` and the matching catalogue method.
2. Register the name, description, module, and submodule in `RbacSeeder`.
3. Add the code to `DefaultRolePermissionMatrix` only when the role matrix allows that action. Keep numbering adjustment, accounting approval/reversal, and fleet financial approval explicit.
4. Enforce the code on the server. Hide or disable the corresponding UI from the same server permission payload.
5. Redact freight and financial amounts in the backend when the actor lacks freight visibility.
6. Add Pest coverage for grant, denial, and reseed safety.
7. Update this matrix.

Do not add a second RBAC architecture, hardcoded role-name checks, or a new package.

## Test verification

Disposable databases only. Developer database `nexus` on port 5432 was not migrated or seeded.

| Run                                                                                              | Result                                       |
| ------------------------------------------------------------------------------------------------ | -------------------------------------------- |
| PostgreSQL `:5433` `tests/Feature/Rbac`                                                          | 45 passed                                    |
| PostgreSQL `:5433` Permission Master, DatabaseSeeder, Phase 4/5, financial statements, catalogue | 57 passed                                    |
| PostgreSQL `:5433` related admin CRM/subscription and OwnFleet RBAC parity                       | 197 passed after promo-view assertion update |

Covered behaviours include catalogue registration, default grants, Internal Admin and Sales Executive defaults, Customer Admin CRUD, Operator/Viewer denials, No-Freight restrictions, uninitialized-role repair, previous-matrix upgrade, customized-role preservation, reset without recreating assignments, register counts, reseed idempotency, cache invalidation, and tenant isolation.

## Remaining decisions

- Whether `masters.*` should replace platform codes for master screens. Runtime checks still use platform permissions.
- Remaining secondary financial payloads should continue to use `FreightAmountPresentation` whenever a new screen is added.
- Local demo custom roles in `LocalDemoWorkspaceSeeder` are fixtures, not production defaults.
