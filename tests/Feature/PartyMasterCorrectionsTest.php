<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\CustomerWebSession;
use App\Models\LorryHireTdsSnapshot;
use App\Models\Party;
use App\Models\PartyRole;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../Support/PartloadHelpers.php';
require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function partyCorrectionsActAsOwner(array $ctx): void
{
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    test()->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

/**
 * @return array<string, mixed>
 */
function partyCorrectionsChargeAttributes(): array
{
    return [
        'default_bilty_charge' => 50,
        'default_bilty_charge_type' => 'fixed',
        'default_surcharge' => 2.5,
        'default_surcharge_type' => 'percentage',
    ];
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  list<string>  $roles
 * @param  array<string, mixed>  $extra
 */
function partyCorrectionsCreate(array $ctx, string $name, array $roles, array $extra = []): Party
{
    return app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => $name,
        'contact_number' => '9876500001',
        'state' => 'MH',
        'city' => 'Mumbai',
        ...$extra,
    ], array_map(fn (string $role): array => ['role' => $role], $roles), 'Create party');
}

test('partload default charges are stored only for customer parties of a partload-entitled company', function (): void {
    $partload = partloadWorkspace();
    $customer = partyCorrectionsCreate($partload, 'Entitled Customer', [PartyRoleType::Customer->value], partyCorrectionsChargeAttributes());
    $vendor = partyCorrectionsCreate($partload, 'Entitled Vendor', [PartyRoleType::GeneralVendor->value], [
        ...partyCorrectionsChargeAttributes(),
        'contact_person' => 'Vendor Desk',
    ]);

    expect((string) $customer->default_bilty_charge)->toBe('50.00')
        ->and($customer->default_surcharge_type)->toBe('percentage')
        ->and($vendor->default_bilty_charge)->toBeNull()
        ->and($vendor->default_surcharge)->toBeNull();

    TenantContextHolder::clear();
    $broker = brokerWorkspace();
    $brokerCustomer = partyCorrectionsCreate($broker, 'Broker Customer', [PartyRoleType::Customer->value], partyCorrectionsChargeAttributes());

    expect($brokerCustomer->default_bilty_charge)->toBeNull()
        ->and($brokerCustomer->default_surcharge)->toBeNull();
});

test('hidden partload default charges keep existing values on update', function (): void {
    $ctx = brokerWorkspace();
    $party = partyCorrectionsCreate($ctx, 'Lapsed Partload Customer', [PartyRoleType::Customer->value]);
    $party->forceFill(['default_bilty_charge' => '40.00', 'default_bilty_charge_type' => 'fixed'])->save();

    app(PartyService::class)->update(
        $ctx['owner'],
        $party,
        ['name' => 'Lapsed Partload Customer', 'default_bilty_charge' => 99],
        'Rename',
        [['role' => PartyRoleType::Customer->value]],
    );

    expect((string) $party->refresh()->default_bilty_charge)->toBe('40.00');
});

test('removing the customer role keeps configured partload default charges', function (): void {
    $ctx = partloadWorkspace();
    $party = partyCorrectionsCreate($ctx, 'Role Change Customer', [PartyRoleType::Customer->value, PartyRoleType::GeneralVendor->value], [
        ...partyCorrectionsChargeAttributes(),
        'contact_person' => 'Role Change Desk',
    ]);

    app(PartyService::class)->update(
        $ctx['owner'],
        $party,
        ['name' => 'Role Change Customer', 'default_bilty_charge' => 0],
        'Drop customer role',
        [['role' => PartyRoleType::GeneralVendor->value]],
    );

    expect((string) $party->refresh()->default_bilty_charge)->toBe('50.00');
});

test('party forms expose default charges only to partload-entitled companies', function (): void {
    $partload = partloadWorkspace();
    partyCorrectionsActAsOwner($partload);
    $this->get(route('branch.parties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canEditDefaultCharges', true));

    TenantContextHolder::clear();
    $broker = brokerWorkspace();
    $party = partyCorrectionsCreate($broker, 'Broker Edit Customer', [PartyRoleType::Customer->value]);
    partyCorrectionsActAsOwner($broker);
    $this->get(route('branch.parties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canEditDefaultCharges', false));

    partyCorrectionsActAsOwner($broker);
    $this->get(route('branch.parties.edit', $party))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canEditDefaultCharges', false));
});

