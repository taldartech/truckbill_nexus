<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\OwnerCatalogueItem;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/TyreLayoutFixtures.php';
require_once __DIR__.'/../Support/ValidVehicleRegistration.php';

function vehicleBulkUploadActAs(User $user): void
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

test('truck bulk upload template download returns xlsx', function (): void {
    $ws = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);

    vehicleBulkUploadActAs($ws['owner']);
    seedBranchSession($ws['company'], $ws['branch']);

    $response = $this->get(route('branch.vehicles.bulk-upload.template'));

    $response->assertOk();
    $this->assertStringContainsString(
        'trucks_bulk_upload_template.xlsx',
        (string) $response->headers->get('content-disposition'),
    );

    $tmp = tempnam(sys_get_temp_dir(), 'vbx');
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
        ->and($sheet)->toContain('Truck Number')
        ->and($sheet)->toContain('Ownership')
        ->and($sheet)->toContain('Driver')
        ->and($sheet)->toContain('Tyre Layout')
        ->and($sheet)->toContain('conditionalFormatting')
        ->and($sheet)->toContain('dataValidations')
        ->and($sheet)->toContain('B2:B201')
        ->and($sheet)->toContain('F2:F201')
        ->and($lists)->toBeString()
        ->and($lists)->toContain('Own')
        ->and($lists)->toContain('Market');
});

test('truck bulk upload imports market and own vehicles', function (): void {
    $ws = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    $geo = geographyIdsFor('Maharashtra', 'Pune');

    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ws['owner']->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'name' => 'Bulk Open Body',
        'code' => null,
        'is_active' => true,
    ]);
    $tyreLayout = createOwnerTyreLayout($ws['owner'], 'Bulk Layout 10W');

    $truckOwner = app(PartyService::class)->create(
        actor: $ws['owner'],
        company: $ws['company'],
        branch: null,
        attributes: [
            'name' => 'Bulk Truck Owner',
            'contact_number' => '9811100011',
            'pan' => 'AAAAA1234A',
            'state' => $geo['state'],
            'city' => $geo['city'],
        ],
        roles: [[
            'role' => PartyRoleType::TruckOwner->value,
            'attributes' => [
                'pan' => 'AAAAA1234A',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 2,
            ],
        ]],
        remark: 'Bulk truck owner',
    );

    $marketReg = validVehicleRegistration('MKT1');
    $ownReg = validVehicleRegistration('OWN1');

    vehicleBulkUploadActAs($ws['owner']);
    seedBranchSession($ws['company'], $ws['branch']);

    $csv = implode("\n", [
        'Truck Number,Ownership,Truck Type,Tyre Layout,Truck Owner,Driver,Registration Date,Make,Active',
        $marketReg.',market,,,'.$truckOwner->name.',,, ,Yes',
        $ownReg.',own,'.$truckType->name.','.$tyreLayout->name.',,,2024-01-15,Tata,Yes',
    ])."\n";

    $response = $this->postJson(route('branch.vehicles.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('trucks.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(2)
        ->and($response->json('failed'))->toBe(0);

    $market = Vehicle::query()
        ->where('company_id', $ws['company']->id)
        ->where('registration_number', $marketReg)
        ->first();
    $own = Vehicle::query()
        ->where('company_id', $ws['company']->id)
        ->where('registration_number', $ownReg)
        ->first();

    expect($market)->not->toBeNull()
        ->and($market->ownership)->toBe(VehicleOwnership::Market)
        ->and($market->owner_party_id)->toBe($truckOwner->id)
        ->and($own)->not->toBeNull()
        ->and($own->ownership)->toBe(VehicleOwnership::Own)
        ->and($own->truck_type_id)->toBe($truckType->id)
        ->and($own->tyre_layout_id)->toBe($tyreLayout->id)
        ->and($own->make)->toBe('Tata');
});

test('truck bulk upload reports mandatory blanks, invalid registration and duplicates', function (): void {
    $ws = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);

    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ws['owner']->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'name' => 'Bulk Container',
        'code' => null,
        'is_active' => true,
    ]);
    $tyreLayout = createOwnerTyreLayout($ws['owner'], 'Bulk Layout 6W');
    $okReg = validVehicleRegistration('OK01');
    $dupReg = validVehicleRegistration('DUP1');

    vehicleBulkUploadActAs($ws['owner']);
    seedBranchSession($ws['company'], $ws['branch']);

    $csv = implode("\n", [
        'Truck Number,Ownership,Truck Type,Tyre Layout',
        ',market,,',
        'BADREG,market,,',
        $okReg.',own,,',
        $dupReg.',own,'.$truckType->name.','.$tyreLayout->name,
        $dupReg.',market,,',
        $okReg.',market,,',
    ])."\n";

    $response = $this->postJson(route('branch.vehicles.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('trucks.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(2)
        ->and($response->json('failed'))->toBe(4);

    $errors = collect($response->json('errors'));
    expect($errors->where('row', 2)->pluck('field')->all())->toContain('Truck Number')
        ->and($errors->where('row', 3)->pluck('field')->all())->toContain('Truck Number')
        ->and($errors->where('row', 4)->pluck('field')->all())->toContain('Truck Type')
        ->and($errors->where('row', 4)->pluck('field')->all())->toContain('Tyre Layout')
        ->and($errors->where('row', 6)->pluck('message')->implode(' '))->toContain('Duplicate');
});

test('truck bulk upload rejects an active duplicate and allows a soft-deleted registration', function (): void {
    $ws = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ws['owner']->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'name' => 'Reuse Container',
        'code' => null,
        'is_active' => true,
    ]);
    $tyreLayout = createOwnerTyreLayout($ws['owner'], 'Reuse Layout 6W');
    $activeReg = validVehicleRegistration('ACT1');
    $reuseReg = validVehicleRegistration('REU1');

    $active = app(VehicleService::class)->create($ws['owner'], $ws['company'], $ws['branch'], [
        'registration_number' => $activeReg,
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $tyreLayout->id,
    ], 'Seed active truck');
    $reusable = app(VehicleService::class)->create($ws['owner'], $ws['company'], $ws['branch'], [
        'registration_number' => $reuseReg,
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $tyreLayout->id,
    ], 'Seed reusable truck');
    app(VehicleService::class)->softDelete($ws['owner'], $reusable, 'Release registration');

    vehicleBulkUploadActAs($ws['owner']);
    seedBranchSession($ws['company'], $ws['branch']);

    $csv = implode("\n", [
        'Truck Number,Ownership,Truck Type,Tyre Layout',
        $activeReg.',own,'.$truckType->name.','.$tyreLayout->name,
        $reuseReg.',own,'.$truckType->name.','.$tyreLayout->name,
    ])."\n";

    $response = $this->postJson(route('branch.vehicles.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('reuse.csv', $csv),
    ]);

    $response->assertOk();
    expect($response->json('successful'))->toBe(1)
        ->and($response->json('failed'))->toBe(1)
        ->and(collect($response->json('errors'))->pluck('message')->implode(' '))->toContain('already exists')
        ->and(Vehicle::query()->where('registration_number', $reuseReg)->count())->toBe(1)
        ->and($active->fresh()?->deleted_at)->toBeNull();
});

test('truck bulk upload is forbidden without create permission', function (): void {
    $ws = tripWorkspace([SubscriptionModule::Broker->value]);

    vehicleBulkUploadActAs($ws['viewer']);
    seedBranchSession($ws['company'], $ws['branch']);

    $this->postJson(route('branch.vehicles.bulk-upload'), [
        'file' => UploadedFile::fake()->createWithContent('trucks.csv', "Truck Number\n"),
    ])->assertForbidden();
});
