# Session-based Owner Panel and Branch Panel architecture

**Date:** 26 December 2026  
**Status:** Implemented locally on `development`  
**Authority:** Product Owner reconstruction directive (26 December 2026)  
**Related:** ADR-015 amendment (26 December 2026)

## Previous Nexus panel architecture

TruckBill Nexus previously separated panels with URL prefixes:

- Owner Panel lived under `/management/*` (and older `/owner/*`).
- Branch Panel operations used `/operations` as the dashboard and clean operational URLs after a branch session was established.
- Owner administration was later made sessionless for company identity: company-scoped pages used explicit `/management/companies/{company}/...` routes. Operational branch context still lived in `WorkspaceSession`.
- Sidebar selection mixed session state with pathname prefixes, so `/management` and `/operations` advertised the active panel even when the session said otherwise.

That split made panel identity a routing concern. An Owner could be sent toward Owner URLs while an operational branch session still existed, and leftover `/management` / `/operations` prefixes remained the public panel contract.

## Legacy Broker reference implementation

Legacy TruckBill Broker (`taldartech/truckbill`, stable; local reference `truckbill_broker`) determines the company panel from authenticated role plus session company, not from URL prefixes.

Reviewed behaviour:

- `CompanyController::enter()` stores `super_admin_company_id` and redirects to `dashboard`.
- `CompanyController::exit()` forgets that session key and returns the company list. Both actions require a super admin who owns the company.
- `EnsureCompanyContextMiddleware` requires a session company, redirects to the company index when it is missing, and clears a blocked company.
- `User::canAccessCompanyPanel()` is true for admin/moderator, or for a super admin with a company session.
- `User::canActAsAdmin()` is true for admin/master_admin, or for a super admin with a company session.
- `DashboardController` chooses the dashboard from role and session company.
- The sidebar uses those session helpers.

Nexus copies that simplicity. The only fundamental difference is the session key: legacy Broker enters a **Company**; Nexus enters a **Branch**. Company is always resolved from the selected branch.

## New session-based architecture

`WorkspaceSession` stores one operational authority: `workspace.branch_id`.

| Session state                           | Panel               | Dashboard                        |
| --------------------------------------- | ------------------- | -------------------------------- |
| Internal TruckBill administrator        | Internal Admin      | Existing internal `/dashboard`   |
| Customer Owner, no branch in session    | Owner Panel         | Owner dashboard at `/dashboard`  |
| Customer with a valid branch in session | Branch Panel        | Branch dashboard at `/dashboard` |
| Employee with no branch                 | Workspace selection | `/workspace`                     |

Rules:

- The selected branch ID is stored in the server-side session.
- Company is resolved from the branch relationship. Client `company_id` / `branch_id` values are not trusted (`RejectClientTenantIdentifiers`).
- Navigation and refresh do not change the selected branch.
- URL parameters and previous company preference do not silently select a different company or branch.
- The user stays in the branch until they explicitly exit, log out, or the branch/session becomes invalid.
- Owner Panel and Branch Panel are mutually exclusive in one authenticated session.

Owner administration still uses explicit company IDs in the URL to identify the resource being administered (`/companies/{company}/settings`). Those IDs do not establish operational branch context.

## Route changes

Canonical customer URLs are resource-oriented. Domain prefixes `/broker`, `/partload`, and `/accounting` remain.

| Surface          | Canonical URL                   |
| ---------------- | ------------------------------- |
| Owner Dashboard  | `/dashboard`                    |
| Branch Dashboard | `/dashboard`                    |
| Companies        | `/companies`                    |
| Branches         | `/branches`                     |
| Users            | `/users`                        |
| Subscriptions    | `/subscriptions`                |
| Company Settings | `/companies/{company}/settings` |
| Bilty            | `/lorry-receipts`               |
| Lorry Hire       | `/broker/lorry-hires`           |
| Invoices         | `/invoices`                     |
| Accounting       | `/accounting/*`                 |
| Reports          | `/reports/*`                    |
| Owner Help       | `/help/tickets`                 |
| Branch Help      | `/support/tickets`              |
| Owner audit logs | `/audit-logs`                   |

