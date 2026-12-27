<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Lifecycle;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\InterestedProductModules;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadOnboardingInvitation;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;

/**
 * Keeps active first-company trial modules synchronized with CRM Lead
 * Interested Products. Invitation snapshots remain historical only.
 */
final class LeadTrialEntitlementSyncService
{
    private readonly SubscriptionClock $clock;

    public function __construct(
        ?SubscriptionClock $clock = null,
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly SubscriptionEntitlementGate $gate = new SubscriptionEntitlementGate,
    ) {
        $this->clock = $clock ?? app(SubscriptionClock::class);
    }

    /**
     * Authoritative Lead for a trial company via completed invitation / conversion link.
     * Returns null when association is missing or ambiguous.
     */
    public function leadForTrialCompany(Company $company): ?Lead
    {
        $ownerId = (int) $company->owner_user_id;

        if ($company->id !== '') {
            $converted = Lead::query()->where('converted_company_id', $company->id)->first();
            if ($converted instanceof Lead) {
                $linked = LeadOnboardingInvitation::query()
                    ->where('lead_id', $converted->id)
                    ->where('completed_user_id', $ownerId)
                    ->whereNotNull('used_at')
                    ->exists();
                if ($linked) {
                    return $converted;
                }
            }
        }

        $invitations = LeadOnboardingInvitation::query()
            ->where('completed_user_id', $ownerId)
            ->whereNotNull('used_at')
            ->with('lead')
            ->orderByDesc('used_at')
            ->get();

        if ($invitations->isEmpty()) {
            return null;
        }

        if ($invitations->count() === 1) {
            $lead = $invitations->first()->lead;

            return $lead instanceof Lead ? $lead : null;
        }

        $matching = $invitations->first(
            static fn (LeadOnboardingInvitation $invitation): bool => $invitation->lead instanceof Lead
                && $invitation->lead->converted_company_id === $company->id
        );

        return $matching?->lead instanceof Lead ? $matching->lead : null;
    }

    /**
     * Active (unexpired) trial for a Lead via completed invitation → owner → company.
     */
    public function activeTrialForLead(Lead $lead): ?CompanySubscriptionTrial
    {
        $invitation = LeadOnboardingInvitation::query()
            ->where('lead_id', $lead->id)
            ->whereNotNull('used_at')
            ->whereNotNull('completed_user_id')
            ->orderByDesc('used_at')
            ->first();

        if ($invitation === null) {
            return null;
        }

        $ownerId = (int) $invitation->completed_user_id;
        $now = $this->clock->now();

        if (is_string($lead->converted_company_id) && $lead->converted_company_id !== '') {
            $trial = CompanySubscriptionTrial::query()
                ->where('company_id', $lead->converted_company_id)
                ->where('owner_user_id', $ownerId)
                ->where('ends_at', '>=', $now)
                ->first();
            if ($trial instanceof CompanySubscriptionTrial) {
                return $this->trialEligibleForLeadSync($trial) ? $trial : null;
            }
        }

        $trial = CompanySubscriptionTrial::query()
            ->where('owner_user_id', $ownerId)
            ->where('ends_at', '>=', $now)
            ->orderBy('starts_at')
            ->first();

        if (! $trial instanceof CompanySubscriptionTrial) {
            return null;
        }

        return $this->trialEligibleForLeadSync($trial) ? $trial : null;
    }

    /**
     * Core module codes currently authorized for an active trial company.
     *
     * @return list<string>
     */
    public function resolveActiveTrialModuleCodes(Company $company): array
    {
        $lead = $this->leadForTrialCompany($company);
        if ($lead instanceof Lead) {
            return InterestedProductModules::normalize($lead->interestedProductCodes());
        }

        $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->first();
        if ($trial === null) {
            return [];
        }

        $stored = $trial->trialed_modules;
        if ($stored === null) {
            // Unreconciled legacy / orphan trial — do not auto-grant all modules.
            return [];
        }

        return InterestedProductModules::normalize($stored);
    }

