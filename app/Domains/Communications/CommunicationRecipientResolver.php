<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\Company;
use App\Models\CompanyCommunicationPreference;
use App\Models\CompanyMembership;
use App\Models\Party;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;

/**
 * Resolves authoritative internal/customer/party recipients and channel policies
 * strictly scoped to Company, Branch, RBAC permissions, financial visibility, and consent.
 */
final class CommunicationRecipientResolver
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly CommunicationConsentService $consent = new CommunicationConsentService,
    ) {}

    /**
     * Resolve authorized in-app user recipients for an operational/admin event within a Company/Branch.
     *
     * @param  list<string>  $requiredPermissions  Any of these permissions qualifies an active branch member.
     * @param  list<User>  $extraUsers
     * @return list<array{user: User, show_freight: bool, role: string}>
     */
    public function resolveInAppRecipients(
        Company $company,
        ?Branch $branch,
        ?User $actor = null,
        array $requiredPermissions = [],
        bool $includeOwner = true,
        bool $includeBranchStaff = true,
        array $extraUsers = [],
    ): array {
        if ($company->deactivated_at !== null || $company->trashed()) {
            return [];
        }

        /** @var array<int, array{user: User, show_freight: bool, role: string}> $resolved */
        $resolved = [];

        if ($includeOwner && $company->owner_user_id > 0) {
            $owner = User::query()->whereKey($company->owner_user_id)->first();
            if ($owner !== null && $owner->isActive()) {
                $resolved[(int) $owner->id] = [
                    'user' => $owner,
                    'show_freight' => true,
                    'role' => 'owner',
                ];
            }
        }

        if ($actor !== null && $actor->isActive() && ! isset($resolved[(int) $actor->id])) {
            $showFreight = $branch !== null
                ? $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch)
                : ((int) $actor->id === (int) $company->owner_user_id);
            $resolved[(int) $actor->id] = [
                'user' => $actor,
                'show_freight' => $showFreight,
                'role' => (int) $actor->id === (int) $company->owner_user_id ? 'owner' : 'operator',
            ];
        }

        if ($includeBranchStaff && $branch !== null) {
            $membershipIds = BranchAssignment::query()
                ->where('branch_id', $branch->id)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->pluck('company_membership_id');

            if ($membershipIds->isNotEmpty()) {
                $memberships = CompanyMembership::query()
                    ->where('company_id', $company->id)
                    ->whereIn('id', $membershipIds)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at')
                    ->with('user')
                    ->get();

                foreach ($memberships as $membership) {
                    $memberUser = $membership->user;
                    if (! $memberUser instanceof User || ! $memberUser->isActive()) {
                        continue;
                    }
                    if (isset($resolved[(int) $memberUser->id])) {
                        continue;
                    }
                    if ($requiredPermissions !== []) {
                        $hasPerm = false;
                        foreach ($requiredPermissions as $perm) {
                            if ($this->authorizer->allowsCustomer($memberUser, $perm, $company, $branch)) {
                                $hasPerm = true;
                                break;
                            }
                        }
                        if (! $hasPerm) {
                            continue;
                        }
                    }

                    $resolved[(int) $memberUser->id] = [
                        'user' => $memberUser,
                        'show_freight' => $this->freightPresentation->viewerMaySeeFreight($memberUser, $company, $branch),
                        'role' => $this->authorizer->allowsCustomer($memberUser, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
                            ? 'admin'
                            : 'operator',
                    ];
                }
            }
        }

        foreach ($extraUsers as $extra) {
            if (! $extra->isActive()) {
                continue;
            }
            if (! isset($resolved[(int) $extra->id])) {
                $showFreight = $branch !== null
                    ? $this->freightPresentation->viewerMaySeeFreight($extra, $company, $branch)
                    : ((int) $extra->id === (int) $company->owner_user_id);
                $resolved[(int) $extra->id] = [
                    'user' => $extra,
                    'show_freight' => $showFreight,
                    'role' => $extra->isInternal() ? 'internal' : 'user',
                ];
            }
        }

        return array_values($resolved);
    }

    /**
     * Resolve effective Company/Branch policy (Branch override falls back to Company default).
     *
     * @return array{
     *     enabled: bool,
     *     dispatch_mode: string,
     *     recipient_roles: list<string>
     * }
     */
    public function resolvePolicy(
        Company $company,
        ?Branch $branch,
        string $eventCode,
        CommunicationChannel $channel,
    ): array {
        // Mandatory in-app alerts (trial, payment failure, grace, restriction) stay on
        // even when a company or user preference row tries to disable them.
        if ($channel === CommunicationChannel::InApp && CommunicationEventCatalog::isMandatory($eventCode)) {
            return [
                'enabled' => true,
                'dispatch_mode' => 'auto',
                'recipient_roles' => [],
            ];
        }

        $branchScope = $branch !== null ? CompanyCommunicationPreference::scopeKeyFor($branch->id) : null;
        $companyScope = CompanyCommunicationPreference::scopeKeyFor(null);

        $rows = CompanyCommunicationPreference::query()
            ->where('company_id', $company->id)
            ->where('event_code', $eventCode)
            ->where('channel', $channel->value)
            ->whereIn('branch_scope_key', array_values(array_filter([$branchScope, $companyScope])))
            ->get()
            ->keyBy('branch_scope_key');

        $policy = ($branchScope !== null ? $rows->get($branchScope) : null) ?? $rows->get($companyScope);

        if ($policy !== null) {
            $roles = is_array($policy->recipient_roles) ? array_values(array_map('strval', $policy->recipient_roles)) : [];

            return [
                'enabled' => $policy->enabled,
                'dispatch_mode' => $policy->dispatch_mode === 'auto' ? 'auto' : 'manual',
                'recipient_roles' => $roles,
            ];
        }

        return [
            'enabled' => true,
            'dispatch_mode' => $channel === CommunicationChannel::InApp ? 'auto' : 'manual',
            'recipient_roles' => [],
        ];
    }

    /**
     * Format Party contact options for document sharing, scoped strictly to tenant and consent.
     *
     * @param  list<array{role: string, label: string, party?: Party|null, name?: string|null, email?: string|null, mobile?: string|null}>  $candidates
     * @return list<array{
     *     role: string,
     *     label: string,
     *     name: string,
     *     email: string|null,
     *     mobile: string|null,
     *     consents: array{email: bool, sms: bool, whatsapp: bool}
     * }>
     */
    public function formatEligibleDocumentRecipients(
        Company $company,
        string $subjectType,
        string $subjectId,
        string $eventCode,
        array $candidates,
    ): array {
        $result = [];
        $seen = [];

        foreach ($candidates as $candidate) {
            $party = $candidate['party'] ?? null;
            if ($party instanceof Party && $party->company_id !== $company->id) {
                continue;
            }

            $name = trim((string) ($candidate['name'] ?? ($party !== null ? $party->name : '')));
            $email = filled($candidate['email'] ?? null)
                ? trim((string) $candidate['email'])
                : ($party !== null && filled($party->email) ? trim((string) $party->email) : null);
            $mobile = filled($candidate['mobile'] ?? null)
                ? trim((string) $candidate['mobile'])
                : ($party !== null && filled($party->contact_number) ? trim((string) $party->contact_number) : null);

            if ($name === '' && $email === null && $mobile === null) {
                continue;
            }

            $dedupe = $candidate['role'].'|'.($email ?? '').'|'.($mobile ?? '');
            if (isset($seen[$dedupe])) {
                continue;
            }
            $seen[$dedupe] = true;

            $consentType = $party instanceof Party ? 'party' : $subjectType;
            $consentId = $party instanceof Party ? $party->id : $subjectId;

            $result[] = [
                'role' => $candidate['role'],
                'label' => $candidate['label'],
                'name' => $name !== '' ? $name : $candidate['label'],
                'email' => $email,
                'mobile' => $mobile,
                'consent_subject_type' => $consentType,
                'consent_subject_id' => $consentId,
                'consents' => [
                    'email' => $this->consent->allowsExternalDelivery($company, CommunicationChannel::Email, $consentType, $consentId, $eventCode)
                        || ($consentType !== $subjectType && $this->consent->allowsExternalDelivery($company, CommunicationChannel::Email, $subjectType, $subjectId, $eventCode)),
                    'sms' => $this->consent->allowsExternalDelivery($company, CommunicationChannel::Sms, $consentType, $consentId, $eventCode)
                        || ($consentType !== $subjectType && $this->consent->allowsExternalDelivery($company, CommunicationChannel::Sms, $subjectType, $subjectId, $eventCode)),
                    'whatsapp' => $this->consent->allowsExternalDelivery($company, CommunicationChannel::WhatsApp, $consentType, $consentId, $eventCode)
                        || ($consentType !== $subjectType && $this->consent->allowsExternalDelivery($company, CommunicationChannel::WhatsApp, $subjectType, $subjectId, $eventCode)),
                ],
            ];
        }

        return $result;
    }
}
