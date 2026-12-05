<?php

declare(strict_types=1);

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function seedWorkshopContext(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], [
        'workshop_job_cards',
        'vehicle_maintenance',
        'spare_parts_store',
    ]);

    /** @var Company $company */
    $company = $ctx['company'];
    /** @var User $owner */
    $owner = $ctx['owner'];
    $branch = $ctx['branch'];
    $vehicle = $ctx['vehicle'];
    $vehicle->forceFill(['current_odometer_km' => '120000.0'])->save();

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'name' => 'Workshop Store',
        'store_code' => 'WS-STR',
        'branch_id' => $branch->id,
    ]);

    $filter = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'FLT-AIR-01',
        'name' => 'Air Filter',
        'category_name' => 'Filters',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
        'allows_fractional_qty' => false,
        'gst_rate_percent' => '18',
    ]);

    app(StockLedgerService::class)->recordOpeningStock($owner, $company, $branch, $store, $filter, '20.000', '250.000000', '2026-12-01');

    test()->actingAs($owner);
    $vendor = app(PartyService::class)->create(
        $owner,
        $company,
        $branch,
        [
            'name' => 'City Auto Works',
            'contact_person' => 'Ravi',
            'contact_number' => '9822099887',
        ],
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    $internal = app(WorkshopService::class)->create($owner, $company, $branch, [
        'code' => 'INT-WS',
        'name' => 'Head Office Workshop',
        'workshop_type' => WorkshopType::Internal->value,
        'associated_store_id' => $store->id,
        'contact_person' => 'Workshop Incharge',
    ]);

    $external = app(WorkshopService::class)->create($owner, $company, $branch, [
        'code' => 'EXT-WS',
        'name' => 'City Auto Works Bay',
        'workshop_type' => WorkshopType::External->value,
        'vendor_party_id' => $vendor->id,
    ]);

    return [
        'ctx' => $ctx,
        'company' => $company,
        'branch' => $branch,
        'owner' => $owner,
        'vehicle' => $vehicle,
        'store' => $store,
        'filter' => $filter,
        'vendor' => $vendor,
        'internal' => $internal,
        'external' => $external,
    ];
}

it('runs internal workshop job card with weighted-average parts issue, return, completion next-service and PDF print without duplicate inventory', function (): void {
    $s = seedWorkshopContext();
    $owner = $s['owner'];
    $company = $s['company'];
    $branch = $s['branch'];
    $service = app(JobCardService::class);

    $jc = $service->create($owner, $company, $branch, [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['internal']->id,
        'workflow_type' => 'preventive',
        'reported_issues' => '120k km service — oil filter, air filter, greasing',
        'opening_odometer_km' => '120000',
        'start_date' => '2026-12-05',
        'tasks' => [
            ['task_title' => 'Replace air filter'],
            ['task_title' => 'Grease chassis points'],
        ],
    ]);

    expect($jc->status)->toBe(JobCardStatus::Pending)
        ->and($jc->tasks)->toHaveCount(2);

    $service->startWork($owner, $company, $branch, $jc);
    expect($jc->fresh()->status)->toBe(JobCardStatus::InProgress);

    $issued = $service->issuePart($owner, $company, $branch, $jc, [
        'store_id' => $s['store']->id,
        'spare_part_id' => $s['filter']->id,
        'quantity' => '2',
    ]);
    // 2 * 250 = 500
    expect($issued->total_cost)->toBe('500.00');

    $service->returnPart($owner, $company, $branch, $jc->fresh() ?? $jc, $issued->fresh() ?? $issued, [
        'quantity' => '1',
    ]);

    $service->addLabourCharge($owner, $company, $branch, $jc->fresh() ?? $jc, [
        'charge_type' => 'internal_labour',
        'description' => 'Workshop labour allocation',
        'actual_amount' => '800.00',
    ]);

    $freshJc = $jc->fresh(['tasks']) ?? $jc;
    foreach ($freshJc->tasks as $task) {
        $service->completeTask($owner, $company, $branch, $freshJc, $task, [
            'actual_work_done' => 'Completed as planned',
        ]);
    }

    $completed = $service->complete($owner, $company, $branch, $jc->fresh() ?? $jc, [
        'completed_date' => '2026-12-05',
        'closing_odometer_km' => '120010',
        'schedule_next_service' => true,
        'next_service' => [
            'schedule_title' => 'Next Periodic Service',
            'schedule_basis' => 'first_of',
            'interval_days' => 90,
            'interval_km' => '10000',
        ],
    ]);

    // Consumed 1 unit @ 250 + 800 labour = 1050
    expect($completed->status)->toBe(JobCardStatus::Completed)
        ->and($completed->actual_parts_cost)->toBe('250.00')
        ->and($completed->actual_total_cost)->toBe('1050.00')
        ->and($completed->nextServiceSchedule?->next_due_date?->toDateString())->toBe('2027-03-05')
        ->and((float) $completed->nextServiceSchedule?->next_due_odometer_km)->toBe(130010.0);

    $bal = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['filter']->id)
        ->firstOrFail();
    expect((float) $bal->physical_qty)->toBe(19.0);

    $pdf = (new UnifiedPdfRenderer)->render($service->printDocument($company, $branch, $completed, 'job_card'));
    expect($pdf)->toStartWith('%PDF');
});

it('cancels job card reversing issued parts and serves workshops/job-cards Inertia routes with tenant isolation', function (): void {
    $s = seedWorkshopContext();
    $other = tripWorkspace([SubscriptionModule::OwnFleet->value], ['workshop_job_cards']);
    $service = app(JobCardService::class);

    $jc = $service->create($s['owner'], $s['company'], $s['branch'], [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['external']->id,
        'reported_issues' => 'Clutch noise investigation',
        'opening_odometer_km' => '120000',
    ]);

    $service->issuePart($s['owner'], $s['company'], $s['branch'], $jc, [
        'store_id' => $s['store']->id,
        'spare_part_id' => $s['filter']->id,
        'quantity' => '3',
        'reserve_only' => true,
    ]);

    $service->cancel($s['owner'], $s['company'], $s['branch'], $jc->fresh() ?? $jc, 'Opened against wrong vehicle');
    expect($jc->fresh()->status)->toBe(JobCardStatus::Cancelled);

    $bal = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['filter']->id)
        ->firstOrFail();
    expect((float) $bal->physical_qty)->toBe(20.0);

    // External workshop without vendor rejected
    expect(fn () => app(WorkshopService::class)->create($s['owner'], $s['company'], $s['branch'], [
        'name' => 'Broken External',
        'workshop_type' => WorkshopType::External->value,
    ]))->toThrow(ValidationException::class);

    accountingActAs($s['ctx'], $s['owner']);
    $this->get('/fleet/workshops')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/fleet/workshops/index'));

    accountingActAs($s['ctx'], $s['owner']);
    $this->get('/fleet/job-cards')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/fleet/job-cards/index'));

    accountingActAs($other, $other['owner']);
    $this->get("/fleet/job-cards/{$jc->id}")->assertNotFound();
});
