<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Maintenance\MaintenanceMasterService;
use App\Domains\OwnFleetAssets\Maintenance\ServiceScheduleService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTaskMaster;
use App\Models\VehicleServiceSchedule;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Multi-Schedule Vehicle Service Planning Controller (§48, §52–§56).
 */
final class ServiceScheduleController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FleetAssetAccess $fleetAccess,
        private readonly ServiceScheduleService $schedules,
        private readonly MaintenanceMasterService $masters,
        private readonly CompanyCapabilityResolver $capabilities,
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
            'vehicle_id' => $request->string('vehicle_id')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
        ];

        $page = $this->schedules->paginate($actor, $company, $branch, $filters);
        $today = CompanyBusinessClock::today($company);
        $canSchedule = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_SCHEDULE);

        $rows = [];
        foreach ($page->items() as $s) {
            /** @var VehicleServiceSchedule $s */
            if (filled($filters['status'] ?? null) && $s->status->value !== $filters['status']) {
                continue;
            }
            $rows[] = [
                'id' => $s->id,
                'vehicle_id' => $s->vehicle_id,
                'vehicle_number' => $s->vehicle->registration_number,
                'current_odometer_km' => $s->vehicle->current_odometer_km !== null ? (string) $s->vehicle->current_odometer_km : null,
                'schedule_title' => $s->schedule_title,
                'category_name' => $s->category?->name,
                'task_name' => $s->task?->name,
                'schedule_basis' => $s->schedule_basis,
                'interval_days' => $s->interval_days,
                'interval_km' => $s->interval_km !== null ? (string) $s->interval_km : null,
                'last_service_date' => $s->last_service_date?->toDateString(),
                'last_service_odometer_km' => $s->last_service_odometer_km !== null ? (string) $s->last_service_odometer_km : null,
                'next_due_date' => $s->next_due_date?->toDateString(),
                'next_due_odometer_km' => $s->next_due_odometer_km !== null ? (string) $s->next_due_odometer_km : null,
                'status' => $s->status->value,
                'status_label' => $s->status->label(),
                'service_instructions' => $s->service_instructions,
            ];
        }

        $vehicles = app(VehicleOptionQuery::class)->forBranch(
            company: $company,
            branch: $branch,
            limit: 150,
            ownerships: [VehicleOwnership::Own],
            activeOnly: true,
        );

        return Inertia::render('branch/fleet/service-schedules/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => $today,
            'can_schedule' => $canSchedule,
            'filters' => $filters,
            'schedules' => [
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'options' => [
                'statuses' => ServiceScheduleStatus::options(),
                'vehicles' => $vehicles,
                'categories' => $this->masters->categories($company, true)->map(static fn (MaintenanceCategory $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                ])->values()->all(),
                'tasks' => $this->masters->tasks($company, true)->map(static fn (MaintenanceTaskMaster $t): array => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'recommended_interval_days' => $t->recommended_interval_days,
                    'recommended_interval_km' => $t->recommended_interval_km !== null ? (string) $t->recommended_interval_km : null,
                    'standard_instructions' => $t->standard_instructions,
                ])->values()->all(),
            ],
            'links' => [
                'index' => route('branch.fleet.service-schedules.index', absolute: false),
                'store' => route('branch.fleet.service-schedules.store', absolute: false),
                'maintenance' => route('branch.fleet.maintenance.index', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'maintenance_category_id' => ['nullable', 'uuid'],
            'maintenance_task_id' => ['nullable', 'uuid'],
            'schedule_title' => ['required', 'string', 'max:160'],
            'schedule_basis' => ['required', Rule::in(['date', 'kilometres', 'both', 'first_of'])],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'interval_km' => ['nullable', 'numeric', 'min:1'],
            'lead_days' => ['nullable', 'integer', 'min:0', 'max:180'],
            'lead_km' => ['nullable', 'numeric', 'min:0'],
            'last_service_date' => ['nullable', 'date'],
            'last_service_odometer_km' => ['nullable', 'numeric', 'min:0'],
            'next_due_date' => ['nullable', 'date'],
            'next_due_odometer_km' => ['nullable', 'numeric', 'min:0'],
            'service_instructions' => ['nullable', 'string', 'max:1000'],
        ]);

        $schedule = $this->schedules->create($actor, $company, $branch, $data);

        return back()->with('success', "Service schedule [{$schedule->schedule_title}] saved.");
    }

    public function cancel(Request $request, VehicleServiceSchedule $schedule, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($schedule->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'cancelled_reason' => ['required', 'string', 'max:300'],
        ]);

        $this->schedules->cancel($actor, $company, $branch, $schedule, $data['cancelled_reason']);

        return back()->with('success', "Cancelled service schedule [{$schedule->schedule_title}].");
    }
}
