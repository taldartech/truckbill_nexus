<?php

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\ObsoletePartyRoleMerger;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Models\Party;
use App\Models\PartyRole;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

test('merger assigns customer to consignor and consignee parties without recreating parties', function (): void {
    $ctx = tripWorkspace();
    $consignor = Party::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Legacy Consignor',
        'gstin' => '27AAAAA0000A1Z5',
    ]);
    $consignee = Party::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Legacy Consignee',
    ]);
    $both = Party::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Legacy Dual Role',
    ]);

    foreach ([$consignor, $consignee, $both] as $party) {
        PartyRole::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $ctx['company']->id,
            'party_id' => $party->id,
            'role' => 'consignor',
        ]);
    }
    PartyRole::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'party_id' => $consignee->id,
        'role' => 'consignee',
    ]);
    PartyRole::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'party_id' => $both->id,
        'role' => PartyRoleType::Customer->value,
    ]);
    PartyRole::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'party_id' => $both->id,
        'role' => 'consignee',
    ]);

    $partyIds = [$consignor->id, $consignee->id, $both->id];
    $gstin = $consignor->gstin;

    app(ObsoletePartyRoleMerger::class)->merge();

    expect(Party::query()->whereIn('id', $partyIds)->count())->toBe(3)
        ->and($consignor->fresh()?->gstin)->toBe($gstin);

    foreach ($partyIds as $partyId) {
        $activeRoles = PartyRole::query()
            ->where('party_id', $partyId)
            ->whereNull('deleted_at')
            ->pluck('role')
            ->all();

        expect($activeRoles)->toBe([PartyRoleType::Customer->value])
            ->and(PartyRole::query()->where('party_id', $partyId)->where('role', PartyRoleType::Customer->value)->whereNull('deleted_at')->count())->toBe(1)
            ->and(PartyRole::query()->where('party_id', $partyId)->whereIn('role', ['consignor', 'consignee'])->whereNull('deleted_at')->exists())->toBeFalse();
    }
});

test('customer parties appear in consignor consignee and billing selectors', function (): void {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = Party::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Unified Customer',
    ]);
    PartyRole::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'party_id' => $customer->id,
        'role' => PartyRoleType::Customer->value,
    ]);

    $options = app(PartyOptionQuery::class)->forRoles(
        $ctx['company'],
        $ctx['branch'],
        PartyRoleType::Customer,
    );

    expect(collect($options)->pluck('id')->all())->toContain($customer->id);

    foreach (['customer', 'consignor', 'consignee'] as $role) {
        rbacHttpAs($ctx['owner'], $ctx);
        $ids = collect($this->getJson(route('branch.parties.options', [
            'role' => $role,
            'q' => 'Unified',
            'limit' => 20,
        ]))->assertOk()->json('data'))->pluck('id')->all();

        expect($ids)->toContain($customer->id);
    }
});
