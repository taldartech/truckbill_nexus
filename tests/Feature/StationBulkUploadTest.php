<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\City;
use App\Models\Role;
use App\Models\Station;
use App\Models\StationDefaultTransporter;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;

function stationBulkUploadWorkspace(): array
{
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $company = $workspace->createCompany($owner, 'Bulk Station Co');
    $branch = $company->branches()->firstOrFail();

    $viewer = User::factory()->customer()->create(['password' => Hash::make('viewer-secret')]);
    $viewerMembership = $workspace->addMembership($company, $viewer, 'Join viewer');
    $viewerAssignment = $workspace->assignBranch($viewerMembership, $branch, 'Assign viewer');
    $rbac->assignCustomerBranchRole(
        $owner,
        $viewerMembership,
        $branch,
        $viewerAssignment,
        Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', 'customer.viewer')
            ->firstOrFail(),
        'Grant viewer',
    );

    return compact('owner', 'company', 'branch', 'viewer');
}

function stationBulkUploadActAs(User $user): void
{
    test()->flushSession();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    ensureIndiaGeography();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('station bulk upload template download returns xlsx', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationBulkUploadWorkspace();

    stationBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $response = $this->get(route('branch.stations.bulk-upload.template'));

    $response->assertOk();
    $this->assertStringContainsString(
        'stations_bulk_upload_template.xlsx',
        (string) $response->headers->get('content-disposition'),
    );
    expect($response->getContent())->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'sbx');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $response->getContent());
    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
    $lists = $zip->getFromName('xl/worksheets/sheet3.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    expect($sheet)->toBeString()
        ->and($sheet)->toContain('Station Name')
        ->and($sheet)->toContain('State')
        ->and($sheet)->toContain('City')
        ->and($sheet)->toContain('Default Transporter')
        ->and($sheet)->toContain('dataValidations')
        ->and($sheet)->toContain('B2:B201')
        ->and($lists)->toBeString()
        ->and($lists)->toContain('Maharashtra');
});

test('station bulk upload imports a valid csv row and optional transporter', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationBulkUploadWorkspace();
    $geo = geographyIdsFor('Maharashtra', 'Pune');

    $transporter = app(PartyService::class)->create(
        actor: $owner,
        company: $company,
        branch: null,
        attributes: [
            'name' => 'Station Bulk Transporter',
            'contact_number' => '9811100001',
            'pan' => 'ABCDE1234F',
            'state' => $geo['state'],
            'city' => $geo['city'],
        ],
        roles: [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan' => 'ABCDE1234F',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 2,
            ],
        ]],
        remark: 'Station bulk transporter',
    );

    stationBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $csv = implode("\n", [
        'Station Name,State,City,Default Transporter,Active',
        'Bulk Station Hub,'.$geo['state'].','.$geo['city'].',Station Bulk Transporter,Yes',
    ])."\n";

    $response = $this->postJson(route('branch.stations.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('stations.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(0);

    $station = Station::query()
        ->where('owner_user_id', $company->owner_user_id)
        ->where('name', 'Bulk Station Hub')
        ->first();

    expect($station)->not->toBeNull()
        ->and($station->state_id)->toBe($geo['state_id'])
        ->and($station->city_id)->toBe($geo['city_id'])
        ->and((bool) $station->is_active)->toBeTrue();

    expect(StationDefaultTransporter::query()
        ->where('station_id', $station->id)
        ->where('company_id', $company->id)
        ->where('default_transporter_party_id', $transporter->id)
        ->exists())->toBeTrue();
});

test('station bulk upload reports every row error for missing geography and unknown state', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationBulkUploadWorkspace();
    $geo = geographyIdsFor();

    stationBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $csv = implode("\n", [
        'Station Name,State,City',
        'Missing City Hub,'.$geo['state'].',',
        'Unknown State Hub,NotAState,'.$geo['city'],
        'Valid Hub,'.$geo['state'].','.$geo['city'],
    ])."\n";

    $response = $this->postJson(route('branch.stations.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('stations.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(2);

    $errors = collect($response->json('errors'));
    expect($errors->where('row', 2)->pluck('field')->all())->toContain('City')
        ->and($errors->where('row', 3)->pluck('field')->all())->toContain('State')
        ->and($errors->where('row', 3)->pluck('message')->implode(' '))->toContain('State "NotAState" was not found in state records.')
        ->and(Station::query()->where('name', 'Valid Hub')->exists())->toBeTrue()
        ->and(Station::query()->where('name', 'Missing City Hub')->exists())->toBeFalse()
        ->and(Station::query()->where('name', 'Unknown State Hub')->exists())->toBeFalse();
});

test('station bulk upload creates a missing city under an existing state and continues', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationBulkUploadWorkspace();
    $geo = geographyIdsFor('Maharashtra', 'Pune');
    $newCity = 'Station Bulk City '.substr(uniqid(), -6);

    stationBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $csv = implode("\n", [
        'Station Name,State,City',
        'New City Hub,'.$geo['state'].','.$newCity,
        'Unknown State New City,NotAState,'.$newCity,
        'Existing City Hub,'.$geo['state'].','.$geo['city'],
    ])."\n";

    $response = $this->postJson(route('branch.stations.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('stations.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(2)
        ->and($response->json('failed'))->toBe(1);

    $createdCity = City::query()
        ->where('state_id', $geo['state_id'])
        ->where('name', $newCity)
        ->first();
    $station = Station::query()->where('name', 'New City Hub')->first();

    expect($createdCity)->not->toBeNull()
        ->and($createdCity->is_active)->toBeTrue()
        ->and($station)->not->toBeNull()
        ->and($station->city_id)->toBe($createdCity->id)
        ->and($station->state_id)->toBe($geo['state_id'])
        ->and(Station::query()->where('name', 'Existing City Hub')->exists())->toBeTrue()
        ->and(Station::query()->where('name', 'Unknown State New City')->exists())->toBeFalse()
        ->and(collect($response->json('errors'))->where('row', 3)->pluck('field')->all())->toContain('State');
});

test('station bulk upload does not create a city for a failed row', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationBulkUploadWorkspace();
    $geo = geographyIdsFor('Maharashtra', 'Pune');
    $failedCity = 'Failed Station City '.substr(uniqid(), -6);

    stationBulkUploadActAs($owner);
    seedBranchSession($company, $branch);

    $csv = implode("\n", [
        'Station Name,State,City',
        ','.$geo['state'].','.$failedCity,
        'Saved Hub,'.$geo['state'].','.$geo['city'],
    ])."\n";

    $response = $this->postJson(route('branch.stations.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('stations.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(1)
        ->and(City::query()->where('state_id', $geo['state_id'])->where('name', $failedCity)->exists())->toBeFalse()
        ->and(Station::query()->where('name', 'Saved Hub')->exists())->toBeTrue();
});

test('station bulk upload is forbidden without create permission', function (): void {
    ['viewer' => $viewer, 'company' => $company, 'branch' => $branch] = stationBulkUploadWorkspace();

    stationBulkUploadActAs($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('branch.stations.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('stations.csv', "Station Name\n"),
    ])->assertForbidden();
});
