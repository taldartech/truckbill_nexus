<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\Ulip\UlipApiRequest;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleEchallan;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    config([
        'ulip.enabled' => true,
        'inertia.ssr.enabled' => false,
    ]);
    fakeUlipHttp();
    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function echallanCustomer(): array
{
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Echallan Lookup Co');
    $branch = $company->branches()->firstOrFail();
    $vehicle = Vehicle::factory()->own()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'KL150000',
    ]);

    return [$owner, $company, $branch, $vehicle];
}

function actAsEchallanCustomer(User $user): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
}

test('company owner can review e-challan details and an invalid vehicle is not dispatched', function () {
    [$owner, $company, $branch, $vehicle] = echallanCustomer();

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL-15',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'ECHALLAN_01')->where('was_dispatched', true)->count())->toBe(0);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'kl150000',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('result.vehicle_number', 'KL150000')
        ->assertJsonPath('result.pending.0.challan_no', 'KL548476230713105383')
        ->assertJsonPath('result.pending.0.dl_no', 'KL0120230001234')
        ->assertJsonPath('result.disposed.0.challan_no', 'KL48648220311113821');

    expect(VehicleEchallan::query()->where('vehicle_id', $vehicle->id)->count())->toBe(2)
        ->and(VehicleEchallan::query()->where('challan_no', 'KL548476230713105383')->value('list_bucket'))->toBe(VehicleEchallan::BUCKET_PENDING);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->get(route('branch.vehicles.show', $vehicle))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/masters/vehicles/show')
            ->where('echallanRecords.pending.0.challan_no', 'KL548476230713105383')
            ->where('echallanRecords.disposed.0.challan_no', 'KL48648220311113821'));

    $noDataVehicle = Vehicle::factory()->own()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'registration_number' => 'KL07CD9999',
    ]);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $noDataVehicle->id,
        'vehicle_number' => 'KL07CD9999',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'no_data');
});

test('a later fetch updates an existing challan without creating a duplicate', function () {
    [$owner, $company, $branch, $vehicle] = echallanCustomer();

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL150000',
    ])->assertOk()->assertJsonPath('status', 'success');

    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/*' => function ($request) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            if (str_contains($path, 'login') || str_contains($path, '/user/')) {
                return Http::response(['token' => 'ulip-test-token'], 200);
            }

            $payload = ulipFakeEchallanSuccess();
            $payload['response'][0]['response']['data']['Pending_data'] = [];
            $payload['response'][0]['response']['data']['Disposed_data'][] = [
                'challan_no' => 'KL548476230713105383',
                'challan_status' => 'Disposed',
                'challan_date_time' => '01-09-2023 17:36:00',
                'fine_imposed' => '7750',
                'received_amount' => 7750,
                'dl_no' => 'KL0120230001234',
                'name_of_violator' => 'T**T P*T L*D',
                'offence_details' => [[
                    'act' => 'S130(4)',
                    'name' => 'Fitness certificate (CF) of a transport vehicle not produced on demand for examination by the officer authorised.',
                ]],
            ];

            return Http::response($payload, 200);
        },
    ]);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL150000',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('result.pending_count', 0)
        ->assertJsonPath('result.disposed_count', 2);

    expect(VehicleEchallan::query()->where('vehicle_id', $vehicle->id)->count())->toBe(2)
        ->and(VehicleEchallan::query()->where('challan_no', 'KL548476230713105383')->value('list_bucket'))->toBe(VehicleEchallan::BUCKET_DISPOSED)
        ->and(VehicleEchallan::query()->where('challan_no', 'KL548476230713105383')->value('challan_status'))->toBe('Disposed');
});

test('a failed e-challan lookup keeps previously saved challans', function () {
    [$owner, $company, $branch, $vehicle] = echallanCustomer();

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL150000',
    ])->assertOk()->assertJsonPath('status', 'success');

    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST);
    replaceUlipHttpFake([
        $host.'/*' => Http::response(['message' => 'upstream unavailable'], 503),
    ]);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);
    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL150000',
    ])
        ->assertOk()
        ->assertJsonPath('status', 'error')
        ->assertJsonPath('result.pending.0.challan_no', 'KL548476230713105383')
        ->assertJsonPath('result.disposed.0.challan_no', 'KL48648220311113821');

    expect(VehicleEchallan::query()->where('vehicle_id', $vehicle->id)->count())->toBe(2);
});

test('a branch viewer cannot look up e-challan details', function () {
    [$owner, $company, $branch, $vehicle] = echallanCustomer();
    $viewer = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($company, $viewer, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    $role = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.viewer')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        $role,
        'Grant viewer',
    );

    actAsEchallanCustomer($viewer);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL150000',
    ])
        ->assertForbidden();
});

test('e-challan lookup rejects a vehicle number that does not belong to the truck', function () {
    [$owner, $company, $branch, $vehicle] = echallanCustomer();

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $vehicle->id,
        'vehicle_number' => 'KL07AB1234',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('status', 'invalid');

    expect(UlipApiRequest::query()->where('api_code', 'ECHALLAN_01')->where('was_dispatched', true)->count())->toBe(0);
});

test('e-challan lookup cannot read another company truck', function () {
    [$owner, $company, $branch] = echallanCustomer();
    $otherOwner = User::factory()->customer()->create();
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Other Echallan Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();
    $foreignVehicle = Vehicle::factory()->own()->create([
        'company_id' => $otherCompany->id,
        'branch_id' => $otherBranch->id,
        'registration_number' => 'KL07AB1234',
    ]);

    actAsEchallanCustomer($owner);
    seedBranchSession($company, $branch);

    $this->postJson(route('echallan.lookup'), [
        'vehicle_id' => $foreignVehicle->id,
        'vehicle_number' => 'KL07AB1234',
    ])
        ->assertNotFound();

    expect(UlipApiRequest::query()->where('api_code', 'ECHALLAN_01')->where('was_dispatched', true)->count())->toBe(0)
        ->and(VehicleEchallan::query()->where('vehicle_id', $foreignVehicle->id)->count())->toBe(0);
});
