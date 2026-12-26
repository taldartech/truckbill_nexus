<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Broker\BrokerOperationalOverview;
use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Trip\OwnFleetOperationalOverview;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\Partload\PartloadOperationalOverview;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadDeliveryReceipt;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Models\VehicleServiceSchedule;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Session-scoped Branch Dashboard payload. Operational actions stay on module screens.
 */
final class BranchDashboardService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly OwnFleetOperationalOverview $ownFleet = new OwnFleetOperationalOverview,
        private readonly BrokerOperationalOverview $broker = new BrokerOperationalOverview,
        private readonly PartloadOperationalOverview $partload = new PartloadOperationalOverview,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forBranch(Company $company, Branch $branch, User $actor, DashboardPeriod $period): array
    {
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        $contexts = $this->entitledWorkflowContexts($company, $actor, $branch, $capabilities);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $canViewInvoices = $this->canViewAnyInvoice($company, $actor, $branch, $capabilities);
        $canViewHires = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_VIEW, $company, $branch);

        $byContext = $this->aggregation->biltyTotalsByContext([$company->id], $branch->id, $contexts, $period);
        $bilties = $this->sumBiltyTotals($byContext);
        $includeCustomBroker = in_array(LrWorkflowContext::Broker->value, $contexts, true);
        $invoices = $canViewInvoices
            ? $this->aggregation->invoiceTotals([$company->id], $branch->id, $contexts, $includeCustomBroker, $period)
            : null;
        $collected = $canViewInvoices && $maySeeFreight
            ? $this->aggregation->collectedTotal([$company->id], $branch->id, $contexts, $includeCustomBroker, $period)
            : null;

        $ownFleet = $this->ownFleet->forBranch($company, $branch, $actor);
        $broker = $this->broker->forBranch($company, $branch, $actor);
        $partload = $this->partload->forBranch($company, $branch, $actor);

        $hire = $canViewHires && $maySeeFreight
            ? $this->aggregation->hireTotals([$company->id], $branch->id, $period)
            : null;
        $tripExpenses = $ownFleet !== null && $maySeeFreight
            ? $this->aggregation->tripExpenseTotal([$company->id], $branch->id, $period)
            : null;

        $freightExpenses = DecimalMoney::zero();
        if ($hire !== null) {
            $freightExpenses = bcadd($freightExpenses, $hire['hire_cost'], 2);
        }
        if ($tripExpenses !== null) {
            $freightExpenses = bcadd($freightExpenses, $tripExpenses, 2);
        }

        $bookedFreight = $maySeeFreight ? $bilties['freight'] : null;
        $grossProfit = $maySeeFreight && $bookedFreight !== null
            ? bcsub($bookedFreight, $freightExpenses, 2)
            : null;

        $ownFleetFreight = $byContext[LrWorkflowContext::OwnFleet->value]['freight'] ?? DecimalMoney::zero();
        $brokerFreight = $byContext[LrWorkflowContext::Broker->value]['freight'] ?? DecimalMoney::zero();
        $partloadCollected = $maySeeFreight && $canViewInvoices
            ? $this->aggregation->collectedTotal(
                [$company->id],
                $branch->id,
                [LrWorkflowContext::Partload->value],
                false,
                $period,
            )
            : null;

        $trend = $this->aggregation->monthlyTrend(
            [$company->id],
            $branch->id,
            $contexts,
            $includeCustomBroker && $canViewInvoices && $maySeeFreight,
            $period,
        );
        if (! $maySeeFreight) {
            $trend = array_map(static function (array $point): array {
                $point['invoiced'] = null;

                return $point;
            }, $trend);
        }

        return [
            'period' => $period->toArray(),
            'can_view_freight' => $maySeeFreight,
            'common' => [
                'bilties' => $bilties['count'],
                'pending_invoices' => $invoices['pending_count'] ?? null,
                'outstanding_receivables' => $maySeeFreight ? ($invoices['outstanding'] ?? null) : null,
                'outstanding_payables' => $hire['outstanding'] ?? null,
                'booked_freight' => $bookedFreight,
                'invoiced_revenue' => $maySeeFreight ? ($invoices['invoiced'] ?? null) : null,
                'collected' => $collected,
                'freight_expenses' => $maySeeFreight ? $freightExpenses : null,
                'gross_profit' => $grossProfit,
            ],
            'ownFleet' => $ownFleet === null ? null : [
                ...$ownFleet,
                'financials' => $maySeeFreight ? [
                    'freight_revenue' => $ownFleetFreight,
                    'trip_expenses' => $tripExpenses,
                    'trip_profitability' => $tripExpenses === null
                        ? null
                        : bcsub($ownFleetFreight, $tripExpenses, 2),
                ] : null,
                'alerts' => $this->ownFleetAlerts($company, $branch, $capabilities),
            ],
            'broker' => $broker === null ? null : [
                ...$broker,
                'metrics' => [
                    ...$broker['metrics'],
                    'pending_memo' => $this->pendingMemoCount($company, $branch),
                    'pending_invoices' => $canViewInvoices
                        ? $this->aggregation->invoiceTotals(
                            [$company->id],
                            $branch->id,
                            [LrWorkflowContext::Broker->value],
                            true,
                            $period,
                        )['pending_count']
                        : null,
                ],
                'financials' => $maySeeFreight ? [
                    'freight_revenue' => $brokerFreight,
                    'lorry_hire_expenses' => $hire['hire_cost'] ?? null,
                    'transporter_outstanding' => $hire['outstanding'] ?? null,
                    'gross_profitability' => $hire === null
                        ? null
                        : bcsub($hire['hired_freight'], $hire['hire_cost'], 2),
                ] : null,
            ],
            'partload' => $partload === null ? null : [
                ...$partload,
                'metrics' => [
                    ...$partload['metrics'],
                    'total_bilties' => $byContext[LrWorkflowContext::Partload->value]['count'] ?? 0,
                    'in_transit' => LorryReceipt::query()
                        ->where('company_id', $company->id)
                        ->where('branch_id', $branch->id)
                        ->where('workflow_context', LrWorkflowContext::Partload->value)
                        ->where('status', LrStatus::InProgress->value)
                        ->count(),
                    'delivery_receipts' => $partload['can_view_deliveries']
                        ? PartloadDeliveryReceipt::query()
                            ->where('company_id', $company->id)
                            ->where('branch_id', $branch->id)
                            ->count()
                        : null,
                ],
                'financials' => $partloadCollected === null ? null : [
                    'freight_collection' => $partloadCollected,
                ],
            ],
            'recent' => $this->recentBilties($company, $branch, $contexts, $maySeeFreight),
            'trend' => $trend,
            'alerts' => $this->alerts($ownFleet, $broker, $partload),
        ];
    }

    /**
     * @param  array<string, array{count: int, freight: numeric-string}>  $byContext
     * @return array{count: int, freight: numeric-string}
     */
    private function sumBiltyTotals(array $byContext): array
    {
        $count = 0;
        $freight = DecimalMoney::zero();
        foreach ($byContext as $row) {
            $count += $row['count'];
            $freight = bcadd($freight, $row['freight'], 2);
        }

        return ['count' => $count, 'freight' => $freight];
    }

    /**
     * @return list<string>
     */
    private function entitledWorkflowContexts(
        Company $company,
        User $actor,
        Branch $branch,
        CompanyCapabilityResolver $capabilities,
    ): array {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch)
            && (int) $actor->id !== (int) $company->owner_user_id) {
            return [];
        }

        $contexts = [];
        if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
            $contexts[] = LrWorkflowContext::OwnFleet->value;
        }
        if ($capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)) {
            $contexts[] = LrWorkflowContext::Broker->value;
        }
        if ($capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)) {
            $contexts[] = LrWorkflowContext::Partload->value;
        }

        return $contexts;
    }

    private function canViewAnyInvoice(
        Company $company,
        User $actor,
        Branch $branch,
        CompanyCapabilityResolver $capabilities,
    ): bool {
        $ownFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
        $broker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $partload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);

        return $ownFleet || $broker || $partload || (int) $actor->id === (int) $company->owner_user_id;
    }

    private function pendingMemoCount(Company $company, Branch $branch): int
    {
        return LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', LrStatus::Delivered->value)
            ->where(function (Builder $outer): void {
                $outer->whereDoesntHave('delivery', fn (Builder $delivery) => $delivery->whereNull('deleted_at'))
                    ->orWhereHas('delivery', function (Builder $delivery): void {
                        $delivery->whereNull('deleted_at')
                            ->where(function (Builder $inner): void {
                                $inner->whereNull('memo_number')
                                    ->orWhere('memo_number', '')
                                    ->orWhere('status', BrokerDeliveryStatus::Pending->value);
                            });
                    });
            })
            ->count();
    }

    /**
     * @return array{document_expiries: int, maintenance_alerts: int}
     */
    private function ownFleetAlerts(Company $company, Branch $branch, CompanyCapabilityResolver $capabilities): array
    {
        $horizon = CompanyBusinessClock::now($company)->addDays(30)->toDateString();

        $documents = 0;
        if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            $documents = VehicleDocument::query()
                ->where('company_id', $company->id)
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $horizon)
                ->whereHas('vehicle', function (Builder $vehicle) use ($company, $branch): void {
                    $vehicle->where('company_id', $company->id)
                        ->where(function (Builder $scope) use ($branch): void {
                            $scope->whereNull('branch_id')->orWhere('branch_id', $branch->id);
                        });
                })
                ->count();
        }

        $maintenance = 0;
        if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)) {
            $maintenance = VehicleServiceSchedule::query()
                ->where('company_id', $company->id)
                ->whereIn('status', [ServiceScheduleStatus::Due->value, ServiceScheduleStatus::Overdue->value])
                ->where(function (Builder $query) use ($branch): void {
                    $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
                })
                ->count();
        }

        return [
            'document_expiries' => $documents,
            'maintenance_alerts' => $maintenance,
        ];
    }

    /**
     * @param  list<string>  $contexts
     * @return list<array<string, mixed>>
     */
    private function recentBilties(Company $company, Branch $branch, array $contexts, bool $maySeeFreight): array
    {
        if ($contexts === []) {
            return [];
        }

        $receipts = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('workflow_context', $contexts)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->orderByDesc('lr_date')
            ->orderByDesc('lr_number')
            ->limit(8)
            ->get(['id', 'lr_number', 'lr_date', 'workflow_context', 'status', 'freight_total']);

        $rows = [];
        foreach ($receipts as $receipt) {
            $rows[] = [
                'id' => $receipt->id,
                'lr_number' => $receipt->lr_number,
                'lr_date' => $receipt->lr_date?->toDateString(),
                'workflow_context' => $receipt->workflow_context->value,
                'status' => $receipt->status->value,
                'freight_total' => $maySeeFreight ? DecimalMoney::normalize($receipt->freight_total) : null,
                'href' => route('branch.lorry-receipts.show', ['lorryReceipt' => $receipt->id], absolute: false),
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $ownFleet
     * @param  array<string, mixed>|null  $broker
     * @param  array<string, mixed>|null  $partload
     * @return list<array{label: string, count: int, href: string|null}>
     */
    private function alerts(?array $ownFleet, ?array $broker, ?array $partload): array
    {
        $alerts = [];

        if (($broker['metrics']['bilty_awaiting_hire'] ?? 0) > 0) {
            $alerts[] = [
                'label' => 'Bilties awaiting Lorry Hire',
                'count' => (int) $broker['metrics']['bilty_awaiting_hire'],
                'href' => $broker['links']['awaiting_hire'] ?? null,
            ];
        }
        if (($ownFleet['metrics']['trips_pending'] ?? 0) > 0) {
            $alerts[] = [
                'label' => 'Pending OwnFleet trips',
                'count' => (int) $ownFleet['metrics']['trips_pending'],
                'href' => $ownFleet['links']['pending_bilties'] ?? null,
            ];
        }
        if (($partload['metrics']['bilties_pending_loading'] ?? 0) > 0) {
            $alerts[] = [
                'label' => 'Partload pending loading',
                'count' => (int) $partload['metrics']['bilties_pending_loading'],
                'href' => $partload['links']['pending_loading'] ?? null,
            ];
        }

        return $alerts;
    }
}
