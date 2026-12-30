<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use App\Domains\OwnFleetAssets\Maintenance\MaintenanceMasterService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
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
use App\Models\JobCard;
use App\Models\JobCardPartItem;
use App\Models\JobCardTask;
use App\Models\SparePart;
use App\Models\StoreStockBalance;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class JobCardController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FleetAssetAccess $fleetAccess,
        private readonly JobCardService $jobCards,
        private readonly WorkshopService $workshops,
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
            'workshop_job_cards',
            requireMutation: false,
        );

        $filters = [
            'search' => $request->string('search')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'vehicle_id' => $request->string('vehicle_id')->toString() ?: null,
            'workshop_id' => $request->string('workshop_id')->toString() ?: null,
        ];

        $page = $this->jobCards->paginate($actor, $company, $branch, $filters);
        $maySeeAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $rows = [];
        foreach ($page->items() as $jc) {
            /** @var JobCard $jc */
            $rows[] = [
                'id' => $jc->id,
                'job_card_number' => $jc->job_card_number,
                'status' => $jc->status->value,
                'status_label' => $jc->status->label(),
                'priority' => $jc->priority,
                'workflow_type' => $jc->workflow_type,
                'vehicle_number' => $jc->vehicle->registration_number,
                'workshop_name' => $jc->workshop->name,
                'start_date' => $jc->start_date->toDateString(),
                'expected_completion_date' => $jc->expected_completion_date?->toDateString(),
                'completed_date' => $jc->completed_date?->toDateString(),
                'opening_odometer_km' => (string) $jc->opening_odometer_km,
                'actual_total_cost' => $this->freightPresentation->presentAmount($jc->actual_total_cost, $maySeeAmounts),
                'show_url' => route('branch.fleet.job-cards.show', [$jc], absolute: false),
            ];
        }

        $workshopOptions = [];
        foreach ($this->workshops->list($company, true) as $ws) {
            $workshopOptions[] = [
                'id' => $ws->id,
                'name' => $ws->name,
                'workshop_type' => $ws->workshop_type->value,
                'store_id' => $ws->associated_store_id,
            ];
        }

        return Inertia::render('branch/fleet/job-cards/index', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'today' => CompanyBusinessClock::today($company),
            'may_see_amounts' => $maySeeAmounts,
            'can_create' => $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS)
                && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_JOB_CARD_CREATE),
            'filters' => $filters,
            'job_cards' => [
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'options' => [
                'statuses' => JobCardStatus::options(),
                'vehicles' => app(VehicleOptionQuery::class)->forBranch(
                    company: $company,
                    branch: $branch,
                    limit: 150,
                    ownerships: [VehicleOwnership::Own],
                    activeOnly: true,
                ),
                'workshops' => $workshopOptions,
                'categories' => $this->masters->categories($company)->map(static fn ($c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                ])->values()->all(),
            ],
            'links' => [
                'index' => route('branch.fleet.job-cards.index', absolute: false),
                'store' => route('branch.fleet.job-cards.store', absolute: false),
                'workshops' => route('branch.fleet.workshops.index', absolute: false),
            ],
        ]);
    }

    public function show(Request $request, JobCard $jobCard, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );
        $this->fleetAccess->assertJobCardAccessible($actor, $company, $branch, $jobCard);

        $jc = $this->jobCards->findForCompany($company, $jobCard->id);
        $maySeeAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $tasks = [];
        foreach ($jc->tasks as $task) {
            $tasks[] = [
                'id' => $task->id,
                'sequence_no' => $task->sequence_no,
                'task_title' => $task->task_title,
                'instructions' => $task->instructions,
                'status' => $task->status->value,
                'status_label' => $task->status->label(),
                'assigned_technician' => $task->assigned_technician,
                'observations' => $task->observations,
                'actual_work_done' => $task->actual_work_done,
                'actual_hours' => $task->actual_hours !== null ? (string) $task->actual_hours : null,
            ];
        }

        $parts = [];
        foreach ($jc->partItems as $item) {
            $parts[] = [
                'id' => $item->id,
                'part_code' => $item->sparePart->part_code,
                'part_name' => $item->sparePart->name,
                'store_name' => $item->store->name,
                'requested_qty' => (string) $item->requested_qty,
                'reserved_qty' => (string) $item->reserved_qty,
                'issued_qty' => (string) $item->issued_qty,
                'returned_qty' => (string) $item->returned_qty,
                'consumed_qty' => (string) $item->consumed_qty,
                'unit_cost' => $this->freightPresentation->presentAmount($item->unit_cost, $maySeeAmounts),
                'total_cost' => $this->freightPresentation->presentAmount($item->total_cost, $maySeeAmounts),
            ];
        }

        $labour = [];
        foreach ($jc->labourCharges as $charge) {
            $labour[] = [
                'id' => $charge->id,
                'charge_type' => $charge->charge_type,
                'description' => $charge->description,
                'technician_or_vendor_name' => $charge->technician_or_vendor_name,
                'estimated_amount' => $this->freightPresentation->presentAmount($charge->estimated_amount, $maySeeAmounts),
                'actual_amount' => $this->freightPresentation->presentAmount($charge->actual_amount, $maySeeAmounts),
                'is_estimated_only' => $charge->is_estimated_only,
            ];
        }

        $assetOps = [];
        foreach ($jc->assetOperations as $op) {
            $assetOps[] = [
                'id' => $op->id,
                'asset_domain' => $op->asset_domain,
                'operation_type' => $op->operation_type,
                'position_key' => $op->position_key,
                'summary' => $op->summary,
                'odometer_km' => (string) $op->odometer_km,
            ];
        }

        $stores = [];
        foreach (FleetStore::query()->where('company_id', $company->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get() as $s) {
            $stores[] = ['id' => $s->id, 'name' => $s->name, 'store_code' => $s->store_code];
        }
        $spareParts = [];
        foreach (SparePart::query()->where('company_id', $company->id)->where('is_active', true)->whereNull('deleted_at')->whereNotIn('part_classification', ['tyre', 'battery'])->orderBy('name')->limit(200)->get() as $p) {
            $spareParts[] = ['id' => $p->id, 'part_code' => $p->part_code, 'name' => $p->name];
        }
        $balances = [];
        foreach (StoreStockBalance::query()->where('company_id', $company->id)->get(['store_id', 'spare_part_id', 'physical_qty', 'reserved_qty', 'weighted_avg_cost']) as $b) {
            $balances[] = [
                'store_id' => $b->store_id,
                'spare_part_id' => $b->spare_part_id,
                'available_qty' => bcsub(FleetDecimal::scale((string) $b->physical_qty, 3), FleetDecimal::scale((string) $b->reserved_qty, 3), 3),
                'average_cost' => (string) $b->weighted_avg_cost,
            ];
        }
        $accounts = [];
        foreach (BankCashAccount::query()->where('company_id', $company->id)->where('is_active', true)->whereNull('deleted_at')->orderBy('name')->get() as $a) {
            $accounts[] = ['id' => $a->id, 'name' => $a->name, 'account_type' => $a->account_kind];
        }

        return Inertia::render('branch/fleet/job-cards/show', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'today' => CompanyBusinessClock::today($company),
            'may_see_amounts' => $maySeeAmounts,
            'can_manage' => $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS)
                && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_JOB_CARD_MANAGE),
            'can_complete' => $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS)
                && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_COMPLETE),
            'can_issue_parts' => $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_INVENTORY)
                && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_INVENTORY_ISSUE),
            'job_card' => [
                'id' => $jc->id,
                'job_card_number' => $jc->job_card_number,
                'status' => $jc->status->value,
                'status_label' => $jc->status->label(),
                'priority' => $jc->priority,
                'workflow_type' => $jc->workflow_type,
                'vehicle_id' => $jc->vehicle_id,
                'vehicle_number' => $jc->vehicle->registration_number,
                'workshop_id' => $jc->workshop_id,
                'workshop_name' => $jc->workshop->name,
                'workshop_type' => $jc->workshop->workshop_type->value,
                'vendor_name' => $jc->workshop->vendor?->name,
                'reported_issues' => $jc->reported_issues,
                'assigned_to_name' => $jc->assigned_to_name,
                'start_date' => $jc->start_date->toDateString(),
                'expected_completion_date' => $jc->expected_completion_date?->toDateString(),
                'completed_date' => $jc->completed_date?->toDateString(),
                'opening_odometer_km' => (string) $jc->opening_odometer_km,
                'closing_odometer_km' => $jc->closing_odometer_km !== null ? (string) $jc->closing_odometer_km : null,
                'actual_parts_cost' => $this->freightPresentation->presentAmount($jc->actual_parts_cost, $maySeeAmounts),
                'actual_internal_labour_cost' => $this->freightPresentation->presentAmount($jc->actual_internal_labour_cost, $maySeeAmounts),
                'actual_external_service_cost' => $this->freightPresentation->presentAmount($jc->actual_external_service_cost, $maySeeAmounts),
                'actual_other_cost' => $this->freightPresentation->presentAmount($jc->actual_other_cost, $maySeeAmounts),
                'actual_total_cost' => $this->freightPresentation->presentAmount($jc->actual_total_cost, $maySeeAmounts),
                'payment_status' => $jc->payment_status,
                'is_financially_finalized' => $jc->is_financially_finalized,
                'next_service' => $jc->nextServiceSchedule !== null ? [
                    'schedule_title' => $jc->nextServiceSchedule->schedule_title,
                    'next_due_date' => $jc->nextServiceSchedule->next_due_date?->toDateString(),
                    'next_due_odometer_km' => $jc->nextServiceSchedule->next_due_odometer_km !== null ? (string) $jc->nextServiceSchedule->next_due_odometer_km : null,
                ] : null,
                'tasks' => $tasks,
                'parts' => $parts,
                'labour' => $labour,
                'asset_operations' => $assetOps,
            ],
            'options' => [
                'tasks' => $this->masters->tasks($company)->map(static fn ($t): array => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'standard_instructions' => $t->standard_instructions,
                ])->values()->all(),
                'stores' => $stores,
                'parts' => $spareParts,
                'stock_balances' => $balances,
                'vendors' => app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::GeneralVendor, 100),
                'accounts' => $accounts,
            ],
            'links' => [
                'index' => route('branch.fleet.job-cards.index', absolute: false),
                'start' => route('branch.fleet.job-cards.start', [$jc], absolute: false),
                'tasks' => route('branch.fleet.job-cards.tasks.store', [$jc], absolute: false),
                'parts' => route('branch.fleet.job-cards.parts.store', [$jc], absolute: false),
                'labour' => route('branch.fleet.job-cards.labour.store', [$jc], absolute: false),
                'assets' => route('branch.fleet.job-cards.assets.store', [$jc], absolute: false),
                'complete' => route('branch.fleet.job-cards.complete', [$jc], absolute: false),
                'cancel' => route('branch.fleet.job-cards.cancel', [$jc], absolute: false),
                'print' => route('branch.fleet.job-cards.print', [$jc], absolute: false),
                'pdf' => route('branch.fleet.job-cards.pdf', [$jc], absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'workshop_id' => ['required', 'uuid'],
            'workflow_type' => ['nullable', Rule::in(['preventive', 'corrective', 'breakdown', 'tyre_battery', 'overhaul'])],
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high', 'critical'])],
            'maintenance_category_id' => ['nullable', 'uuid'],
            'service_schedule_id' => ['nullable', 'uuid'],
            'source_maintenance_record_id' => ['nullable', 'uuid'],
            'trip_id' => ['nullable', 'uuid'],
            'driver_party_id' => ['nullable', 'uuid'],
            'assigned_to_name' => ['nullable', 'string', 'max:120'],
            'reported_issues' => ['required', 'string', 'max:2000'],
            'opening_odometer_km' => ['required', 'numeric', 'min:0'],
            'start_date' => ['nullable', 'date'],
            'expected_completion_date' => ['nullable', 'date'],
            'estimated_parts_cost' => ['nullable', 'numeric', 'min:0'],
            'estimated_labour_cost' => ['nullable', 'numeric', 'min:0'],
            'estimated_external_cost' => ['nullable', 'numeric', 'min:0'],
            'expense_attribution' => ['nullable', Rule::in(['company_direct', 'vendor_credit', 'driver_paid', 'trip_attributed'])],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'tasks' => ['nullable', 'array'],
            'tasks.*.task_title' => ['nullable', 'string', 'max:180'],
            'tasks.*.maintenance_task_id' => ['nullable', 'uuid'],
            'supporting_files' => ['nullable', 'array'],
            'supporting_files.*' => ['file', 'max:10240'],
        ]);

        /** @var list<UploadedFile> $files */
        $files = $request->file('supporting_files') ?? [];
        $jc = $this->jobCards->create($actor, $company, $branch, $data, $files);

        return redirect()->route('branch.fleet.job-cards.show', [$jc])
            ->with('success', "Job Card {$jc->job_card_number} created.");
    }

    public function start(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $this->jobCards->startWork($actor, $company, $branch, $jobCard);

        return back()->with('success', "Job Card {$jobCard->job_card_number} started.");
    }

    public function storeTask(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $data = $request->validate([
            'task_title' => ['nullable', 'string', 'max:180'],
            'maintenance_task_id' => ['nullable', 'uuid'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'assigned_technician' => ['nullable', 'string', 'max:120'],
            'estimated_hours' => ['nullable', 'numeric', 'min:0'],
        ]);
        $this->jobCards->addTask($actor, $company, $branch, $jobCard, $data);

        return back()->with('success', 'Maintenance task added.');
    }

    public function completeTask(Request $request, JobCard $jobCard, JobCardTask $task, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id || $task->job_card_id !== $jobCard->id) {
            abort(404);
        }
        $data = $request->validate([
            'observations' => ['nullable', 'string', 'max:2000'],
            'actual_work_done' => ['nullable', 'string', 'max:2000'],
            'actual_hours' => ['nullable', 'numeric', 'min:0'],
        ]);
        $this->jobCards->completeTask($actor, $company, $branch, $jobCard, $task, $data);

        return back()->with('success', 'Task marked completed.');
    }

    public function storePart(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $data = $request->validate([
            'store_id' => ['required', 'uuid'],
            'spare_part_id' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'reserve_only' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:300'],
        ]);
        $this->jobCards->issuePart($actor, $company, $branch, $jobCard, $data);

        return back()->with('success', 'Spare parts reserved/issued to Job Card.');
    }

    public function returnPart(Request $request, JobCard $jobCard, JobCardPartItem $item, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id || $item->job_card_id !== $jobCard->id) {
            abort(404);
        }
        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0'],
            'remarks' => ['nullable', 'string', 'max:300'],
        ]);
        $this->jobCards->returnPart($actor, $company, $branch, $jobCard, $item, $data);

        return back()->with('success', 'Unused spare parts returned to store.');
    }

    public function storeLabour(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $data = $request->validate([
            'charge_type' => ['required', Rule::in(['internal_labour', 'external_labour', 'external_service', 'other'])],
            'description' => ['required', 'string', 'max:200'],
            'technician_or_vendor_name' => ['nullable', 'string', 'max:140'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'hours' => ['nullable', 'numeric', 'min:0'],
            'rate' => ['nullable', 'numeric', 'min:0'],
            'estimated_amount' => ['nullable', 'numeric', 'min:0'],
            'actual_amount' => ['nullable', 'numeric', 'min:0'],
            'is_estimated_only' => ['sometimes', 'boolean'],
        ]);
        $this->jobCards->addLabourCharge($actor, $company, $branch, $jobCard, $data);

        return back()->with('success', 'Labour/service charge recorded.');
    }

    public function storeAssetOperation(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $data = $request->validate([
            'asset_domain' => ['required', Rule::in(['tyre', 'battery'])],
            'operation_type' => ['required', Rule::in(['install', 'replace', 'rotate', 'remove'])],
            'asset_id' => ['required', 'uuid'],
            'secondary_asset_id' => ['nullable', 'uuid'],
            'position_key' => ['nullable', 'string', 'max:60'],
            'from_position_key' => ['nullable', 'string', 'max:60'],
            'to_position_key' => ['nullable', 'string', 'max:60'],
            'odometer_km' => ['nullable', 'numeric', 'min:0'],
            'event_date' => ['nullable', 'date'],
            'removal_reason' => ['nullable', 'string', 'max:120'],
            'destination' => ['nullable', 'string', 'max:40'],
            'return_store_id' => ['nullable', 'uuid'],
            'condition' => ['nullable', 'string', 'max:60'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);
        $this->jobCards->performAssetOperation($actor, $company, $branch, $jobCard, $data);

        return back()->with('success', 'Asset operation recorded on Job Card.');
    }

    public function complete(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $data = $request->validate([
            'completed_date' => ['nullable', 'date'],
            'closing_odometer_km' => ['required', 'numeric', 'min:0'],
            'completion_remarks' => ['nullable', 'string', 'max:1000'],
            'vendor_invoice_number' => ['nullable', 'string', 'max:100'],
            'vendor_invoice_date' => ['nullable', 'date'],
            'warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'warranty_notes' => ['nullable', 'string', 'max:300'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'force_incomplete_tasks' => ['sometimes', 'boolean'],
            'schedule_next_service' => ['sometimes', 'boolean'],
            'next_service' => ['nullable', 'array'],
            'next_service.schedule_title' => ['nullable', 'string', 'max:160'],
            'next_service.schedule_basis' => ['nullable', Rule::in(['date', 'kilometres', 'both', 'first_of'])],
            'next_service.interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'next_service.interval_km' => ['nullable', 'numeric', 'min:1'],
            'next_service.next_due_date' => ['nullable', 'date'],
            'next_service.next_due_odometer_km' => ['nullable', 'numeric', 'min:0'],
            'supporting_files' => ['nullable', 'array'],
            'supporting_files.*' => ['file', 'max:10240'],
        ]);

        /** @var list<UploadedFile> $files */
        $files = $request->file('supporting_files') ?? [];
        $updated = $this->jobCards->complete($actor, $company, $branch, $jobCard, $data, $files);

        return back()->with('success', "Completed {$updated->job_card_number}".($updated->next_service_schedule_id ? ' and scheduled next service.' : '.'));
    }

    public function cancel(Request $request, JobCard $jobCard, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $data = $request->validate([
            'cancelled_reason' => ['required', 'string', 'max:500'],
            'force' => ['sometimes', 'boolean'],
            'corrective_note' => ['nullable', 'string', 'max:1000', 'required_if:force,true'],
        ]);
        $this->jobCards->cancel($actor, $company, $branch, $jobCard, $data['cancelled_reason'], [
            'force' => (bool) ($data['force'] ?? false),
            'corrective_note' => $data['corrective_note'] ?? null,
        ]);

        return back()->with('success', "Job Card {$jobCard->job_card_number} cancelled.");
    }

    public function print(Request $request, JobCard $jobCard, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );
        $this->fleetAccess->assertJobCardAccessible($actor, $company, $branch, $jobCard);

        $variant = $request->string('variant')->toString() ?: 'job_card';
        $document = $this->jobCards->printDocument($company, $branch, $jobCard, $variant);

        return Inertia::render('branch/fleet/job-cards/print', [
            'document' => $document,
            'job_card_id' => $jobCard->id,
            'variant' => $variant,
            'pdf_url' => route('branch.fleet.job-cards.pdf', [$jobCard, 'variant' => $variant], absolute: false),
            'show_url' => route('branch.fleet.job-cards.show', [$jobCard], absolute: false),
        ]);
    }

    public function pdf(Request $request, JobCard $jobCard, Company $company, Branch $branch): HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($jobCard->company_id !== $company->id) {
            abort(404);
        }
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );
        $this->fleetAccess->assertJobCardAccessible($actor, $company, $branch, $jobCard);

        $variant = $request->string('variant')->toString() ?: 'job_card';
        $document = $this->jobCards->printDocument($company, $branch, $jobCard, $variant);
        $bytes = (new UnifiedPdfRenderer)->render($document);
        $filename = strtolower($jobCard->job_card_number).'-'.$variant.'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }
}
