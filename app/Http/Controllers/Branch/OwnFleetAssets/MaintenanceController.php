<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceWorkflowMode;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Maintenance\MaintenanceMasterService;
use App\Domains\OwnFleetAssets\Maintenance\VehicleMaintenanceService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTaskMaster;
use App\Models\PaymentMode;
use App\Models\SparePart;
use App\Models\StoreStockBalance;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleServiceSchedule;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Vehicle Maintenance Controller — Quick Entry, Preventive, Corrective & Breakdown Management (§44–§56).
 */
final class MaintenanceController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FleetAssetAccess $fleetAccess,
        private readonly VehicleMaintenanceService $maintenance,
        private readonly MaintenanceMasterService $masters,
        private readonly PermissionAuthorizer $authorizer,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly FreightAmountPresentation $freightPresentation,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'maintenance_management',
            requireMutation: false,
        );

        $filters = [
            'search' => $request->string('search')->toString() ?: null,
            'workflow_mode' => $request->string('workflow_mode')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'vehicle_id' => $request->string('vehicle_id')->toString() ?: null,
        ];

        $page = $this->maintenance->paginate($actor, $company, $branch, $filters);
        $today = CompanyBusinessClock::today($company);
        $maySeeAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $canSchedule = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_SCHEDULE);
        $canComplete = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_COMPLETE);
        $canIssueParts = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVENTORY)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_INVENTORY_ISSUE);

        $categories = $this->masters->categories($company, false);
        $tasks = $this->masters->tasks($company, false);

        $vehicles = app(VehicleOptionQuery::class)->forBranch(
            company: $company,
            branch: $branch,
            limit: 150,
            ownerships: [VehicleOwnership::Own],
            activeOnly: true,
        );

        $vehicleOdoMap = [];
        $ownVehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', VehicleOwnership::Own->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'registration_number', 'current_odometer_km', 'operational_status']);
        foreach ($ownVehicles as $v) {
            $vehicleOdoMap[$v->id] = [
                'current_odometer_km' => $v->current_odometer_km !== null ? (string) $v->current_odometer_km : '0',
                'operational_status' => $v->operational_status->label(),
            ];
        }

        $activeTrips = [];
        $tripRows = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('status', [TripStatus::Pending->value, TripStatus::InProgress->value])
            ->whereNull('deleted_at')
            ->with(['vehicle', 'lorryReceipt'])
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();
        foreach ($tripRows as $t) {
            /** @var Trip $t */
            $activeTrips[] = [
                'id' => $t->id,
                'trip_number' => $t->lorryReceipt->lr_number,
                'vehicle_id' => $t->vehicle_id,
                'vehicle_number' => $t->vehicle?->registration_number,
                'driver_party_id' => $t->driver_party_id,
            ];
        }

        $pendingSchedules = [];
        $pendingScheduleRows = VehicleServiceSchedule::query()
            ->where('company_id', $company->id)
            ->whereIn('status', [ServiceScheduleStatus::Upcoming->value, ServiceScheduleStatus::Due->value, ServiceScheduleStatus::Overdue->value])
            ->whereNull('deleted_at')
            ->orderBy('next_due_date')
            ->limit(200)
            ->get();
        foreach ($pendingScheduleRows as $s) {
            /** @var VehicleServiceSchedule $s */
            $pendingSchedules[] = [
                'id' => $s->id,
                'vehicle_id' => $s->vehicle_id,
                'schedule_title' => $s->schedule_title,
                'maintenance_category_id' => $s->maintenance_category_id,
                'maintenance_task_id' => $s->maintenance_task_id,
                'interval_days' => $s->interval_days,
                'interval_km' => $s->interval_km !== null ? (string) $s->interval_km : null,
                'next_due_date' => $s->next_due_date?->toDateString(),
                'next_due_odometer_km' => $s->next_due_odometer_km !== null ? (string) $s->next_due_odometer_km : null,
            ];
        }

        $stores = [];
        $storeRows = FleetStore::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();
        foreach ($storeRows as $s) {
            /** @var FleetStore $s */
            $stores[] = ['id' => $s->id, 'store_code' => $s->store_code, 'name' => $s->name];
        }

        $parts = [];
        $partRows = SparePart::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotIn('part_classification', ['tyre', 'battery'])
            ->orderBy('name')
            ->limit(200)
            ->get();
        foreach ($partRows as $p) {
            /** @var SparePart $p */
            $parts[] = [
                'id' => $p->id,
                'part_code' => $p->part_code,
                'name' => $p->name,
                'uom' => $p->unit_of_measurement,
            ];
        }

        $stockBalances = [];
        $balanceRows = StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->get(['store_id', 'spare_part_id', 'physical_qty', 'reserved_qty', 'weighted_avg_cost']);
        foreach ($balanceRows as $b) {
            /** @var StoreStockBalance $b */
            $phys = FleetDecimal::scale((string) $b->physical_qty, 3);
            $res = FleetDecimal::scale((string) $b->reserved_qty, 3);
            $stockBalances[] = [
                'store_id' => $b->store_id,
                'spare_part_id' => $b->spare_part_id,
                'available_qty' => bcsub($phys, $res, 3),
                'average_cost' => (string) $b->weighted_avg_cost,
            ];
        }

        $vendors = app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::GeneralVendor, 150);
        $drivers = app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::Driver, 150);

        $accounts = [];
        $accountRows = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(static fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
            ->orderBy('name')
            ->get();
        foreach ($accountRows as $a) {
            /** @var BankCashAccount $a */
            $accounts[] = [
                'id' => $a->id,
                'name' => $a->name,
                'account_type' => $a->account_kind,
            ];
        }

        $paymentModes = [];
        $pmRows = PaymentMode::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        foreach ($pmRows as $m) {
            /** @var PaymentMode $m */
            $paymentModes[] = ['id' => $m->id, 'name' => $m->name];
        }

        $rows = [];
        foreach ($page->items() as $record) {
            /** @var VehicleMaintenanceRecord $record */
            $partItems = [];
            foreach ($record->parts as $p) {
                $partItems[] = [
                    'part_name' => $p->sparePart->name,
                    'part_code' => $p->sparePart->part_code,
                    'store_name' => $p->store->name,
                    'quantity' => (string) $p->quantity,
                    'total_cost' => (string) $p->total_cost,
                ];
            }
            $rows[] = [
                'id' => $record->id,
                'record_number' => $record->record_number,
                'workflow_mode' => $record->workflow_mode->value,
                'workflow_mode_label' => $record->workflow_mode->label(),
                'status' => $record->status->value,
                'status_label' => $record->status->label(),
                'priority' => $record->priority,
                'vehicle_id' => $record->vehicle_id,
                'vehicle_number' => $record->vehicle->registration_number,
                'category_name' => $record->category?->name,
                'task_name' => $record->task?->name,
                'reported_date' => $record->reported_date->toDateString(),
                'maintenance_date' => $record->maintenance_date?->toDateString(),
                'completed_date' => $record->completed_date?->toDateString(),
                'odometer_km' => (string) $record->odometer_km,
                'closing_odometer_km' => $record->closing_odometer_km !== null ? (string) $record->closing_odometer_km : null,
                'work_description' => $record->work_description,
                'fault_description' => $record->fault_description,
                'breakdown_location' => $record->breakdown_location,
                'trip_number' => $record->trip !== null ? $record->trip->lorryReceipt->lr_number : null,
                'driver_name' => $record->driver?->name,
                'vendor_name' => $record->vendor?->name,
                'vendor_invoice_number' => $record->vendor_invoice_number,
                'expense_attribution' => $record->expense_attribution,
                'payment_status' => $record->payment_status,
                'parts_cost_total' => $this->freightPresentation->presentAmount($record->parts_cost_total, $maySeeAmounts),
                'labour_charges' => $this->freightPresentation->presentAmount($record->labour_charges, $maySeeAmounts),
                'external_service_charges' => $this->freightPresentation->presentAmount($record->external_service_charges, $maySeeAmounts),
                'other_charges' => $this->freightPresentation->presentAmount($record->other_charges, $maySeeAmounts),
                'total_cost' => $this->freightPresentation->presentAmount($record->total_cost, $maySeeAmounts),
                'next_service' => $record->nextServiceSchedule !== null ? [
                    'schedule_title' => $record->nextServiceSchedule->schedule_title,
                    'next_due_date' => $record->nextServiceSchedule->next_due_date?->toDateString(),
                    'next_due_odometer_km' => $record->nextServiceSchedule->next_due_odometer_km !== null ? (string) $record->nextServiceSchedule->next_due_odometer_km : null,
                ] : null,
                'parts' => $partItems,
            ];
        }

        $categoryOptions = [];
        foreach ($categories as $c) {
            $categoryOptions[] = [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'is_active' => $c->is_active,
            ];
        }

        $taskOptions = [];
        foreach ($tasks as $t) {
            $taskOptions[] = [
                'id' => $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'category_id' => $t->maintenance_category_id,
                'category_name' => $t->category?->name,
                'expected_labour_amount' => (string) $t->expected_labour_amount,
                'recommended_interval_days' => $t->recommended_interval_days,
                'recommended_interval_km' => $t->recommended_interval_km !== null ? (string) $t->recommended_interval_km : null,
                'standard_instructions' => $t->standard_instructions,
                'is_active' => $t->is_active,
            ];
        }

        return Inertia::render('branch/fleet/maintenance/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => $today,
            'may_see_amounts' => $maySeeAmounts,
            'can_schedule' => $canSchedule,
            'can_complete' => $canComplete,
            'can_issue_parts' => $canIssueParts,
            'filters' => $filters,
            'records' => [
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'options' => [
                'workflow_modes' => MaintenanceWorkflowMode::options(),
                'statuses' => MaintenanceStatus::options(),
                'vehicles' => $vehicles,
                'vehicle_odo_map' => $vehicleOdoMap,
                'categories' => $categoryOptions,
                'tasks' => $taskOptions,
                'pending_schedules' => $pendingSchedules,
                'active_trips' => $activeTrips,
                'stores' => $stores,
                'parts' => $parts,
                'stock_balances' => $stockBalances,
                'vendors' => $vendors,
                'drivers' => $drivers,
                'accounts' => $accounts,
                'payment_modes' => $paymentModes,
            ],
            'links' => [
                'index' => route('branch.fleet.maintenance.index', absolute: false),
                'store' => route('branch.fleet.maintenance.store', absolute: false),
                'schedules' => route('branch.fleet.service-schedules.index', absolute: false),
                'category_store' => route('branch.fleet.maintenance.categories.store', absolute: false),
                'task_store' => route('branch.fleet.maintenance.tasks.store', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'workflow_mode' => ['required', Rule::in(['quick', 'preventive', 'corrective', 'breakdown'])],
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high', 'critical'])],
            'complete_immediately' => ['sometimes', 'boolean'],
            'awaiting_parts' => ['sometimes', 'boolean'],
            'maintenance_category_id' => ['nullable', 'uuid'],
            'maintenance_task_id' => ['nullable', 'uuid'],
            'service_schedule_id' => ['nullable', 'uuid'],
            'reported_date' => ['nullable', 'date'],
            'maintenance_date' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'reported_by_name' => ['nullable', 'string', 'max:120'],
            'work_description' => ['required', 'string', 'max:1500'],
            'fault_description' => ['nullable', 'string', 'max:1500'],
            'breakdown_location' => ['nullable', 'string', 'max:200'],
            'driver_party_id' => ['nullable', 'uuid'],
            'trip_id' => ['nullable', 'uuid'],
            'assistance_required' => ['nullable', 'string', 'max:200'],
            'downtime_hours' => ['nullable', 'numeric', 'min:0'],
            'resolution_notes' => ['nullable', 'string', 'max:1000'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'vendor_invoice_number' => ['nullable', 'string', 'max:100'],
            'labour_charges' => ['nullable', 'numeric', 'min:0'],
            'external_service_charges' => ['nullable', 'numeric', 'min:0'],
            'other_charges' => ['nullable', 'numeric', 'min:0'],
            'expense_attribution' => ['nullable', Rule::in(['company_direct', 'vendor_credit', 'driver_paid', 'trip_attributed'])],
            'payment_status' => ['nullable', Rule::in(['credit', 'partial', 'paid', 'n_a'])],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'parts' => ['nullable', 'array'],
            'parts.*.store_id' => ['required_with:parts', 'uuid'],
            'parts.*.spare_part_id' => ['required_with:parts', 'uuid'],
            'parts.*.quantity' => ['required_with:parts', 'numeric', 'gt:0'],
            'schedule_next_service' => ['sometimes', 'boolean'],
            'next_service' => ['nullable', 'array'],
            'next_service.schedule_title' => ['nullable', 'string', 'max:160'],
            'next_service.schedule_basis' => ['nullable', Rule::in(['date', 'kilometres', 'both', 'first_of'])],
            'next_service.interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'next_service.interval_km' => ['nullable', 'numeric', 'min:1'],
            'next_service.next_due_date' => ['nullable', 'date'],
            'next_service.next_due_odometer_km' => ['nullable', 'numeric', 'min:0'],
            'next_service.service_instructions' => ['nullable', 'string', 'max:1000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'supporting_files' => ['nullable', 'array'],
            'supporting_files.*' => ['file', 'max:10240'],
        ]);

        /** @var list<UploadedFile> $files */
        $files = $request->file('supporting_files') ?? [];
        $record = $this->maintenance->recordMaintenance($actor, $company, $branch, $data, $files);

        return back()->with('success', "Maintenance {$record->record_number} recorded ({$record->status->label()}).");
    }

    public function complete(Request $request, VehicleMaintenanceRecord $record, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($record->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'completed_date' => ['nullable', 'date'],
            'closing_odometer_km' => ['required', 'numeric', 'min:0'],
            'downtime_hours' => ['nullable', 'numeric', 'min:0'],
            'resolution_notes' => ['nullable', 'string', 'max:1000'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'vendor_invoice_number' => ['nullable', 'string', 'max:100'],
            'labour_charges' => ['nullable', 'numeric', 'min:0'],
            'external_service_charges' => ['nullable', 'numeric', 'min:0'],
            'other_charges' => ['nullable', 'numeric', 'min:0'],
            'payment_status' => ['nullable', Rule::in(['credit', 'partial', 'paid', 'n_a'])],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'parts' => ['nullable', 'array'],
            'parts.*.store_id' => ['required_with:parts', 'uuid'],
            'parts.*.spare_part_id' => ['required_with:parts', 'uuid'],
            'parts.*.quantity' => ['required_with:parts', 'numeric', 'gt:0'],
            'schedule_next_service' => ['sometimes', 'boolean'],
            'next_service' => ['nullable', 'array'],
            'next_service.schedule_title' => ['nullable', 'string', 'max:160'],
            'next_service.schedule_basis' => ['nullable', Rule::in(['date', 'kilometres', 'both', 'first_of'])],
            'next_service.interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'next_service.interval_km' => ['nullable', 'numeric', 'min:1'],
            'next_service.next_due_date' => ['nullable', 'date'],
            'next_service.next_due_odometer_km' => ['nullable', 'numeric', 'min:0'],
            'next_service.service_instructions' => ['nullable', 'string', 'max:1000'],
            'supporting_files' => ['nullable', 'array'],
            'supporting_files.*' => ['file', 'max:10240'],
        ]);

        /** @var list<UploadedFile> $files */
        $files = $request->file('supporting_files') ?? [];
        $updated = $this->maintenance->complete($actor, $company, $branch, $record, $data, $files);

        return back()->with('success', "Completed {$updated->record_number}".($updated->schedule_next_service ? ' and scheduled next service.' : '.'));
    }

    public function cancel(Request $request, VehicleMaintenanceRecord $record, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($record->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'cancelled_reason' => ['required', 'string', 'max:500'],
        ]);

        $this->maintenance->cancel($actor, $company, $branch, $record, $data['cancelled_reason']);

        return back()->with('success', "Maintenance {$record->record_number} cancelled and issued parts reversed.");
    }

    public function storeCategory(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:300'],
        ]);

        $cat = $this->masters->createCategory($actor, $company, $branch, $data);

        return back()->with('success', "Added maintenance category [{$cat->name}].");
    }

    public function toggleCategory(Request $request, MaintenanceCategory $category, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:250'],
        ]);

        $this->masters->toggleCategory($actor, $company, $branch, $category, (bool) $data['is_active'], $data['remark']);

        return back()->with('success', 'Maintenance category updated.');
    }

    public function storeTask(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:140'],
            'maintenance_category_id' => ['nullable', 'uuid'],
            'standard_instructions' => ['nullable', 'string', 'max:1000'],
            'expected_labour_amount' => ['nullable', 'numeric', 'min:0'],
            'recommended_interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'recommended_interval_km' => ['nullable', 'numeric', 'min:1'],
        ]);

        $task = $this->masters->createTask($actor, $company, $branch, $data);

        return back()->with('success', "Added reusable maintenance task [{$task->name}].");
    }

    public function toggleTask(Request $request, MaintenanceTaskMaster $task, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:250'],
        ]);

        $this->masters->toggleTask($actor, $company, $branch, $task, (bool) $data['is_active'], $data['remark']);

        return back()->with('success', 'Maintenance task updated.');
    }
}