Compatibility:

- `/management` → `/dashboard`
- `/management/companies` → `/companies`, and other `/management/*` paths drop the prefix
- `/operations` → `/dashboard`
- `/owner` and `/owner/*` redirect to the current Owner paths
- `/branch/*` redirects to the current operational paths without changing session context
- Legacy session-scoped route names such as `owner.settings` and `owner.subscription` redirect to the current Owner lists

Compatibility redirects do not bypass panel middleware. After a `/management/companies` redirect, `/companies` still returns 403 while a branch session is active.

The Internal Admin Portal (`/admin/*`) is unchanged.

Company create (`GET /companies/create`, `POST /companies`) stays outside `owner.panel` so any active Customer, including a member already in a branch, can create a company.

## Enter Branch and Exit Branch

Enter Branch:

1. Authorize the user for the branch.
2. Confirm the branch belongs to an accessible company.
3. Validate company and branch activation. A deactivated company blocks Branch Panel. An Owner of an active company may enter a deactivated branch to resolve leftover work; members cannot.
4. `CompanyAccessService::activateContext()` establishes tenant context. Subscription and module entitlements remain enforced on operational routes by existing capability middleware.
5. Store the branch ID in session (`WorkspaceSession::enterBranch`).
6. Redirect to `/dashboard`.
7. Render the Branch sidebar and dashboard.

Entering a different branch while one is already active returns HTTP 409: `Exit the current branch before entering another.`

Exit Branch:

- Visible in the header and sidebar for Owners operating inside a branch.
- `POST /workspace/context/leave-branch` clears branch and leftover company session keys, bumps `workspace.context_version`, and preserves the authenticated session.
- Owners are redirected to the Owner dashboard at `/dashboard`.
- Employees receive 403 and do not gain Owner Panel access.

## Permission and middleware

- `owner.panel` (`EnsureOwnerPanel`): Customer Owner only. If a valid branch session exists, Owner routes return 403 (`Exit the current branch before opening the Owner Panel.`). Invalid branch context is cleared, then Owner Panel continues. Mutations with a stale `X-Workspace-Context-Version` return 409.
- `branch.workspace` (`ResolveBranchWorkspace`): requires a valid session branch, loads the branch, then the company. Invalid context is cleared. Owners without branch context are redirected to `/dashboard` on GET; employees go to workspace landing. Mutations without branch context return 409. Route parameters `company` and `branch` are injected from the session branch.
- Existing permission, subscription, and module checks still apply after panel admission.
- Owner Panel allows company, branch, user, subscription, configuration, print configuration, and Owner audit. It denies Bilty, Lorry Hire, trips, Partload, operational masters, invoicing, vouchers, accounting, and operational reports.
- Branch Panel is the reverse, still subject to the user's permissions and entitlements.

## Multi-tab and invalid context

`workspace.context_version` is bumped on enter, exit, and clear. Instrumented clients send `X-Workspace-Context-Version`. A stale mutation returns 409 so a form opened under one branch is not recorded after the session changes. Uninstrumented clients without a version header remain allowed during rollout.

If the session branch is deleted, unauthorized, or belongs to a blocked company, Branch middleware clears the session. Owners return to the Owner Panel. Employees return to workspace selection.

## Removed redundant implementation

- `ResolveManagementCompany` / `management.company`
- Session company as an operational authority (`WorkspaceSession` company put/sync helpers)
- Pathname-based panel detection in `use-app-navigation.ts`
- `resources/js/lib/owner-explicit-routes.ts`
- Unrouted `OwnerDashboardController` (global Owner home is `OwnerHomeController` via `/dashboard`)

Explicit company-addressed Owner routes remain. They identify the administered resource; they do not create a second panel-selection architecture.

## Test results

Focused Pest on disposable PostgreSQL `:5433`. The full suite was not run, per the reconstruction instruction.

