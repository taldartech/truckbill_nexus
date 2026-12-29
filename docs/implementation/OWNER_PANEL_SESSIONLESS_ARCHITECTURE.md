# Owner Panel — sessionless company context

**Superseded for panel selection (26 December 2026).** Owner and Branch panels are now mutually exclusive session contexts. See `SESSION_BASED_OWNER_BRANCH_PANEL_ARCHITECTURE.md`. Explicit company IDs still identify the Owner resource being administered.

## Principle

Owner Panel administration resolves **Company** and **Branch** from **route model binding**, not `WorkspaceSession` (`workspace.company_id` / branch keys).

Operational Branch workspace session rules are unchanged.

## Canonical explicit routes (`owner.companies.*`)

| Surface            | Route name                      | Pattern                                 |
| ------------------ | ------------------------------- | --------------------------------------- |
| Settings           | `owner.companies.settings`      | `/companies/{company}/settings`         |
| Users (membership) | `owner.companies.users.*`       | `/companies/{company}/users/...`        |
| Branches           | `owner.companies.branches.*`    | `/companies/{company}/branches/...`     |
| Subscription       | `owner.companies.subscription*` | `/companies/{company}/subscription/...` |
| Audit              | `owner.companies.audit`         | redirects to `owner.audit.all?company=` |

Global lists (`owner.users.all`, `owner.branches.all`, `owner.subscriptions.index`) use query filters only — they do not write workspace session.

## Legacy session-scoped routes

`/management/*` compatibility redirects drop the prefix and then apply current panel middleware. New navigation and presenters must use the unprefixed Owner routes.

## Navigation

`resources/js/navigation/owner-nav.ts` no longer gates Configuration or subscription children on `hasActiveCompany`.

## Pending

- Print Templates (`owner.companies.{company}.print-templates`)
- User-centric workspace (`/management/users/{user}`)
- Notification settings (Phase 9)

## Verification

- `tests/Feature/OwnerSessionlessUserManagementTest.php`
- `tests/Feature/OwnerSessionlessPanelTest.php`
- `tests/Feature/OwnerPanelManagementTest.php` (legacy session paths + explicit URLs)