test('party view shows partload default charges only for entitled customer parties', function (): void {
    $partload = partloadWorkspace();
    $customer = partyCorrectionsCreate($partload, 'Charged View Customer', [PartyRoleType::Customer->value], partyCorrectionsChargeAttributes());
    partyCorrectionsActAsOwner($partload);

    $this->get(route('branch.parties.show', $customer))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('party.sections', fn ($sections): bool => collect($sections)->contains(
                fn (array $section): bool => $section['key'] === 'partload_charges'
                    && $section['items'][0] === ['label' => 'Bilty Charge', 'value' => '₹50.00']
                    && $section['items'][1] === ['label' => 'Surcharge', 'value' => '2.5%'],
            )));

    $noFreightViewer = rbacCustomBranchPersona($partload, 'customer.no_freight.'.Str::lower(Str::random(4)), 'No Freight Viewer', [
        PermissionCodes::PLATFORM_VIEW,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $noFreightViewer->id)->delete();
    $this->actingAs($noFreightViewer);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($partload['company'], $partload['branch']);

    $this->get(route('branch.parties.show', $customer))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('party.sections', fn ($sections): bool => ! collect($sections)->contains('key', 'partload_charges')));

    TenantContextHolder::clear();
    $broker = brokerWorkspace();
    $brokerCustomer = partyCorrectionsCreate($broker, 'Lapsed View Customer', [PartyRoleType::Customer->value]);
    $brokerCustomer->forceFill(['default_bilty_charge' => '40.00'])->save();
    partyCorrectionsActAsOwner($broker);

    $this->get(route('branch.parties.show', $brokerCustomer))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('party.sections', fn ($sections): bool => ! collect($sections)->contains('key', 'partload_charges')));
});

test('a new transporter role defaults the goods vehicle count to zero without overwriting entered counts', function (): void {
    $ctx = brokerWorkspace();
    $transporterAttributes = ['pan' => 'AABCT1234E', 'pan_status' => 'active', 'declaration' => false];

    $withoutCount = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Zero Fleet Transporter',
        'contact_number' => '9876500002',
        'pan' => 'AABCT1234E',
        'state' => 'MH',
        'city' => 'Mumbai',
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => $transporterAttributes]], 'Create');

    $withCount = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Counted Fleet Transporter',
        'contact_number' => '9876500003',
        'pan' => 'AABCT1234E',
        'state' => 'MH',
        'city' => 'Mumbai',
    ], [['role' => PartyRoleType::Transporter->value, 'attributes' => [...$transporterAttributes, 'goods_vehicles_count' => 7]]], 'Create');

    $customer = partyCorrectionsCreate($ctx, 'Customer Turned Transporter', [PartyRoleType::Customer->value], ['pan' => 'AABCT1234E']);
    app(PartyService::class)->update($ctx['owner'], $customer, ['name' => 'Customer Turned Transporter'], 'Add transporter role', [
        ['role' => PartyRoleType::Customer->value],
        ['role' => PartyRoleType::Transporter->value, 'attributes' => $transporterAttributes],
    ]);

    $countFor = fn (Party $party): mixed => PartyRole::query()
        ->where('party_id', $party->id)
        ->where('role', PartyRoleType::Transporter->value)
        ->firstOrFail()
        ->role_attributes['goods_vehicles_count'] ?? null;

    expect($countFor($withoutCount))->toBe(0)
        ->and($countFor($withCount))->toBe(7)
        ->and($countFor($customer))->toBe(0);

    partyCorrectionsActAsOwner($ctx);
    $this->get(route('branch.parties.show', $withoutCount))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('party.sections', fn ($sections): bool => collect($sections)
                ->flatMap(fn (array $section): array => $section['items'])
                ->contains(['label' => 'Goods Vehicle Count', 'value' => '0'])));
});

test('lorry hire view omits internal tds snapshot metadata while keeping the snapshot and declaration status', function (): void {
    (new TdsReferenceRulesSeeder)->run();
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $snapshot = LorryHireTdsSnapshot::query()->where('lorry_hire_id', $hire->id)->firstOrFail();

    partyCorrectionsActAsOwner($ctx);
    $this->get(route('branch.broker.lorry-hires.show', $hire))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('lorryHire.tds_snapshot')
            ->where('lorryHire.tds_declaration_submitted', $snapshot->declaration_status === 'valid')
            ->where('lorryHire.tds_percent', $hire->tds_percent));
});