    /**
     * Synchronize an active trial's trialed_modules with Lead products.
     *
     * @param  list<string>  $products
     * @param  list<string>|null  $previousProducts  Explicit prior set (e.g. before Lead save). When null, uses stored trialed_modules; legacy null expands to all selectable for audit diffs.
     * @return array{
     *     synced: bool,
     *     skipped_reason: string|null,
     *     previous: list<string>,
     *     revised: list<string>,
     *     added: list<string>,
     *     removed: list<string>,
     *     trial: CompanySubscriptionTrial|null,
     *     company: Company|null,
     *     usage_warnings: list<string>
     * }
     */
    public function syncLeadProducts(
        User $actor,
        Lead $lead,
        array $products,
        string $reason,
        bool $requireReason = true,
        ?array $previousProducts = null,
    ): array {
        $normalized = InterestedProductModules::normalize($products);
        $reason = trim($reason);

        $empty = [
            'synced' => false,
            'skipped_reason' => null,
            'previous' => [],
            'revised' => $normalized,
            'added' => [],
            'removed' => [],
            'trial' => null,
            'company' => null,
            'usage_warnings' => [],
        ];

        $trial = $this->activeTrialForLead($lead);
        if ($trial === null) {
            return [...$empty, 'skipped_reason' => 'no_active_trial'];
        }

        $company = Company::query()->find($trial->company_id);
        if (! $company instanceof Company) {
            return [...$empty, 'skipped_reason' => 'company_missing'];
        }

        if (! $this->trialEligibleForLeadSync($trial)) {
            return [...$empty, 'skipped_reason' => 'paid_or_inactive', 'trial' => $trial, 'company' => $company];
        }

        if ($normalized === []) {
            throw new CrmDomainException(
                'At least one interested product is required while this lead has an active trial.'
            );
        }

        if ($previousProducts !== null) {
            $previous = InterestedProductModules::normalize($previousProducts);
        } elseif (is_array($trial->trialed_modules)) {
            $previous = InterestedProductModules::normalize($trial->trialed_modules);
        } else {
            // Legacy unrestricted snapshot — expand for reconcile/audit diffs only.
            $previous = InterestedProductModules::SELECTABLE;
        }

        $added = array_values(array_diff($normalized, $previous));
        $removed = array_values(array_diff($previous, $normalized));

        if ($added === [] && $removed === [] && $trial->trialed_modules !== null) {
            return [
                'synced' => false,
                'skipped_reason' => 'unchanged',
                'previous' => $previous,
                'revised' => $normalized,
                'added' => [],
                'removed' => [],
                'trial' => $trial,
                'company' => $company,
                'usage_warnings' => [],
            ];
        }

        if ($requireReason && $reason === '') {
            throw new CrmDomainException(
                'A meaningful reason is required when changing trial products on an active trial lead.'
            );
        }

        $warnings = $this->usageWarningsForRemovedProducts($company, $removed);

        $previousTenant = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: $company->id,
            branchId: null,
            ownerId: (string) $company->owner_user_id,
            isInternal: true,
            isOwnerScope: false,
        ));

        try {
            $this->tx->run(function () use (
                $actor,
                $lead,
                $trial,
                $company,
                $previous,
                $normalized,
                $added,
                $removed,
                $reason,
                $warnings,
            ): void {
                $locked = CompanySubscriptionTrial::query()
                    ->whereKey($trial->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $before = [
                    'trialed_modules' => $locked->trialed_modules,
                    'starts_at' => $locked->starts_at->toIso8601String(),
                    'ends_at' => $locked->ends_at->toIso8601String(),
                ];

                $locked->forceFill(['trialed_modules' => $normalized])->save();

                LeadActivity::query()->create([
                    'lead_id' => $lead->id,
                    'actor_user_id' => $actor->id,
                    'activity_type' => 'trial_products_synced',
                    'body' => sprintf(
                        'Trial products synchronized for %s: %s → %s. Reason: %s',
                        $company->name,
                        implode(', ', InterestedProductModules::labels($previous) ?: ['None']),
                        implode(', ', InterestedProductModules::labels($normalized) ?: ['None']),
                        $reason !== '' ? $reason : 'reconcile',
                    ),
                    'meta' => [
                        'company_id' => $company->id,
                        'trial_id' => $locked->id,
                        'previous_products' => $previous,
                        'revised_products' => $normalized,
                        'added_products' => $added,
                        'removed_products' => $removed,
                        'trial_starts_at' => $locked->starts_at->toIso8601String(),
                        'trial_ends_at' => $locked->ends_at->toIso8601String(),
                        'usage_warnings' => $warnings,
                        'reason' => $reason,
                    ],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'company_subscription_trial',
                    subjectId: $locked->id,
                    remark: $reason !== '' ? $reason : 'Synchronize trial products from CRM Lead',
                    before: $before,
                    after: [
                        'trialed_modules' => $normalized,
                        'starts_at' => $locked->starts_at->toIso8601String(),
                        'ends_at' => $locked->ends_at->toIso8601String(),
                        'lead_id' => $lead->id,
                        'company_id' => $company->id,
                        'added_products' => $added,
                        'removed_products' => $removed,
                    ],
                );

                CompanyCapabilityResolver::invalidate($company);
            });
        } finally {
            if ($previousTenant === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previousTenant);
            }
        }

        return [
            'synced' => true,
            'skipped_reason' => null,
            'previous' => $previous,
            'revised' => $normalized,
            'added' => $added,
            'removed' => $removed,
            'trial' => $trial->fresh(),
            'company' => $company,
            'usage_warnings' => $warnings,
        ];
    }

    /**
     * @return array{
     *     reviewed: int,
     *     synced: int,
     *     flagged: list<array<string, mixed>>,
     *     skipped_paid: int,
     *     dry_run: bool
     * }
     */
    public function reconcileActiveTrials(bool $dryRun = true, ?User $actor = null): array
    {
        $now = $this->clock->now();
        $trials = CompanySubscriptionTrial::query()
            ->where('ends_at', '>=', $now)
            ->orderBy('starts_at')
            ->get();

        $synced = 0;
        $skippedPaid = 0;
        $flagged = [];
        $systemActor = $actor ?? User::query()->where('email', config('app.system_actor_email'))->first();

        foreach ($trials as $trial) {
            $company = Company::query()->find($trial->company_id);
            if (! $company instanceof Company) {
                $flagged[] = [
                    'trial_id' => $trial->id,
                    'company_id' => $trial->company_id,
                    'reason' => 'company_missing',
                ];

                continue;
            }

            if (! $this->trialEligibleForLeadSync($trial)) {
                $skippedPaid++;

                continue;
            }

            $lead = $this->leadForTrialCompany($company);
            if (! $lead instanceof Lead) {
                $flagged[] = [
                    'trial_id' => $trial->id,
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                    'reason' => 'missing_or_ambiguous_lead',
                    'trialed_modules' => $trial->trialed_modules,
                ];

                continue;
            }

            $products = InterestedProductModules::normalize($lead->interestedProductCodes());
            if ($products === []) {
                $flagged[] = [
                    'trial_id' => $trial->id,
                    'company_id' => $company->id,
                    'company_name' => $company->name,
                    'lead_id' => $lead->id,
                    'reason' => 'lead_without_products',
                    'trialed_modules' => $trial->trialed_modules,
                ];

                continue;
            }

            $current = is_array($trial->trialed_modules)
                ? InterestedProductModules::normalize($trial->trialed_modules)
                : null;

            if ($current !== null && $current === $products) {
                continue;
            }

            if ($dryRun) {
                $synced++;

                continue;
            }

            $actorForSync = $systemActor instanceof User ? $systemActor : User::query()->find($company->owner_user_id);
            if (! $actorForSync instanceof User) {
                $flagged[] = [
                    'trial_id' => $trial->id,
                    'company_id' => $company->id,
                    'reason' => 'no_actor_for_sync',
                ];

                continue;
            }

            // Ensure conversion link for unambiguous future resolution.
            if ($lead->converted_company_id === null) {
                $lead->forceFill([
                    'converted_company_id' => $company->id,
                    'converted_user_id' => $company->owner_user_id,
                ])->save();
            }

            $result = $this->syncLeadProducts(
                $actorForSync,
                $lead->fresh(),
                $products,
                'Reconcile legacy trial products from CRM Lead Interested Products',
                requireReason: false,
            );
            if ($result['synced']) {
                $synced++;
            }
        }

        return [
            'reviewed' => $trials->count(),
            'synced' => $synced,
            'flagged' => $flagged,
            'skipped_paid' => $skippedPaid,
            'dry_run' => $dryRun,
        ];
    }

    /**
     * @param  list<string>  $removed
     * @return list<string>
     */
    public function usageWarningsForRemovedProducts(Company $company, array $removed): array
    {
        $warnings = [];
        foreach ($removed as $code) {
            $count = match ($code) {
                SubscriptionModule::Broker->value => LorryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('workflow_context', LrWorkflowContext::Broker->value)
                    ->count(),
                SubscriptionModule::Partload->value => LorryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('workflow_context', LrWorkflowContext::Partload->value)
                    ->count(),
                SubscriptionModule::OwnFleet->value => Trip::query()
                    ->where('company_id', $company->id)
                    ->count(),
                default => 0,
            };

            if ($count > 0) {
                $label = InterestedProductModules::labels([$code])[0] ?? $code;
                $warnings[] = "{$label} has {$count} existing operational record(s). Historical records will be preserved; new mutations will be restricted.";
            }
        }

        return $warnings;
    }

    private function trialEligibleForLeadSync(CompanySubscriptionTrial $trial): bool
    {
        $ends = CarbonImmutable::parse($trial->ends_at)->timezone(config('subscription.timezone', 'Asia/Kolkata'));
        if ($this->clock->now()->greaterThan($ends)) {
            return false;
        }

        $company = Company::query()->find($trial->company_id);
        if (! $company instanceof Company) {
            return false;
        }

        $decision = $this->gate->evaluate($company);
        if ($decision['has_activated_paid_contract']) {
            return false;
        }

        return ! in_array($decision['status'], [
            SubscriptionLifecycleStatus::Active,
            SubscriptionLifecycleStatus::PaidGrace,
        ], true);
    }
}
