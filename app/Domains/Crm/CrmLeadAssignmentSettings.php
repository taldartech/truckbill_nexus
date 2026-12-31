<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Models\Crm\CrmLeadAssignmentSetting;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/**
 * Singleton CRM automatic lead assignment configuration.
 *
 * Missing or invalid configuration never blocks lead creation.
 */
final class CrmLeadAssignmentSettings
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $auditWriter = new AuditWriter,
    ) {}

    /**
     * @return array{auto_assign_enabled: bool, assign_to_user_id: int|null, warning: string|null}
     */
    public function snapshot(): array
    {
        $setting = $this->current();
        $assignee = $setting?->assign_to_user_id !== null
            ? User::query()->find($setting->assign_to_user_id)
            : null;

        return [
            'auto_assign_enabled' => (bool) ($setting?->auto_assign_enabled),
            'assign_to_user_id' => $setting?->assign_to_user_id,
            'warning' => $this->configurationWarning($setting, $assignee),
        ];
    }

    public function update(User $actor, bool $enabled, ?int $assignToUserId): CrmLeadAssignmentSetting
    {
        if ($enabled) {
            if ($assignToUserId === null) {
                throw new CrmDomainException('Select an internal user to receive automatically assigned leads.');
            }
            $this->assertEligibleAssignee($assignToUserId);
        } elseif ($assignToUserId !== null) {
            $this->assertEligibleAssignee($assignToUserId);
        }

        return $this->withPlatformTenant(function () use ($actor, $enabled, $assignToUserId): CrmLeadAssignmentSetting {
            return $this->auditedTransaction->run(function () use ($actor, $enabled, $assignToUserId): CrmLeadAssignmentSetting {
                $setting = $this->current() ?? new CrmLeadAssignmentSetting;
                $before = $setting->exists ? $this->auditSnapshot($setting) : null;

                $setting->forceFill([
                    'id' => CrmLeadAssignmentSetting::SINGLETON_ID,
                    'auto_assign_enabled' => $enabled,
                    'assign_to_user_id' => $assignToUserId,
                ])->save();

                $this->auditWriter->write(
                    $before === null ? AuditAction::Created : AuditAction::Updated,
                    CrmLeadAssignmentSetting::class,
                    (string) $setting->id,
                    remark: 'CRM automatic lead assignment settings updated by '.$actor->email,
                    before: $before,
                    after: $this->auditSnapshot($setting->refresh()),
                );

                return $setting;
            });
        });
    }

    public function applyToNewLead(Lead $lead, ?User $actor = null): Lead
    {
        if ($lead->assigned_to_user_id !== null) {
            return $lead;
        }

        $assignee = $this->eligibleDefaultAssignee();
        if (! $assignee instanceof User) {
            return $lead;
        }

        $lead->forceFill(['assigned_to_user_id' => $assignee->id])->save();

        LeadActivity::query()->create([
            'lead_id' => $lead->id,
            'actor_user_id' => $actor?->id,
            'activity_type' => 'assigned',
            'body' => 'Automatically assigned to '.$assignee->name,
            'meta' => ['assigned_to_user_id' => $assignee->id, 'automatic' => true],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $lead->refresh();
    }

    private function current(): ?CrmLeadAssignmentSetting
    {
        try {
            if (! Schema::hasTable('crm_lead_assignment_settings')) {
                return null;
            }

            return CrmLeadAssignmentSetting::query()->find(CrmLeadAssignmentSetting::SINGLETON_ID);
        } catch (QueryException) {
            return null;
        }
    }

    private function eligibleDefaultAssignee(): ?User
    {
        $setting = $this->current();
        if ($setting === null || ! $setting->auto_assign_enabled || $setting->assign_to_user_id === null) {
            return null;
        }

        $user = User::query()->find($setting->assign_to_user_id);
        if (! $user instanceof User || ! $user->isInternal() || ! $user->isActive()) {
            return null;
        }

        return $user;
    }

    private function configurationWarning(?CrmLeadAssignmentSetting $setting, ?User $assignee): ?string
    {
        if ($setting === null || ! $setting->auto_assign_enabled) {
            return null;
        }

        if ($setting->assign_to_user_id === null || ! $assignee instanceof User || ! $assignee->isInternal() || ! $assignee->isActive()) {
            return 'Automatic lead assignment is enabled, but the selected user is inactive, deleted, or no longer eligible. New leads will remain unassigned until an eligible user is selected.';
        }

        return null;
    }

    private function assertEligibleAssignee(int $userId): void
    {
        $user = User::query()->whereKey($userId)->first();
        if (! $user instanceof User || ! $user->isInternal() || ! $user->isActive()) {
            throw new CrmDomainException('Assignee must be an active Internal user.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSnapshot(CrmLeadAssignmentSetting $setting): array
    {
        return [
            'auto_assign_enabled' => $setting->auto_assign_enabled,
            'assign_to_user_id' => $setting->assign_to_user_id,
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
