<?php

/**
 * Legacy reference: legacy/truckbill_broker/tests/Feature/Consignee/ConsigneeTest.php
 *
 * Adapted parity coverage for ConsigneeTest scenarios (LEG-BRO-00296 .. LEG-BRO-00303)
 * against Nexus Unified Party Master (/parties).
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\CustomerWebSession;
use App\Models\Party;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function partyParityActAs(array $ctx, string|User $user = 'member'): User
{
    $actor = is_string($user) ? $ctx[$user] : $user;
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return $actor;
}

test('[LEG-BRO-00296] index returns unified party master inertia view', function () {
    $ctx = brokerWorkspace();
    partyParityActAs($ctx, 'member');

    $this->get(route('branch.parties.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/masters/parties/index'));
});

test('[LEG-BRO-00297] store creates consignee party with company scope', function () {
    $ctx = brokerWorkspace();
    partyParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Consignee One',
        'contact_number' => '9876543210',
        'state' => 'Maharashtra',
        'city' => 'Pune',
        'gstin' => '27abcde1234f1z5',
        'pan' => 'abcde1234f',
        'address' => 'Plot 12, Industrial Area',
        'roles' => [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
    ])->assertRedirect();

    $party = Party::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', 'Consignee One')
        ->first();

    expect($party)->not->toBeNull()
        ->and($party->gstin)->toBe('27ABCDE1234F1Z5')
        ->and($party->pan)->toBe('ABCDE1234F');
});

test('[LEG-BRO-00298] store with email creates no customer login user and sends no mail', function () {
    Mail::fake();
    $ctx = brokerWorkspace();
    $userCountBefore = User::query()->count();
    partyParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Email Consignee',
        'contact_number' => '9876543211',
        'email' => 'consignee.portal@example.com',
        'state' => 'Gujarat',
        'city' => 'Surat',
        'roles' => [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
    ])->assertRedirect();

    expect(User::query()->count())->toBe($userCountBefore)
        ->and(User::query()->where('email', 'consignee.portal@example.com')->exists())->toBeFalse();
    Mail::assertNothingSent();
});

test('[LEG-BRO-00299] legacy portal routes no longer exist', function () {
    $ctx = brokerWorkspace();
    partyParityActAs($ctx, 'member');

    $this->get('/transporter/payments')->assertNotFound();
    $this->get('/transporter/freight-bookings')->assertNotFound();
    $this->get('/customer/invoices')->assertNotFound();
    $this->get('/customer/lorry-receipts')->assertNotFound();
});

test('[LEG-BRO-00301] update changes fields and uppercases pan and gstin', function () {
    $ctx = brokerWorkspace();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Old Consignee',
        'contact_number' => '9876543212',
        'state' => 'Maharashtra',
        'city' => 'Pune',
    ], [['role' => PartyRoleType::Customer->value]], 'Create party');

    partyParityActAs($ctx, 'member');

    $this->patch(route('branch.parties.update', [$party]), [
        'name' => 'Updated Consignee',
        'contact_number' => '9876543219',
        'state' => 'Gujarat',
        'city' => 'Vadodara',
        'pan' => 'zyxwv9876a',
        'gstin' => '24zyxwv9876a1z5',
        'remark' => 'Updated GSTIN and PAN casing',
    ])->assertRedirect(route('branch.parties.show', [$party]));

    $fresh = $party->fresh();
    expect($fresh->name)->toBe('Updated Consignee')
        ->and($fresh->pan)->toBe('ZYXWV9876A')
        ->and($fresh->gstin)->toBe('24ZYXWV9876A1Z5');
});

test('[LEG-BRO-00302] destroy soft deletes party with required remark', function () {
    $ctx = brokerWorkspace();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Deletable Consignee',
        'contact_number' => '9876543213',
        'state' => 'Maharashtra',
        'city' => 'Mumbai',
    ], [['role' => PartyRoleType::Customer->value]], 'Create party');

    partyParityActAs($ctx, 'member');

    $this->delete(route('branch.parties.destroy', [$party]), [
        'remark' => 'Obsolete consignee master',
    ])->assertRedirect(route('branch.parties.index'));

    expect(Party::query()->whereKey($party->id)->exists())->toBeFalse()
        ->and(Party::withTrashed()->whereKey($party->id)->exists())->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', Party::class)->where('subject_id', $party->id)->where('remark', 'Obsolete consignee master')->exists())->toBeTrue();
});

test('[LEG-BRO-00303] get party details returns json payload', function () {
    $ctx = brokerWorkspace();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Json Detail Consignee',
        'contact_number' => '9876543214',
        'state' => 'Maharashtra',
        'city' => 'Nagpur',
        'gstin' => '27ABCDE1234F1Z5',
    ], [['role' => PartyRoleType::Customer->value]], 'Create party');

    partyParityActAs($ctx, 'member');

    $this->getJson(route('branch.parties.show', [$party]))
        ->assertOk()
        ->assertJsonPath('data.id', $party->id)
        ->assertJsonPath('data.name', 'Json Detail Consignee')
        ->assertJsonPath('data.gstin', '27ABCDE1234F1Z5');
});
