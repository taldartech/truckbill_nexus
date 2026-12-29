<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Company\OwnerBranchAdministrationService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Models\Branch;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function guardCreateSiblingBranch(array $ctx, string $name = 'Depot'): Branch
{
    return app(CompanyWorkspaceService::class)->createBranch($ctx['company'], $name, 'Open depot');
}

function guardHttpAs(User $user, Branch $branch): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($branch->company, $branch);
}

function guardLoginOwner(User $user): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'owner-secret',
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

function guardDeliverCompletedTrip(array $ctx, Trip $trip): void
{
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);
    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr, $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ]);
}

test('branch deactivation is blocked while an ownfleet trip is pending', function () {
    $ctx = tripWorkspace();
    $depot = guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    expect(fn () => app(OwnerBranchAdministrationService::class)->deactivateBranch(
        $ctx['owner'],
        $ctx['branch'],
        'Close depot',
    ))->toThrow(CompanyDomainException::class, 'active trip');

    expect($ctx['branch']->fresh()->isActive())->toBeTrue()
        ->and($trip->fresh()->deleted_at)->toBeNull()
        ->and($depot->fresh()->isActive())->toBeTrue();
});

test('branch deactivation succeeds when remaining trips are completed', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    tripCompleteTrip($ctx, $trip);
    guardDeliverCompletedTrip($ctx, $trip->fresh());

    $deactivated = app(OwnerBranchAdministrationService::class)->deactivateBranch(
        $ctx['owner'],
        $ctx['branch']->fresh(),
        'Depot closed after completed work',
    );

    expect($deactivated->isActive())->toBeFalse();
});

test('branch deactivation succeeds when operational records are soft-deleted', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);

    app(TripService::class)->softDelete($trip, $ctx['member']);
    app(LorryReceiptService::class)->softDelete($lr->fresh(), $ctx['member'], 'Remove leftover bilty');

    $deactivated = app(OwnerBranchAdministrationService::class)->deactivateBranch(
        $ctx['owner'],
        $ctx['branch']->fresh(),
        'Closed after cleanup',
    );

    expect($deactivated->isActive())->toBeFalse();
});

test('owner can enter a deactivated branch and resolve a leftover pending trip', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);

    $ctx['branch']->forceFill(['deactivated_at' => now()])->save();

    guardHttpAs($ctx['owner'], $ctx['branch']->fresh());
    $this->get(route('branch.lorry-receipts.show', $lr))->assertOk();

    app(TripService::class)->softDelete($trip->fresh(), $ctx['owner']);
    tripActivate($ctx['company'], $ctx['branch']->fresh());
    app(LorryReceiptService::class)->softDelete($lr->fresh(), $ctx['owner'], 'Resolve leftover pending trip');

    expect(Trip::withTrashed()->find($trip->id)?->deleted_at)->not->toBeNull();
});

test('members cannot enter a deactivated branch or view its leftover transactions', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);
    $ctx['branch']->forceFill(['deactivated_at' => now()])->save();

    expect(app(CompanyAccessService::class)->canAccessBranch($ctx['member'], $ctx['company'], $ctx['branch']->fresh()))->toBeFalse();

    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->post(route('workspace.branches.enter', [$ctx['company'], $ctx['branch']->fresh()]))
        ->assertForbidden();

    guardHttpAs($ctx['member'], $ctx['branch']->fresh());
    $this->get(route('branch.lorry-receipts.show', $lr))
        ->assertRedirect(route('workspace.landing'));
    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();
});

test('new bilties cannot be created in a deactivated branch', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx);
    $ctx['branch']->forceFill(['deactivated_at' => now()])->save();
    tripActivate($ctx['company'], $ctx['branch']->fresh());

    expect(fn () => tripCreateOwnFleetLr([
        ...$ctx,
        'branch' => $ctx['branch']->fresh(),
        'billingCustomer' => $customer,
    ]))->toThrow(ValidationException::class);

    guardHttpAs($ctx['owner'], $ctx['branch']->fresh());
    $this->get(route('branch.lorry-receipts.create'))->assertForbidden();
});

