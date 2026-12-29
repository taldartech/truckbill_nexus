<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\CustomerWebSession;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/VehicleMasterFixtures.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    config([
        'ulip.enabled' => true,
        'inertia.ssr.enabled' => false,
    ]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function actAsVahanDocumentUser(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

/**
 * @return array<string, mixed>
 */
function vahanDocumentWorkspace(array $modules = [SubscriptionModule::OwnFleet->value]): array
{
    return tripWorkspace($modules, ['vehicle_documents']);
}

/**
 * @return array<string, VehicleDocument>
 */
function documentsByTypeCode(Vehicle $vehicle): array
{
    return VehicleDocument::query()
        ->with('documentType')
        ->where('vehicle_id', $vehicle->id)
        ->whereNull('deleted_at')
        ->get()
        ->keyBy(fn (VehicleDocument $document): string => (string) $document->documentType?->code)
        ->all();
}

test('selected truck create document types register mapped own vehicle documents from vahan', function () {
    $ctx = vahanDocumentWorkspace();
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    actAsVahanDocumentUser($owner);
    seedBranchSession($company, $branch);

    $this->get(route('branch.vehicles.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/form')
            ->where('canFetchVehicleDocuments', true)
            ->where('canFetchVahanChassisDocuments', true));

    actAsVahanDocumentUser($owner);
    seedBranchSession($company, $branch);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($owner),
        [
            'registration_number' => 'TN28AQ3165',
            'vahan_document_types' => [
                'registration_certificate',
                'insurance',
                'fitness_certificate',
                'puc',
                'road_tax',
            ],
        ],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TN28AQ3165')->firstOrFail();
    $documents = documentsByTypeCode($vehicle);

    expect($documents)->toHaveKeys([
        'registration_certificate',
        'insurance',
        'fitness_certificate',
        'puc',
        'road_tax',
    ])
        ->and($documents)->not->toHaveKey('national_permit')
        ->and($documents['registration_certificate']->document_number)->toBe('TN28AQ3165')
        ->and($documents['insurance']->document_number)->toBe('N7222771')
        ->and($documents['insurance']->issuing_authority)->toBe('IFFCO Tokio General Insurance Co. Ltd.')
        ->and($documents['insurance']->expiry_date?->toDateString())->toBe('2027-05-02')
        ->and($documents['fitness_certificate']->expiry_date?->toDateString())->toBe('2026-10-29')
        ->and($documents['puc']->expiry_date?->toDateString())->toBe('2027-02-03')
        ->and($documents['road_tax']->expiry_date?->toDateString())->toBe('2026-09-30')
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(1);
});

test('selected truck create document types register mapped own vehicle documents from vahan chassis lookup', function () {
    $ctx = vahanDocumentWorkspace();
    $owner = $ctx['owner'];
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    actAsVahanDocumentUser($owner);
    seedBranchSession($company, $branch);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($owner),
        [
            'registration_number' => 'UP32NY5563',
            'chassis_number' => 'MBJTYKL1SPK188136',
            'engine_number' => '62242',
            'vahan_lookup_source' => 'vahan05',
            'vahan_document_types' => [
                'registration_certificate',
                'insurance',
                'fitness_certificate',
                'puc',
                'road_tax',
            ],
        ],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'UP32NY5563')->firstOrFail();
    $documents = documentsByTypeCode($vehicle);

    expect($documents)->toHaveKeys([
        'registration_certificate',
        'insurance',
        'fitness_certificate',
        'puc',
        'road_tax',
    ])
        ->and($documents['registration_certificate']->document_number)->toBe('UP32NY5563')
        ->and($documents['insurance']->document_number)->toBe('177974/N0003107554')
        ->and($documents['insurance']->issuing_authority)->toBe('SBI GENERAL INS CO LTD')
        ->and($documents['insurance']->expiry_date?->toDateString())->toBe('2026-10-30')
        ->and($documents['fitness_certificate']->expiry_date?->toDateString())->toBe('2038-11-05')
        ->and($documents['puc']->expiry_date?->toDateString())->toBe('2026-08-13')
        ->and($documents['road_tax']->expiry_date?->toDateString())->toBe('2038-11-05')
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_05')->where('was_dispatched', true)->count())->toBe(1)
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(0);
});

test('truck create registers only the selected vahan document types', function () {
    $ctx = vahanDocumentWorkspace();

    actAsVahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        [
            'registration_number' => 'TN28AQ3165',
            'vahan_document_types' => ['insurance', 'puc'],
        ],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TN28AQ3165')->firstOrFail();
    $documents = documentsByTypeCode($vehicle);

    expect($documents)->toHaveKeys(['insurance', 'puc'])
        ->and($documents)->not->toHaveKey('registration_certificate')
        ->and($documents)->not->toHaveKey('fitness_certificate')
        ->and($documents)->not->toHaveKey('road_tax');
});

test('truck create without selected document types does not register vehicle documents from vahan', function () {
    $ctx = vahanDocumentWorkspace();

    actAsVahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        ['registration_number' => 'TN28AQ3165'],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TN28AQ3165')->firstOrFail();

    expect(VehicleDocument::query()->where('vehicle_id', $vehicle->id)->count())->toBe(0)
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(0);
});

test('market truck create ignores selected vahan document types', function () {
    $ctx = vahanDocumentWorkspace([
        SubscriptionModule::OwnFleet->value,
        SubscriptionModule::Broker->value,
    ]);

    actAsVahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), [
        'registration_number' => 'TN28AQ3165',
        'ownership' => VehicleOwnership::Market->value,
        'vahan_document_types' => ['insurance'],
    ])->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TN28AQ3165')->firstOrFail();

    expect($vehicle->ownership)->toBe(VehicleOwnership::Market)
        ->and(VehicleDocument::query()->where('vehicle_id', $vehicle->id)->count())->toBe(0)
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(0);
});

test('missing vahan expiry skips that selected vehicle document type', function () {
    $ctx = vahanDocumentWorkspace();

    actAsVahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        [
            'registration_number' => 'TN28AQ3166',
            'vahan_document_types' => ['insurance', 'puc'],
        ],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TN28AQ3166')->firstOrFail();
    $documents = documentsByTypeCode($vehicle);

    expect($documents)->toHaveKey('puc')
        ->and($documents)->not->toHaveKey('insurance');
});

test('vahan failure keeps the created truck and does not register documents', function () {
    $ctx = vahanDocumentWorkspace();

    actAsVahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        [
            'registration_number' => 'MH12AB1234',
            'vahan_document_types' => ['insurance'],
        ],
    ))
        ->assertRedirect()
        ->assertSessionHas('warning');

    $vehicle = Vehicle::query()->where('registration_number', 'MH12AB1234')->firstOrFail();

    expect(VehicleDocument::query()->where('vehicle_id', $vehicle->id)->count())->toBe(0);
});

test('document manage denial skips vahan document create after the truck is saved', function () {
    $ctx = vahanDocumentWorkspace();

    tripRevoke('customer.admin', PermissionCodes::FLEET_DOCUMENT_MANAGE);
    actAsVahanDocumentUser($ctx['member']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        [
            'registration_number' => 'TN28AQ3165',
            'vahan_document_types' => ['insurance'],
        ],
    ))
        ->assertRedirect()
        ->assertSessionHas('warning');

    $vehicle = Vehicle::query()->where('registration_number', 'TN28AQ3165')->firstOrFail();

    expect(VehicleDocument::query()->where('vehicle_id', $vehicle->id)->count())->toBe(0);
});
