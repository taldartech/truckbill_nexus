# Lead-Based Trial Entitlements

## Purpose

CRM Lead Interested Products are the authoritative source of Core Module trial entitlements for the Owner’s first-company trial **throughout the active trial period**. After a valid paid subscription becomes Active (Razorpay or verified Direct Payment), purchased subscription items exclusively determine operational entitlements — Lead product changes must not alter paid modules, add-ons, duration, capacity, credits, or pricing.

## Product selection (CRM)

- Authoritative codes: `broker`, `ownfleet`, `partload` (`SubscriptionModule` / `InterestedProductModules::SELECTABLE`).
- Leads store `interested_products` (JSON multi-select) plus denormalized legacy `interested_product`.
- Incomplete CRM leads may have zero products; invitation send requires ≥1 product.
- An associated Lead with an **active trial** cannot be saved with an empty product selection.
- Empty / undecided history is never auto-expanded to all modules.
- Legacy scalars: single product → same list; `combined` → all three; `undecided` → `[]`.
- Only authorized Internal Team members may edit Interested Products. Customers cannot modify their own trial entitlements.
- Interested Products remain the single editable product field — there is no separate Trial Products selector.

## Invitation snapshot

`LeadOnboardingService::sendInvite` copies Lead products into `lead_onboarding_invitations.interested_products_snapshot`.

- Snapshot is immutable for that invitation (historical / audit only).
- Later Lead edits do not rewrite an existing invitation.
- Snapshot is **not** the authoritative source of ongoing trial entitlements.
- If Lead products change after invitation issuance but before first Company creation, trial activation uses the **latest** Lead Interested Products. Resending the invitation is not required merely to change trial products.
- Registration cannot alter trial products.

## First-company trial activation

`SubscriptionTrialService::startFirstCompanyTrial` persists `company_subscription_trials.trialed_modules` from:

1. Linked CRM Lead current Interested Products (preferred for invited owners), else
2. Empty list when an invitation exists but the Lead has no recognized products (never fabricate all-module access), else
3. All Core Modules only for non-CRM owners (no completed invitation).

Configured trial duration (`LifecyclePolicyService::trialDays`) is unchanged. Second company / concurrent races still block duplicate trials. Trial activation also records `converted_company_id` / `converted_user_id` on the Lead for unambiguous association.

## Dynamic synchronization during active trial

`LeadTrialEntitlementSyncService` keeps the verified chain:

**CRM Lead → completed onboarding invitation → Invited Owner → first eligible Company → trial subscription**

- Resolves entitlements from the Lead’s current Interested Products (not email/mobile/company-name matching).
- Ambiguous or missing associations do not grant incorrect entitlements.
- On authorized Lead product updates during an active (unexpired, unpaid) trial:
    - Synchronizes `trialed_modules` atomically as an operational / audit mirror.
    - Invalidates `CompanyCapabilityResolver` caches so the next customer request sees updated access without re-login.
    - Requires a meaningful `trial_product_change_reason`.
    - Records LeadActivity `trial_products_synced` and AuditWriter history (previous / revised / added / removed products, actor, reason, timestamps).
    - Does **not** restart or extend the trial, create another trial, reset consumed credits, duplicate shared capacity, or grant unrelated add-ons.
- Adding a product enables applicable trial functionality immediately per existing trial policy.
- Removing a product restricts new mutations/navigation/APIs while preserving historical records; CRM edit shows usage warnings when operational transactions exist for the removed product.
- Re-adding a previously removed product restores trial access and preserves prior usage/records without duplicate credits or expiry extension.
- Changing products after trial expiry does not reactivate the trial.
- Changing products after paid Active / PaidGrace does not modify purchased entitlements.

## Capability resolution

`CoreModuleEntitlementResolver` (no competing resolver):

| Lifecycle                              | Core modules                                                                     | Feature add-ons                                                                                     |
| -------------------------------------- | -------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| Active paid / PaidGrace                | Subscription items only                                                          | Purchased + parent-eligible                                                                         |
| Active trial                           | Live Lead Interested Products via `LeadTrialEntitlementSyncService`              | Trial catalogue add-ons whose required parent is entitled; accounting follows existing trial policy |
| Active trial, no valid Lead / products | Stored `trialed_modules` if present; otherwise **none** (no all-module fallback) | Independent trial add-ons only when policy allows                                                   |
| Expired trial                          | Historical snapshot only (no live Lead control)                                  | Historical read-access policy                                                                       |

Paid Active always supersedes an unexpired trial window — unpurchased trial modules are not retained.

## Surfaces

Restrictions apply via entitlement gates and `CompanyCapabilityResolver` to sidebar, dashboard, forms, registers, reports, direct URLs, APIs, prints, exports, and domain services. Shared masters / Owner Panel / subscription purchase / support remain available per existing policy.

## CRM / Owner visibility

- Lead Register / Detail / Edit / Invite confirmation: readable product labels.
- Lead Detail distinguishes Interested Products, Invitation Products (historical), Active Trial Products, trial start/expiry, and remaining trial days.
- Lead Edit with an active trial shows current Interested Products, Active Trial Products, dates, remaining days, and a confirmation dialog (previous / added / removed / unchanged expiry + required reason) before saving product changes.
- Owner Subscription Overview shows trial status, dates, remaining days, and enabled trial products/features.

## Existing trials / reconciliation

`php artisan subscription:reconcile-lead-trial-entitlements`

- Default: dry-run preview (no writes).
- `--apply`: synchronize active trials with linked Lead products; preserve trial start/expiry, operational records, and consumed credits.
- Idempotent. Flagged rows (missing/ambiguous Lead, empty products) are reported for Internal Administration — never fabricate a Lead or auto-grant extra modules.
- `trialed_modules = null` legacy all-module fallback is removed from entitlement resolution; reconcile narrows stored snapshots to the Lead selection when a valid association exists.

Read-only companion:

`php artisan subscription:audit-legacy-trial-entitlements [--active-only] [--json=path]`

## Verification

- Pest: `tests/Feature/LeadBasedTrialEntitlementTest.php`, `tests/Feature/DynamicLeadBasedTrialEntitlementTest.php` (combinations, dynamic add/remove/re-add, reconcile, expired, paid independence, unauthorized).
- Playwright: `tests/e2e/subscription/lead-based-trial-entitlements.spec.ts`, `tests/e2e/subscription/dynamic-lead-trial-entitlements.spec.ts`.

## Remaining policy decisions

- Whether non-CRM first-company owners should continue receiving all-module trials (current fallback) or require an explicit product selection path.
