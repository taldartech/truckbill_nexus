# CRM and RBAC Enhancements

**Date:** 31 December 2026  
**Branch:** `development`  
**Scope:** Internal Portal CRM lead access, automatic lead assignment, Super Admin role migration, and Internal User editing.

Local commits:

- `1bb5fae1` `fix(crm): restrict sales executives to assigned leads`
- `0500a02b` `feat(crm): add configurable automatic lead assignment`
- `d89bcbc1` `refactor(rbac): migrate super admin privilege to protected role`
- `fce98968` `feat(identity): enable internal user editing and role management`
- `9ea6c008` `fix(rbac): update default roles and permission seeding`
- `50506d2d` `test: cover CRM assignment and internal user authorization`

## Previous implementation

- Super Admin privilege lived on `users.is_super_admin`. Ordinary Internal roles were already database-managed. Super Admin was intentionally **not** a Permission Master role.
- Sales Executives could open CRM, but lead visibility was not fully enforced as assigned-only across register, dashboard, direct URLs, ULIP MCA duplicate handling, billing lead pickers, and CRM ticket attachment.
- Lead assignment was manual. There was no Internal Portal setting for a default assignee.
- Internal Users supported create, view, deactivate, reactivate, and delete. There was no compact Edit action for name, email, role, optional password, and status.
- Last active Super Admin protection already existed on lifecycle operations, keyed off the flag.

## Issues identified

- Sales Executives could reach leads outside `assigned_to_user_id` through some CRM-adjacent surfaces.
- Duplicate and MCA existing-lead paths could disclose another executive's lead.
- Super Admin access had a second source of truth beside RBAC assignments.
- Internal administrators could not edit Internal Team users from the Users register.
- Automatic assignment of new unassigned leads was unavailable.

## Enhancements implemented

### Sales Executive assigned-lead access

`App\Domains\Crm\LeadAccess` is the backend rule:

- Super Admin, Internal Admin, and `internal.crm.manage` see and mutate all leads.
- Read-only Support Executive with CRM view keeps the existing all-lead view and cannot mutate.
- Sales Executives see, edit, note, follow up, and invite only leads assigned to them.
- Unassigned leads are hidden from Sales Executives.
- Reassignment immediately removes the previous executive's access.
- Assign or reassign remains Super Admin / Internal Admin / CRM manage.
- Converted leads can be assigned or reassigned. Lost and Disqualified leads stay blocked. Assignment does not change lead status or the linked company, subscription, invoice, or payment records.
- Delete remains Super Admin only.
- Manual CRM create assigns the logged-in creator when no executive is selected. Sales Executives still cannot assign another user.
- Duplicate detection still blocks conflicting emails. Sales Executives receive a generic duplicate or CIN conflict message, without the other lead's name or identifier.

Restrictions are applied on lead register and search, lead details, CRM dashboard statistics, follow-ups, notes, activities, onboarding invitation actions, ULIP MCA lead open/apply, subscription lead pickers, CRM ticket attachment, and direct URLs.

No dedicated CRM lead report, export, or global lead search surface exists. Lead register search is the current report surface.

Lead listing filters, including assignee and unassigned, are applied after `LeadAccess` visibility. Sales Executives cannot use query parameters to view another executive's leads or unassigned leads.

### Automatic lead assignment

Internal Portal → CRM → Settings stores one singleton row in `crm_lead_assignment_settings`.

- Automatic Lead Assignment: Enable / Disable. Default is disabled.
- Assign Leads To: searchable list of active Internal users, using the existing CRM assignee list.
- When enabled, newly captured website or webhook leads with no assignee are assigned to the configured user.
- Sources covered: website enquiry and webhook capture. Manual CRM create, including ULIP MCA add-to-lead through `LeadService::create()`, assigns the creator when no executive is selected and does not use this setting.
- An explicit authorized assignment is kept. Existing leads and legacy ETL writes are not rewritten.
- If the configured user is inactive, deleted, or no longer eligible, new website leads stay unassigned and Settings shows a warning.
- Automatic assignment is recorded as CRM activity `assigned` with `meta.automatic = true`.
- After a website or webhook lead is created and automatically assigned, the assignee also receives the existing new-lead email. Super Admin and Internal Admin recipients stay the same. If the assignee is already one of those recipients, they receive one email. Unassigned website leads keep the previous admin-only recipients. Manual CRM create still sends no new-lead email. Mail dispatch failure does not undo lead creation or assignment.
- Missing configuration or a missing table does not block lead creation.
- Round-robin, workload, and territory rules are not included.

