<?php

declare(strict_types=1);

/**
 * P10-CON-001 — Job Card completion races under pessimistic locking.
 */

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/WorkshopJobCardTest.php';

uses()->group('concurrency');

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('duplicate job card completion fails under a single lock scope', function (): void {
    $s = seedWorkshopContext();
    /** @var User $owner */
    $owner = $s['owner'];
    /** @var Company $company */
    $company = $s['company'];
    $branch = $s['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $service = app(JobCardService::class);
    $jc = $service->create($owner, $company, $branch, [
        'vehicle_id' => $s['vehicle']->id,
        'workshop_id' => $s['internal']->id,
        'reported_issues' => 'Concurrency certification',
        'opening_odometer_km' => '120000',
        'start_date' => '2026-12-05',
        'tasks' => [
            ['task_title' => 'Inspect brakes'],
        ],
    ]);

    $service->startWork($owner, $company, $branch, $jc);
    foreach ($jc->fresh(['tasks'])->tasks as $task) {
        $service->completeTask($owner, $company, $branch, $jc->fresh(), $task, [
            'actual_work_done' => 'OK',
        ]);
    }

    $completePayload = [
        'completed_date' => '2026-12-05',
        'closing_odometer_km' => '120010',
        'schedule_next_service' => false,
    ];

    $firstOk = false;
    $secondFailed = false;

    DB::transaction(function () use ($service, $owner, $company, $branch, $jc, $completePayload, &$firstOk, &$secondFailed): void {
        $service->complete($owner, $company, $branch, $jc->fresh() ?? $jc, $completePayload);
        $firstOk = true;

        try {
            $service->complete($owner, $company, $branch, $jc->fresh() ?? $jc, $completePayload);
        } catch (ValidationException) {
            $secondFailed = true;
        }
    });

    expect($firstOk)->toBeTrue()
        ->and($secondFailed)->toBeTrue();
});
