<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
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

function actAsTgvahanDocumentUser(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

/**
 * @return array<string, mixed>
 */
function tgvahanDocumentWorkspace(): array
{
    return tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
}

test('truck create shows telangana document fetch for an own fleet workspace', function () {
    $ctx = tgvahanDocumentWorkspace();

    actAsTgvahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.vehicles.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/form')
            ->where('canFetchTgvahanDocuments', true)
            ->where('ulip.features.tgvahan_lookup', true));
});

test('selected truck create document types register mapped own vehicle documents from telangana vahan', function () {
    $ctx = tgvahanDocumentWorkspace();

    actAsTgvahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        [
            'registration_number' => 'TG08T1024',
            'tgvahan_document_types' => [
                'registration_certificate',
                'insurance',
                'fitness_certificate',
                'puc',
                'road_tax',
                'national_permit',
            ],
        ],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TG08T1024')->firstOrFail();
    $documents = VehicleDocument::query()
        ->with('documentType')
        ->where('vehicle_id', $vehicle->id)
        ->whereNull('deleted_at')
        ->get()
        ->keyBy(fn (VehicleDocument $document): string => (string) $document->documentType?->code)
        ->all();

    expect($documents)->toHaveKeys([
        'registration_certificate',
        'insurance',
        'fitness_certificate',
        'road_tax',
        'national_permit',
    ])
        ->and($documents)->not->toHaveKey('puc')
        ->and($documents['national_permit']->document_number)->toBe('TG008/2982/NPPUC/2024')
        ->and($documents['national_permit']->expiry_date?->toDateString())->toBe('2029-04-23')
        ->and($documents['registration_certificate']->document_number)->toBe('TG08T1024')
        ->and($documents['insurance']->document_number)->toBe('123')
        ->and($documents['insurance']->issuing_authority)->toBe('CHOLAMANDALAM MS GENERAL INSURANCE COMPANY LTD.')
        ->and($documents['insurance']->expiry_date?->toDateString())->toBe('2025-03-14')
        ->and($documents['fitness_certificate']->expiry_date?->toDateString())->toBe('2026-04-22')
        ->and($documents['road_tax']->expiry_date?->toDateString())->toBe('2024-09-30')
        ->and(UlipApiRequest::query()->where('api_code', 'TGVAHAN_01')->where('was_dispatched', true)->count())->toBe(1)
        ->and(UlipApiRequest::query()->where('api_code', 'VAHAN_04')->where('was_dispatched', true)->count())->toBe(0);
});

test('truck create without selected telangana document types does not register vehicle documents', function () {
    $ctx = tgvahanDocumentWorkspace();

    actAsTgvahanDocumentUser($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.vehicles.store'), array_merge(
        ownVehicleMasterPayload($ctx['owner']),
        ['registration_number' => 'TG08T1024'],
    ))->assertRedirect();

    $vehicle = Vehicle::query()->where('registration_number', 'TG08T1024')->firstOrFail();

    expect(VehicleDocument::query()->where('vehicle_id', $vehicle->id)->count())->toBe(0)
        ->and(UlipApiRequest::query()->where('api_code', 'TGVAHAN_01')->where('was_dispatched', true)->count())->toBe(0);
});