### Super Admin as a protected system role

Super Admin is now the protected Internal system role `internal.super_admin`.

- `User::isSuperAdmin()` and `User::scopeSuperAdmins()` resolve from an active assignment of that role.
- Super Admin still bypasses ordinary permission checks, so future Internal permissions apply without reseeding the role matrix.
- The role appears in Internal Team Roles. The permissions page is read-only.
- Only another Super Admin may assign the role. Customer identities cannot receive it.
- The role cannot be modified, deactivated, or deleted.
- The last active Super Admin cannot be demoted, deactivated, or deleted.
- Inertia still exposes `auth.user.is_super_admin`, derived from the role.
- The obsolete `users.is_super_admin` column is dropped after flag holders are migrated.

### Internal User editing

Internal Portal → System Administration → Internal Users now includes Edit.

- Index columns: Name, Email, Role, Status, Actions.
- Create and Edit collect Name, Email, Role, Password, Confirm Password, and Status.
- Password is required on create and optional on edit. A blank password keeps the current hash.
- Authorized administrators can change profile and ordinary roles. Only Super Admin can promote or demote Super Admin.
- Email, password, role, or access changes revoke sessions. Role changes invalidate permission caches.
- CRM lead assignments stay with the user when profile or role changes.
- Profile, role, password, and activation changes are audited. Passwords and hashes are not exposed.
- Email uniqueness follows the existing users unique rule, including soft-deleted rows.

## Updated role and permission matrix

| Function                       | Super Admin | Internal Admin | Sales Executive |
| ------------------------------ | ----------- | -------------- | --------------- |
| View all leads                 | Yes         | Yes            | No              |
| View assigned leads            | Yes         | Yes            | Yes             |
| Create leads                   | Yes         | Yes            | Yes             |
| Edit assigned leads            | Yes         | Yes            | Yes             |
| Edit other executives' leads   | Yes         | Yes            | No              |
| View unassigned leads          | Yes         | Yes            | No              |
| Assign or reassign leads       | Yes         | As permitted   | No              |
| Delete leads                   | Yes         | No             | No              |
| Configure automatic assignment | Yes         | As permitted   | No              |

Internal system roles:

| Role              | Slug                         |
| ----------------- | ---------------------------- |
| Super Admin       | `internal.super_admin`       |
| Admin             | `internal.admin`             |
| Sales Executive   | `internal.sales_executive`   |
| Support Admin     | `internal.support_admin`     |
| Support Manager   | `internal.support_manager`   |
| Support Executive | `internal.support_executive` |

Default grants of note:

- Super Admin receives the full Internal catalogue and still bypasses permission checks.
- Internal Admin includes `internal.crm.configure` and `internal.users.edit`, plus existing CRM manage.
- Sales Executive remains `internal.crm.view`, `internal.crm.create`, `internal.crm.edit`, and `internal.onboarding.view`. Assigned-only visibility is enforced in `LeadAccess`, not by hiding CRM view.
- Support roles keep their existing Support grants. Read-only Support Executive CRM view remains all-lead.

`RbacSeeder` is idempotent. It seeds the Super Admin role, preserves custom roles, and does not reset credentials or existing assignments.

## Database migration strategy

Migration `2026_12_31_163700_migrate_super_admin_privilege_to_protected_role`:

1. Creates or repairs `internal.super_admin` as a system default role.
2. Finds Internal users with `is_super_admin = true`.
3. Deactivates any other active Internal role assignment and assigns Super Admin.
4. Drops the Internal-only check, index, and `users.is_super_admin` column.
5. Leaves user IDs, credentials, CRM assignments, and history unchanged.

The down path restores the flag from active Super Admin role assignments.

Do not keep the flag and the role as two live sources of truth. Application helpers now read the role only.

A disposable PostgreSQL replay on port 5433 reconstructed a production-like flag holder, ran the migration, and confirmed:

- user id `1` was preserved
- the flag column was gone
- the only active role was `internal.super_admin`
- `isSuperAdmin()` was true
- `internal.users.view` was allowed
- the assigned CRM lead remained assigned

The local developer database `nexus` was forward-migrated. Existing Super Admin `sa.demo.lifecycle@demo.test` retained access.

## Production deployment commands

```bash
php artisan migrate --force
php artisan db:seed --class=RbacSeeder --force
```

Then confirm:

```bash
php artisan tinker --execute 'echo json_encode(["flag_column" => Schema::hasColumn("users","is_super_admin"), "super_admins" => App\Models\User::query()->superAdmins()->pluck("email")]);'
```

