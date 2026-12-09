# Lead-Based Trial Entitlements

## Purpose

CRM Lead Interested Products control the Core Modules granted on the Owner’s first-company trial. After paid conversion, purchased subscription items exclusively determine operational entitlements.

## Product selection (CRM)

- Authoritative codes: `broker`, `ownfleet`, `partload` (`SubscriptionModule` / `InterestedProductModules::SELECTABLE`).
- Leads store `interested_products` (JSON multi-select) plus denormalized legacy `interested_product`.
- Incomplete CRM leads may have zero products; invitation send requires ≥1 product.
- Empty / undecided history is never auto-expanded to all modules.
- Legacy scalars: single product → same list; `combined` → all three; `undecided` → `[]`.

## Invitation snapshot

`LeadOnboardingService::sendInvite` copies Lead products into `lead_onboarding_invitations.interested_products_snapshot`.

- Snapshot is immutable for that invitation.
- Later Lead edits do not rewrite an existing invitation.
- Resend / revoke + reissue creates a new invitation with a fresh snapshot from the Lead at send time.
- Registration cannot alter trial products.

## First-company trial activation

`SubscriptionTrialService::startFirstCompanyTrial` persists `company_subscription_trials.trialed_modules` from:

1. Completed invitation snapshot (preferred), else
2. Linked Lead products (legacy invitations without snapshot), else
3. All Core Modules only for non-CRM owners (no completed invitation).

Configured trial duration (`LifecyclePolicyService::trialDays`) is unchanged. Second company / concurrent races still block duplicate trials.

## Capability resolution

`CoreModuleEntitlementResolver` (no competing resolver):

| Lifecycle                             | Core modules                              | Feature add-ons                                                                                            |
| ------------------------------------- | ----------------------------------------- | ---------------------------------------------------------------------------------------------------------- |
| Active paid / PaidGrace               | Subscription items only                   | Purchased + parent-eligible                                                                                |
| Active trial                          | `trialed_modules` snapshot                | Trial catalogue add-ons whose required parent is in the snapshot; accounting follows existing trial policy |
| Legacy trial (`trialed_modules` null) | All Core Modules (read-only preservation) | Prior all-module trial add-on set                                                                          |
| Explicit empty snapshot               | None                                      | Independent trial add-ons only (e.g. accounting if enabled)                                                |

Paid Active always supersedes an unexpired trial window — unpurchased trial modules are not retained.

## Surfaces

Restrictions apply via entitlement gates and `CompanyCapabilityResolver` to navigation, forms, direct URLs, APIs, prints, exports, and domain services. Shared masters / Owner Panel / subscription purchase / support remain available per existing policy.

## CRM / Owner visibility

- Lead Register / Detail / Edit / Invite confirmation: readable product labels.
- Lead Detail distinguishes Interested Products, Invitation Products, Trial Products/window, and purchased subscription status.
- Owner Subscription Overview shows trial status, dates, remaining days, and enabled trial products/features.

## Existing trials

`php artisan subscription:audit-legacy-trial-entitlements [--active-only] [--json=path]`

Read-only report of companies whose trials may still resolve all modules. No automatic revocation — requires PO reconciliation policy.

## Verification

- Pest: `tests/Feature/LeadBasedTrialEntitlementTest.php` (seven combinations, invitation gates, paid override, legacy null).
- Playwright: `tests/e2e/subscription/lead-based-trial-entitlements.spec.ts` (Broker+OwnFleet trial → Partload Direct Payment).

## Remaining policy decisions

- Whether non-CRM first-company owners should continue receiving all-module trials (current fallback) or require an explicit product selection path.
- Reconciliation / narrowing of legacy `trialed_modules = null` active trials (audit only until PO approves).