| Suite                                         | Result |
| --------------------------------------------- | ------ |
| `PanelSessionArchitectureTest`                | 15/15  |
| `SessionWorkspaceRoutingTest`                 | 11/11  |
| `OwnerPanelSessionIndependenceTest`           | 7/7    |
| `BranchWorkspaceSessionPersistenceTest`       | 4/4    |
| `WorkspacePanelTest`                          | 20/20  |
| `TwoLevelSidebarNavigationTest`               | 3/3    |
| `SafeInternalRedirectTest`                    | 5/5    |
| `OwnerPanelManagementTest`                    | 6/6    |
| `OwnerBranchNavigationShellTest`              | 5/5    |
| `OwnerGlobalPanelTest`                        | 11/11  |
| `CompanyCreationAccessibilityTest`            | 11/11  |
| `BranchDeactivationOperationalGuardTest`      | 12/12  |
| `DeactivationLifecycleTest`                   | 11/11  |
| `Phase2SecurityCertificationTest`             | 9/9    |
| `BrokerActivationAndEntitlementMatrixTest`    | 5/5    |
| `SubscriptionCombinationMatrixTest`           | 27/27  |
| `LegacyBrokerAuthAndUserParityTest`           | 38/38  |
| `LegacyBrokerCompanyAndBranchParityTest`      | 25/25  |
| `LegacyBrokerSubscriptionAndReportParityTest` | 5/5    |
| `OwnerSessionlessPanelTest`                   | 2/2    |
| `OwnerBranchAdministrationTest`               | 6/6    |
| `OwnerGlobalUserCreateTest`                   | 7/7    |
| `PlatformSupportTicketTest`                   | 7/7    |
| `SupportAttachmentAndSlaAdvancedTest`         | 10/10  |
| `ComprehensiveSecurityAuditRegressionTest`    | 5/5    |
| `Phase3SubscriptionUiTest`                    | 4/4    |
| `Phase3FinalEntitlementIntegrationTest`       | 5/5    |
| `SubscriptionInvoiceLayoutTest`               | 12/12  |
| `SubscriptionBillingAndRbacIntegrationTest`   | 2/2    |

`Phase3BatchGCompletionTest` invoice HTML preview passed. The email-dispatch assertion in that file failed in this environment because Headless Chrome is disabled during automated tests (`PRINT_CHROME_IN_TESTS` is false). That failure is independent of panel routing.

Frontend: `npm run types:check`, `npm run check`, and `npm run build` passed. PHPStan on the affected application files passed. Pint passed.

Earlier local browser QA on the already-authenticated QA Deactivation Guard owner session verified Exit Branch, Owner dashboard, Enter Branch, refresh persistence, Owner routes blocked inside a branch, Branch routes blocked without a branch, and `/management` / `/operations` compatibility redirects.

## Git commits

| Commit                                     | Message                                            |
| ------------------------------------------ | -------------------------------------------------- |
| `754de3043fd2a53debf46f63d959bbfddf649702` | `refactor: unify owner and branch session context` |
| `12ffd0b72ad8979041d0a5b9c4a64e0bd107981b` | `test: cover owner and branch panel transitions`   |
| `44545c321a412d0c2b8ffdab76f311e0f0470634` | `docs: update workspace architecture`              |

No push.

## Deployment considerations

- Existing bookmarks to `/management`, `/operations`, `/owner`, and `/branch` continue through redirects. Panel middleware still applies after the redirect.
- Sessions that still contain leftover `workspace.company_id` have that key forgotten on enter/clear. A leftover company key without a branch does not open Branch Panel.
- Clients should send `X-Workspace-Context-Version` on mutations. The Inertia top bar already attaches the current version.
- Operators must Exit Branch before using Owner administration. Direct Owner URLs while in a branch return 403.
- Internal Admin Portal authentication, routes, and permissions are unchanged.
- No schema migration is required. This is session, middleware, routing, and navigation only.
- Absolute no-push: remote publication remains a Product Owner action.
