<?php

declare(strict_types=1);

namespace App\Domains\Partload;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadInwardLine;
use App\Models\PartloadMainChallan;
use App\Models\User;

/**
 * Branch Dashboard Partload operational snapshot (no operational profit calculation).
 */
final class PartloadOperationalOverview
{
    public function __construct(
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @return array{
     *     entitled: bool,
     *     can_view_bilties: bool,
     *     can_view_challans: bool,
     *     can_view_deliveries: bool,
     *     can_view_inwards: bool,
     *     metrics: array{
     *         bilties_pending_loading: int|null,
     *         open_challans: int|null,
     *         standalone_challans: int|null,
     *         open_main_challans: int|null,
     *         pending_deliveries: int|null,
     *         pending_forward: int|null,
     *         inward_pending: int|null
     *     },
     *     links: array<string, string|null>
     * }|null
     */
    public function forBranch(Company $company, Branch $branch, User $actor): ?array
    {
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)) {
            return null;
        }

        $canViewBilties = $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch);
        $canViewChallans = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_VIEW, $company, $branch);
        $canViewDeliveries = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_DELIVERY_RECEIPTS)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_VIEW, $company, $branch);
        $canViewInwards = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INWARDS)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_INWARD_VIEW, $company, $branch);

        $biltiesPendingLoading = null;
        $openChallans = null;
        $standaloneChallans = null;
        $openMainChallans = null;
        $pendingDeliveries = null;
        $pendingForward = null;

        if ($canViewChallans) {
            $biltiesPendingLoading = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->where('workflow_context', LrWorkflowContext::Partload->value)
                ->where('status', LrStatus::Pending->value)
                ->whereNull('deleted_at')
                ->whereDoesntHave('partloadChallanLines', function ($query): void {
                    $query->whereNull('deleted_at')
                        ->whereHas('challan', fn ($c) => $c->whereNull('deleted_at')->where('status', '!=', PartloadChallanStatus::Cancelled->value));
                })
                ->count();

            $openChallans = PartloadChallan::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->whereIn('status', [
                    PartloadChallanStatus::Created->value,
                    PartloadChallanStatus::InProgress->value,
                ])
                ->count();

            $standaloneChallans = PartloadChallan::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->where('status', PartloadChallanStatus::Created->value)
                ->count();

            $openMainChallans = PartloadMainChallan::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->where('status', '!=', PartloadMainChallanStatus::Cancelled->value)
                ->count();
        }

        if ($canViewDeliveries) {
            $pendingDeliveries = PartloadInwardLine::query()
                ->join('partload_inward_registers', 'partload_inward_registers.id', '=', 'partload_inward_lines.partload_inward_register_id')
                ->where('partload_inward_lines.company_id', $company->id)
                ->whereNull('partload_inward_lines.deleted_at')
                ->where('partload_inward_lines.disposition', PartloadInwardDisposition::Delivery->value)
                ->where('partload_inward_lines.status', PartloadInwardLineStatus::Pending->value)
                ->where('partload_inward_registers.company_id', $company->id)
                ->where('partload_inward_registers.branch_id', $branch->id)
                ->whereNull('partload_inward_registers.deleted_at')
                ->whereDoesntHave('deliveryReceipt')
                ->count();
        }

        if ($canViewInwards) {
            $pendingForward = PartloadInwardLine::query()
                ->join('partload_inward_registers', 'partload_inward_registers.id', '=', 'partload_inward_lines.partload_inward_register_id')
                ->where('partload_inward_lines.company_id', $company->id)
                ->whereNull('partload_inward_lines.deleted_at')
                ->where('partload_inward_lines.disposition', PartloadInwardDisposition::Forward->value)
                ->where('partload_inward_lines.status', PartloadInwardLineStatus::Pending->value)
                ->where('partload_inward_registers.company_id', $company->id)
                ->where('partload_inward_registers.branch_id', $branch->id)
                ->whereNull('partload_inward_registers.deleted_at')
                ->count();
        }

        $inwardPending = ($canViewInwards && $canViewDeliveries && $pendingForward !== null && $pendingDeliveries !== null)
            ? $pendingForward + $pendingDeliveries
            : null;

        return [
            'entitled' => true,
            'can_view_bilties' => $canViewBilties,
            'can_view_challans' => $canViewChallans,
            'can_view_deliveries' => $canViewDeliveries,
            'can_view_inwards' => $canViewInwards,
            'metrics' => [
                'bilties_pending_loading' => $biltiesPendingLoading,
                'open_challans' => $openChallans,
                'standalone_challans' => $standaloneChallans,
                'open_main_challans' => $openMainChallans,
                'pending_deliveries' => $pendingDeliveries,
                'pending_forward' => $pendingForward,
                'inward_pending' => $inwardPending,
            ],
            'links' => [
                'bilties' => $canViewBilties ? route('branch.partload.bilties.index', absolute: false) : null,
                'pending_loading' => $canViewChallans ? route('branch.partload.pending-loading.index', absolute: false) : null,
                'challans' => $canViewChallans ? route('branch.partload.challans.index', absolute: false) : null,
                'inwards' => $canViewInwards ? route('branch.partload.inwards.index', absolute: false) : null,
                'pending_delivery' => $canViewDeliveries ? route('branch.partload.pending-delivery.index', absolute: false) : null,
                'reports' => $canViewBilties ? route('branch.partload.reports.index', absolute: false) : null,
            ],
        ];
    }
}
