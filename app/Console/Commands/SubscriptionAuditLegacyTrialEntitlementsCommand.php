<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Crm\InterestedProductModules;
use App\Domains\Crm\LeadLifecycleService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\LeadOnboardingInvitation;
use App\Models\LorryReceipt;
use App\Models\Trip;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Read-only audit of first-company trials that may still expose all Core Modules.
 * Does not revoke or mutate entitlements — reconciliation requires PO policy.
 */
final class SubscriptionAuditLegacyTrialEntitlementsCommand extends Command
{
    protected $signature = 'subscription:audit-legacy-trial-entitlements
        {--json= : Optional path to write the JSON report}
        {--active-only : Limit to trials that have not expired}';

    protected $description = 'Read-only audit of product-specific vs legacy all-module trial entitlements';

    public function handle(
        CoreModuleEntitlementResolver $resolver,
        LeadLifecycleService $leadLifecycle,
    ): int {
        $activeOnly = (bool) $this->option('active-only');
        $query = CompanySubscriptionTrial::query()->orderBy('starts_at');
        if ($activeOnly) {
            $query->where('ends_at', '>', now());
        }

        $rows = [];
        foreach ($query->get() as $trial) {
            $company = Company::query()->find($trial->company_id);
            if ($company === null) {
                continue;
            }

            $owner = $company->owner;
            $leads = $owner !== null ? $leadLifecycle->leadsForOwner($owner) : collect();
            $lead = $leads->first();
            $invitation = LeadOnboardingInvitation::query()
                ->where('completed_user_id', $trial->owner_user_id)
                ->whereNotNull('used_at')
                ->orderByDesc('used_at')
                ->first();

            $interested = $lead?->interestedProductCodes() ?? [];
            $inviteProducts = $invitation?->approvedProductCodes() ?? [];
            $stored = $trial->trialed_modules;
            $legacyAllModules = $stored === null;
            $trialModules = $legacyAllModules
                ? array_map(static fn (SubscriptionModule $m): string => $m->value, SubscriptionModule::cases())
                : InterestedProductModules::normalize($stored);

            $entitled = array_map(
                static fn (SubscriptionModule $m): string => $m->value,
                $resolver->entitledModules($company),
            );

            $expected = $inviteProducts !== [] ? $inviteProducts : $interested;
            $mismatch = $expected !== [] && array_values(array_diff($trialModules, $expected)) !== [];
            $trialEndsAt = $trial->ends_at->toIso8601String();

            $rows[] = [
                'company_id' => $company->id,
                'company_name' => $company->name,
                'owner_user_id' => $trial->owner_user_id,
                'lead_id' => $lead?->id,
                'interested_products' => $interested,
                'invitation_products' => $inviteProducts,
                'trialed_modules_stored' => $stored,
                'legacy_all_modules' => $legacyAllModules,
                'resolved_trial_modules' => $trialModules,
                'currently_entitled_modules' => $entitled,
                'trial_starts_at' => $trial->starts_at->toIso8601String(),
                'trial_ends_at' => $trialEndsAt,
                'trial_active' => $trial->ends_at->isFuture(),
                'usage' => [
                    'broker_lr_count' => LorryReceipt::query()
                        ->where('company_id', $company->id)
                        ->where('workflow_context', LrWorkflowContext::Broker->value)
                        ->count(),
                    'ownfleet_trip_count' => Trip::query()->where('company_id', $company->id)->count(),
                    'partload_lr_count' => LorryReceipt::query()
                        ->where('company_id', $company->id)
                        ->where('workflow_context', LrWorkflowContext::Partload->value)
                        ->count(),
                ],
                'potential_mismatch' => $mismatch || $legacyAllModules,
            ];
        }

        $this->table(
            ['Company', 'Lead products', 'Trial modules', 'Legacy?', 'Mismatch?', 'Ends'],
            array_map(static fn (array $row): array => [
                $row['company_name'],
                implode(',', $row['interested_products']) ?: '—',
                implode(',', $row['resolved_trial_modules']) ?: '—',
                $row['legacy_all_modules'] ? 'yes' : 'no',
                $row['potential_mismatch'] ? 'yes' : 'no',
                $row['trial_ends_at'],
            ], $rows),
        );

        $this->info(sprintf(
            'Audited %d trial(s); %d potential mismatch(es). No entitlements were changed.',
            count($rows),
            count(array_filter($rows, static fn (array $row): bool => $row['potential_mismatch'])),
        ));

        $jsonPath = $this->option('json');
        if (is_string($jsonPath) && $jsonPath !== '') {
            File::put($jsonPath, json_encode([
                'generated_at' => now()->toIso8601String(),
                'policy' => 'read_only_no_auto_revoke',
                'trials' => $rows,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $this->line('Wrote JSON report to '.$jsonPath);
        }

        return self::SUCCESS;
    }
}
