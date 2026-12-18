<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Reporting\FleetAssetReportService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

test('P10-REP-001 tyre report export returns every authorized row without silent truncation', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::OwnFleet->value],
        ['tyre', 'vehicle_documents', 'vehicle_maintenance', 'spare_parts_store', 'workshop_job_cards'],
    );
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $workspace = app(CompanyWorkspaceService::class);
    test()->actingAs($owner);
    $branchA = $ctx['branch']->fresh();
    $branchAId = (string) $branchA->id;
    $branchB = $workspace->createBranch($company, 'Export Branch B', 'Branch B for export isolation', ['code' => 'EXB']);
    $branchBId = (string) $branchB->id;

    expect($branchAId)->not->toBe('')
        ->and($branchBId)->not->toBe('');

    $operatorA = rbacCustomBranchPersona(
        $ctx,
        'p10-rep-export-operator',
        'P10 REP export operator',
        [
            PermissionCodes::FLEET_REPORT_VIEW,
            PermissionCodes::FLEET_REPORT_EXPORT,
        ],
    );

    $authorizedCount = 10_001;
    $unauthorizedCount = 20;
    $now = now()->toDateTimeString();

    $insertChunk = [];
    for ($i = 0; $i < $authorizedCount + $unauthorizedCount; $i++) {
        $isAuthorized = $i < $authorizedCount;
        $suffix = str_pad((string) $i, 6, '0', STR_PAD_LEFT);
        $internal = $isAuthorized ? "TYR-A-{$suffix}" : "TYR-B-{$suffix}";
        $insertChunk[] = [
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $isAuthorized ? $branchAId : $branchBId,
            'internal_number' => $internal,
            'serial_number' => "SN-{$suffix}",
            'serial_normalized' => strtolower("SN-{$suffix}"),
            'brand' => 'BulkTest',
            'size' => '295/80R22.5',
            'tyre_type' => 'Radial',
            'purchase_cost' => '1000.00',
            'initial_cost_recognized' => 0,
            'retread_cost_total' => '0.00',
            'repair_cost_total' => '0.00',
            'disposal_recovery' => '0.00',
            'initial_condition' => 'New',
            'current_condition' => 'New',
            'status' => TyreStatus::InStock->value,
            'cumulative_km' => '0.0',
            'retread_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (count($insertChunk) >= 500) {
            DB::table('tyres')->insert($insertChunk);
            $insertChunk = [];
        }
    }
    if ($insertChunk !== []) {
        DB::table('tyres')->insert($insertChunk);
    }

    expect(DB::table('tyres')->where('company_id', $company->id)->where('brand', 'BulkTest')->count())
        ->toBe($authorizedCount + $unauthorizedCount);

    expect(DB::table('tyres')->where('company_id', $company->id)->where('branch_id', $branchAId)->where('brand', 'BulkTest')->count())
        ->toBe($authorizedCount)
        ->and(DB::table('tyres')->where('company_id', $company->id)->where('branch_id', $branchBId)->where('brand', 'BulkTest')->count())
        ->toBe($unauthorizedCount);

    expect(app(FleetAssetAccess::class)->accessibleBranchIds($operatorA, $company))
        ->toEqual([$branchAId]);

    $export = app(FleetAssetReportService::class)->exportRows(
        $operatorA,
        $company,
        $branchA,
        'tyres',
        [],
    );

    $authorizedRows = array_values(array_filter(
        $export['rows'],
        static fn (array $row): bool => str_starts_with((string) ($row['internal_number'] ?? ''), 'TYR-A-'),
    ));

    expect(count($authorizedRows))->toBe($authorizedCount)
        ->and(count($export['rows']))->toBeGreaterThanOrEqual($authorizedCount)
        ->and($export['summary']['exported_rows'])->toBe(count($export['rows']))
        ->and($export['summary']['total'])->toBe($export['summary']['exported_rows']);

    $internalNumbers = array_column($export['rows'], 'internal_number');
    expect(collect($internalNumbers)->contains(fn (string $n): bool => str_starts_with($n, 'TYR-B-')))->toBeFalse();
});
