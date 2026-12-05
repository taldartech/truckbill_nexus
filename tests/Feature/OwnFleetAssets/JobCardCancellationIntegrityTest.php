<?php

declare(strict_types=1);

/**
 * P10-INV-001 — Safe Job Card cancellation without phantom inventory.
 */

use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Models\JobCardAssetOperation;
use App\Models\StoreStockBalance;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/WorkshopJobCardTest.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('incomplete cancel returns only unused issued stock', function (): void {
    $s = seedWorkshopContext();
    $service = app(JobCardService::class);

    $jc = $service->create($s['owner'], $s['company'], $s['branch'], [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['internal']->id,
        'reported_issues' => 'Filter trial',
        'opening_odometer_km' => '120000',
    ]);

    $issued = $service->issuePart($s['owner'], $s['company'], $s['branch'], $jc, [
        'store_id' => $s['store']->id,
        'spare_part_id' => $s['filter']->id,
        'quantity' => '2',
    ]);

    $service->returnPart($s['owner'], $s['company'], $s['branch'], $jc->fresh(), $issued->fresh(), [
        'quantity' => '1',
    ]);

    $midBalance = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['filter']->id)
        ->firstOrFail();
    expect((float) $midBalance->physical_qty)->toBe(19.0);

    $service->cancel($s['owner'], $s['company'], $s['branch'], $jc->fresh(), 'No longer required');

    $finalBalance = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['filter']->id)
        ->firstOrFail();

    expect($jc->fresh()->status)->toBe(JobCardStatus::Cancelled)
        ->and((float) $finalBalance->physical_qty)->toBe(19.0);
});

test('incomplete cancel does not restore physically consumed issued parts', function (): void {
    $s = seedWorkshopContext();
    $service = app(JobCardService::class);

    $jc = $service->create($s['owner'], $s['company'], $s['branch'], [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['internal']->id,
        'reported_issues' => 'Used filters on vehicle',
        'opening_odometer_km' => '120000',
    ]);

    $service->issuePart($s['owner'], $s['company'], $s['branch'], $jc, [
        'store_id' => $s['store']->id,
        'spare_part_id' => $s['filter']->id,
        'quantity' => '3',
    ]);

    $afterIssue = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['filter']->id)
        ->firstOrFail();
    expect((float) $afterIssue->physical_qty)->toBe(17.0);

    $service->cancel($s['owner'], $s['company'], $s['branch'], $jc->fresh(), 'Abort after consumption');

    $balance = StoreStockBalance::query()
        ->where('store_id', $s['store']->id)
        ->where('spare_part_id', $s['filter']->id)
        ->firstOrFail();

    expect($jc->fresh()->status)->toBe(JobCardStatus::Cancelled)
        ->and((float) $balance->physical_qty)->toBe(17.0);
});

test('completed job card cancel is rejected', function (): void {
    $s = seedWorkshopContext();
    $service = app(JobCardService::class);

    $jc = $service->create($s['owner'], $s['company'], $s['branch'], [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['internal']->id,
        'reported_issues' => 'Completed service',
        'opening_odometer_km' => '120000',
        'tasks' => [
            ['task_title' => 'Oil top-up'],
        ],
    ]);

    foreach ($jc->fresh(['tasks'])->tasks as $task) {
        $service->completeTask($s['owner'], $s['company'], $s['branch'], $jc->fresh(), $task, [
            'actual_work_done' => 'Done',
        ]);
    }

    $completed = $service->complete($s['owner'], $s['company'], $s['branch'], $jc->fresh(), [
        'completed_date' => '2026-12-05',
        'closing_odometer_km' => '120005',
        'schedule_next_service' => false,
    ]);

    expect($completed->status)->toBe(JobCardStatus::Completed);

    expect(fn () => $service->cancel($s['owner'], $s['company'], $s['branch'], $completed->fresh(), 'Should not cancel'))
        ->toThrow(ValidationException::class);
});

test('cancel with asset operations is blocked unless force cancellation is authorized', function (): void {
    $s = seedWorkshopContext();
    $service = app(JobCardService::class);

    $jc = $service->create($s['owner'], $s['company'], $s['branch'], [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['internal']->id,
        'reported_issues' => 'Tyre rotation logged',
        'opening_odometer_km' => '120000',
    ]);

    JobCardAssetOperation::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $s['company']->id,
        'job_card_id' => $jc->id,
        'asset_domain' => 'tyre',
        'operation_type' => 'install',
        'asset_id' => (string) Str::uuid(),
        'vehicle_id' => $s['vehicle']->id,
        'position_key' => 'front_left',
        'odometer_km' => '120000',
        'summary' => 'Test install bridge record',
        'performed_by_user_id' => (int) $s['owner']->id,
    ]);

    expect(fn () => $service->cancel($s['owner'], $s['company'], $s['branch'], $jc->fresh(), 'Tyre op still live'))
        ->toThrow(ValidationException::class);

    expect(fn () => $service->cancel($s['owner'], $s['company'], $s['branch'], $jc->fresh(), 'Tyre op still live', [
        'force' => true,
    ]))->toThrow(ValidationException::class);

    $cancelled = $service->cancel($s['owner'], $s['company'], $s['branch'], $jc->fresh(), 'Authorized corrective cancel', [
        'force' => true,
        'corrective_note' => 'Tyre assignment corrected manually in yard register',
    ]);

    expect($cancelled->status)->toBe(JobCardStatus::Cancelled);
});
