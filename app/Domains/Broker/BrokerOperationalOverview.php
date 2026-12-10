<?php

namespace App\Domains\Broker;

use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\User;

/**
 * Branch Dashboard Broker operational snapshot.
 */
final class BrokerOperationalOverview
{
    public function __construct(
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @return array{
     *     entitled: bool,
     *     can_view_hires: bool,
     *     can_view_vouchers: bool,
     *     metrics: array{
     *         bilty_awaiting_hire: int|null,
     *         open_hires: int|null
     *     },
     *     links: array<string, string|null>
     * }|null
     */
    public function forBranch(Company $company, Branch $branch, User $actor): ?array
    {
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)) {
            return null;
        }

        $canViewHires = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE)
            && $this->authorizer->allowsCustomer(
                $actor,
                PermissionCodes::BROKER_LORRY_HIRE_VIEW,
                $company,
                $branch,
            );

        $canViewVouchers = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_VOUCHERS)
            && $this->authorizer->allowsCustomer(
                $actor,
                PermissionCodes::BROKER_VOUCHER_VIEW,
                $company,
                $branch,
            );

        $biltyAwaitingHire = null;
        $openHires = null;

        if ($canViewHires) {
            $biltyAwaitingHire = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('workflow_context', LrWorkflowContext::Broker->value)
                ->where('status', LrStatus::Pending->value)
                ->whereNull('deleted_at')
                ->whereDoesntHave('lorryHire', fn ($query) => $query->whereNull('deleted_at'))
                ->count();

            $openHires = LorryHire::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->whereIn('status', [
                    LorryHireStatus::Pending->value,
                    LorryHireStatus::Active->value,
                ])
                ->count();
        }

        return [
            'entitled' => true,
            'can_view_hires' => $canViewHires,
            'can_view_vouchers' => $canViewVouchers,
            'metrics' => [
                'bilty_awaiting_hire' => $biltyAwaitingHire,
                'open_hires' => $openHires,
            ],
            'links' => [
                'bilty_register' => route('branch.lorry-receipts.index', [
                    'ownership' => 'market',
                ], absolute: false),
                'awaiting_hire' => $canViewHires
                    ? route('branch.lorry-receipts.index', [
                        'ownership' => 'market',
                        'status' => LrStatus::Pending->value,
                        'without_lorry_hire' => 1,
                    ], absolute: false)
                    : null,
                'open_hires' => $canViewHires
                    ? route('branch.broker.lorry-hires.index', [
                        'status' => 'open',
                    ], absolute: false)
                    : null,
                'lorry_hires' => $canViewHires
                    ? route('branch.broker.lorry-hires.index', absolute: false)
                    : null,
                'vouchers' => $canViewVouchers
                    ? route('branch.broker.vouchers.index', absolute: false)
                    : null,
            ],
        ];
    }
}