test('vehicle remains blocked by a pending trip on a deactivated branch and the owner sees actionable details', function () {
    $ctx = tripWorkspace();
    $depot = guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);
    $ctx['branch']->forceFill(['deactivated_at' => now()])->save();

    $depotCtx = [
        ...$ctx,
        'branch' => $depot,
        'member' => $ctx['owner'],
    ];
    tripActivate($ctx['company'], $depot);

    try {
        tripCreatePendingTrip($depotCtx);
        expect(false)->toBeTrue();
    } catch (ValidationException $e) {
        expect($e->errors()['vehicle_id'][0] ?? '')
            ->toContain('Bilty No. '.$lr->lr_number)
            ->toContain($ctx['branch']->name)
            ->toContain('deactivated');
    }
});

test('completed and soft-deleted trips do not block the same vehicle', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $first = tripCreatePendingTrip($ctx);
    tripCompleteTrip($ctx, $first);

    $second = tripCreatePendingTrip($ctx);
    expect($second->id)->not->toBe($first->id);

    app(TripService::class)->softDelete($second, $ctx['member']);
    $secondLr = LorryReceipt::query()->findOrFail($second->lorry_receipt_id);
    app(LorryReceiptService::class)->softDelete($secondLr, $ctx['member'], 'Remove pending bilty');

    $third = tripCreatePendingTrip($ctx);
    expect($third->vehicle_id)->toBe($ctx['vehicle']->id);
});

test('the same vehicle registration in another company does not block trip creation', function () {
    $first = tripWorkspace();
    tripActivate($first['company'], $first['branch']);
    tripCreatePendingTrip($first);

    $second = tripWorkspace();
    $second['vehicle']->forceFill(['registration_number' => $first['vehicle']->registration_number])->save();
    tripActivate($second['company'], $second['branch']);

    $trip = tripCreatePendingTrip($second);

    expect($trip->company_id)->toBe($second['company']->id)
        ->and($trip->vehicle_id)->toBe($second['vehicle']->id);
});

test('owner branch page lists unresolved trips and rejects deactivation over HTTP', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    tripCreatePendingTrip($ctx);

    guardLoginOwner($ctx['owner']);
    $this->get(route('owner.companies.branches.show', [
        'company' => $ctx['company'],
        'branch' => $ctx['branch'],
    ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/branches/show')
            ->where('unresolved.blocked', true)
            ->where('canDeactivate', true)
            ->has('unresolved.records', 2)
            ->where('unresolved.message', fn ($message) => str_contains((string) $message, 'active trip')
                && str_contains((string) $message, 'pending bilty')));

    $this->from(route('owner.companies.branches.show', [
        'company' => $ctx['company'],
        'branch' => $ctx['branch'],
    ]))
        ->post(route('owner.companies.branches.deactivate', [
            'company' => $ctx['company'],
            'branch' => $ctx['branch'],
        ]), [
            'remark' => 'Attempt close with pending trip',
        ])
        ->assertSessionHasErrors('remark');

    expect($ctx['branch']->fresh()->isActive())->toBeTrue();
});

test('owner can reactivate a deactivated branch after leftover work is cleared', function () {
    $ctx = tripWorkspace();
    guardCreateSiblingBranch($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);

    $ctx['branch']->forceFill(['deactivated_at' => now()])->save();
    app(TripService::class)->softDelete($trip->fresh(), $ctx['owner']);
    tripActivate($ctx['company'], $ctx['branch']->fresh());
    app(LorryReceiptService::class)->softDelete($lr->fresh(), $ctx['owner'], 'Clear leftover bilty');

    $reactivated = app(OwnerBranchAdministrationService::class)->reactivateBranch(
        $ctx['owner'],
        $ctx['branch']->fresh(),
        'Resume depot operations',
    );

    expect($reactivated->isActive())->toBeTrue();
});

test('company deactivation is blocked while unresolved operational work remains', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripCreatePendingTrip($ctx);
    $sa = User::factory()->superAdmin()->create();

    expect(fn () => app(CompanyWorkspaceService::class)->deactivateCompany(
        $sa,
        $ctx['company'],
        'Pause company',
    ))->toThrow(CompanyDomainException::class, 'cannot be deactivated');

    expect($ctx['company']->fresh()->isActive())->toBeTrue();
});