`RbacSeeder` repairs unmodified system roles and adds the Super Admin role grants. Customized roles stay unchanged unless an administrator resets them.

## Targeted test results

PostgreSQL disposable port `5433`, `php artisan test --parallel --compact`. Full Pest was not run.

| Suite                                                                        | Result    |
| ---------------------------------------------------------------------------- | --------- |
| `tests/Feature/Crm/CrmSalesLeadAccessAndAssignmentTest.php`                  | 6 passed  |
| `tests/Feature/Identity/InternalUserManagementTest.php`                      | 4 passed  |
| `tests/Feature/Rbac/SuperAdminRoleMigrationTest.php`                         | 2 passed  |
| `tests/Feature/CrmLeadManagementTest.php`                                    | 7 passed  |
| `tests/Feature/IdentityTypeBoundaryTest.php`                                 | 19 passed |
| `tests/Feature/InternalSuperAdminSeederTest.php`                             | 5 passed  |
| `tests/Feature/InternalLifecycleUiTest.php`                                  | 4 passed  |
| `tests/Feature/PermissionMasterTest.php`                                     | 19 passed |
| `tests/Feature/PublicLeadCaptureTest.php`                                    | 8 passed  |
| `tests/Feature/Rbac`                                                         | 47 passed |
| `tests/Feature/DatabaseSeederTest.php`                                       | 5 passed  |
| `tests/Feature/Ulip/UlipAdminMcaTest.php`                                    | 7 passed  |
| `tests/Feature/Rbac/DefaultRolePermissionMatrixTest.php`                     | 8 passed  |
| `tests/Feature/Crm/CrmLeadCompanyWorkspaceTest.php`                          | 2 passed  |
| `tests/Feature/WhatsApp/WhatsAppAdminPortalTest.php`                         | 19 passed |
| `tests/Feature/TechnicalUiShellTest.php`                                     | 9 passed  |
| `tests/Feature/Rbac/InternalRolePermissionBoundaryTest.php`                  | 3 passed  |
| `tests/LegacyParity/Broker/LegacyBrokerAuthAndUserParityTest.php`            | 38 passed |
| `tests/LegacyParity/OwnFleet/LegacyOwnFleetFoundationsAndRbacParityTest.php` | 14 passed |
| `tests/Feature/SubscriptionBillingAndRbacIntegrationTest.php`                | 2 passed  |
| `tests/Feature/Communications/Phase9OperationalIntegrationTest.php`          | 8 passed  |
| `tests/Feature/Communications/EnvironmentProviderRegistryTest.php`           | 5 passed  |
| `tests/Feature/Communications/CommunicationConcurrencyAndCreditTest.php`     | 5 passed  |

Acceptance coverage:

- Sales Executive A sees only assigned leads.
- Direct access to another executive's lead is denied.
- Reassignment hides the lead from the previous executive.
- Automatic assignment assigns a new website lead when enabled.
- Disabled automatic assignment leaves website leads unassigned.
- An inactive default assignee leaves the new website lead unassigned.
- Manual CRM create without an executive assigns the creator.
- Production-like migration keeps Super Admin access.
- Editing without a password keeps the existing password.
- A password change revokes sessions.
- A role change updates permissions and keeps CRM assignments.
- Last Super Admin demotion or deletion is blocked.
- Repeated `RbacSeeder` runs do not duplicate roles or permissions.

Browser verification on `https://nexus.truckbill.test`:

- Super Admin Internal Users index, Edit form, blank-password save, and deactivate confirmation dialog.
- Super Admin CRM Settings enable/save, create lead with automatic assignment, then disable restored.
- Super Admin Roles list shows Super Admin; the permissions page is read-only.
- Sales Executive sees assigned leads only, search does not reveal the unassigned lead, direct unassigned lead URL returns 403, CRM Settings returns 403, Internal Users returns 403.

## Remaining limitations

- No round-robin, workload, or territory assignment.
- No dedicated CRM lead report or export module exists to scope separately from the lead register.
- Sales Executive default grants still do not include ULIP MCA. Manual CRM create, including a later custom role that can create without assign, assigns the logged-in creator when no executive is selected.
- Full Larastan currently reports pre-existing issues in unrelated Print services. Changed CRM, RBAC, and Internal User files analysed clean.
- Full Pest and Playwright suites were not run.
- On this local demo database, Internal Admin is currently treated as a customized role because it is also missing WhatsApp history and usage grants. An unmodified Internal Admin that still matches the previous default matrix receives `internal.crm.configure` and `internal.users.edit` when `RbacSeeder` runs.
