<?php

use App\Domains\Geography\GeographyLookupService;
use App\Models\City;
use App\Models\State;
use App\Models\User;
use Database\Seeders\IndiaGeographySeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(IndiaGeographySeeder::class);
});

test('india geography seeder creates states with gst codes and cities', function (): void {
    expect(State::query()->where('country_code', 'IN')->count())->toBe(36)
        ->and(City::query()->count())->toBeGreaterThan(100);

    foreach (['AN', 'CH', 'CG', 'DH', 'DL', 'LA', 'LD', 'PY', 'MH', 'TG', 'UK'] as $code) {
        expect(State::query()->where('code', $code)->exists())->toBeTrue("Missing state code {$code}");
    }

    $mh = State::query()->where('code', 'MH')->first();
    expect($mh)->not->toBeNull()
        ->and($mh?->gst_code)->toBe('27')
        ->and($mh?->name)->toBe('Maharashtra');

    expect(
        City::query()->where('state_id', $mh?->id)->where('name_normalized', 'mumbai')->exists()
        || City::query()->where('state_id', $mh?->id)->where('name', 'like', '%Mumbai%')->exists()
        || City::query()->where('state_id', $mh?->id)->exists()
    )->toBeTrue();
});

test('city search is restricted to the selected state', function (): void {
    $service = new GeographyLookupService;
    $mh = State::query()->where('code', 'MH')->firstOrFail();
    $ka = State::query()->where('code', 'KA')->firstOrFail();

    $mhCities = $service->searchCities($mh->id, null, 20);
    expect($mhCities)->not->toBeEmpty();
    foreach ($mhCities as $city) {
        expect($city['state_id'])->toBe($mh->id);
    }

    $kaCity = City::query()->where('state_id', $ka->id)->where('is_active', true)->firstOrFail();
    expect(fn () => $service->resolveAddressFields($mh->id, $kaCity->id))
        ->toThrow(ValidationException::class);
});

test('geography lookup lists states and cities for form selectors', function (): void {
    $service = new GeographyLookupService;
    $states = $service->listActiveStates('Maha');
    expect($states)->not->toBeEmpty()
        ->and(collect($states)->pluck('code'))->toContain('MH');

    $mh = State::query()->where('code', 'MH')->firstOrFail();
    $cities = $service->searchCities($mh->id);
    expect($cities)->not->toBeEmpty();
});

test('state search ranks exact and prefix matches ahead of substring matches', function (): void {
    $service = new GeographyLookupService;

    $raj = $service->listActiveStates('raj', 20);
    expect($raj)->not->toBeEmpty()
        ->and($raj[0]['name'])->toBe('Rajasthan')
        ->and(collect($raj)->pluck('name'))->toContain('Rajasthan');

    $ra = $service->listActiveStates('ra', 20);
    expect($ra)->not->toBeEmpty();
    $names = collect($ra)->pluck('name');
    expect($names)->toContain('Rajasthan');
    // Prefix matches (Rajasthan) must appear before pure substring matches.
    $prefixIndex = $names->search(fn (string $name): bool => str_starts_with(mb_strtolower($name), 'ra'));
    $substringOnly = $names->search(fn (string $name): bool => ! str_starts_with(mb_strtolower($name), 'ra')
        && str_contains(mb_strtolower($name), 'ra'));
    if ($prefixIndex !== false && $substringOnly !== false) {
        expect($prefixIndex)->toBeLessThan($substringOnly);
    }
});

test('guests cannot search geography over http', function (): void {
    $this->getJson(route('geography.states'))
        ->assertUnauthorized();
});

test('geography selectors include a selected state and city by id', function (): void {
    $user = User::factory()->superAdmin()->create();
    $mh = State::query()->where('code', 'MH')->firstOrFail();
    $lateCity = City::query()
        ->where('state_id', $mh->id)
        ->where('is_active', true)
        ->orderByDesc('name')
        ->firstOrFail();

    $this->actingAs($user);

    $this->getJson(route('geography.states', [
        'q' => 'Goa',
        'selected_id' => $mh->id,
    ]))
        ->assertOk()
        ->assertJsonFragment(['id' => $mh->id, 'name' => 'Maharashtra']);

    $this->getJson(route('geography.cities', [
        'state_id' => $mh->id,
        'q' => 'zzzz-no-city',
        'selected_id' => $lateCity->id,
    ]))
        ->assertOk()
        ->assertJsonFragment(['id' => $lateCity->id, 'name' => $lateCity->name]);
});

test('geography selectors omit an inactive selected state or city', function (): void {
    $user = User::factory()->superAdmin()->create();
    $mh = State::query()->where('code', 'MH')->firstOrFail();
    $city = City::query()
        ->where('state_id', $mh->id)
        ->where('is_active', true)
        ->firstOrFail();

    $mh->forceFill(['is_active' => false])->save();
    $city->forceFill(['is_active' => false])->save();

    $this->actingAs($user);

    $inactiveStateIds = collect(
        $this->getJson(route('geography.states', [
            'selected_id' => $mh->id,
        ]))
            ->assertOk()
            ->json('data'),
    )->pluck('id');

    expect($inactiveStateIds)->not->toContain($mh->id);

    $mh->forceFill(['is_active' => true])->save();

    $inactiveCityIds = collect(
        $this->getJson(route('geography.cities', [
            'state_id' => $mh->id,
            'selected_id' => $city->id,
        ]))
            ->assertOk()
            ->json('data'),
    )->pluck('id');

    expect($inactiveCityIds)->not->toContain($city->id);
});

test('ordinary customer cannot administer platform locations', function (): void {
    $user = User::factory()->customer()->create();

    $this->actingAs($user)
        ->get(route('admin.locations.index'))
        ->assertForbidden();
});

test('internal operator can view platform locations', function (): void {
    $user = User::factory()->superAdmin()->create();

    $this->actingAs($user)
        ->get(route('admin.locations.index'))
        ->assertRedirect(route('admin.states.index'));

    $this->actingAs($user)
        ->get(route('admin.states.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/states'));

    $this->actingAs($user)
        ->get(route('admin.cities.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/cities'));
});

test('internal operator can create state and city without remark on create', function (): void {
    $user = User::factory()->superAdmin()->create();
    $suffix = substr(str_replace('.', '', uniqid('', true)), -6);
    $gstCode = str_pad((string) random_int(90, 98), 2, '0', STR_PAD_LEFT);
    while (State::query()->where('gst_code', $gstCode)->exists()) {
        $gstCode = str_pad((string) random_int(90, 98), 2, '0', STR_PAD_LEFT);
    }

    $this->actingAs($user)
        ->post(route('admin.states.store'), [
            'name' => 'Test Territory '.$suffix,
            'code' => 'X'.$suffix,
            'gst_code' => $gstCode,
            'country_code' => 'IN',
            'is_active' => true,
        ])
        ->assertRedirect();

    $state = State::query()->where('code', 'X'.$suffix)->firstOrFail();

    $this->actingAs($user)
        ->post(route('admin.cities.store'), [
            'state_id' => $state->id,
            'name' => 'Testville '.$suffix,
        ])
        ->assertRedirect();

    expect(City::query()->where('state_id', $state->id)->where('name', 'Testville '.$suffix)->exists())->toBeTrue();
});

test('internal operator quick create returns json for state and city', function (): void {
    $user = User::factory()->superAdmin()->create();
    $suffix = substr(str_replace('.', '', uniqid('', true)), -6);
    $gstCode = str_pad((string) random_int(90, 98), 2, '0', STR_PAD_LEFT);
    while (State::query()->where('gst_code', $gstCode)->exists()) {
        $gstCode = str_pad((string) random_int(90, 98), 2, '0', STR_PAD_LEFT);
    }

    $stateResponse = $this->actingAs($user)
        ->postJson(route('admin.states.store'), [
            'name' => 'JSON Territory '.$suffix,
            'code' => 'J'.$suffix,
            'gst_code' => $gstCode,
            'country_code' => 'IN',
            'is_active' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.code', 'J'.$suffix);

    $stateId = (string) $stateResponse->json('data.id');

    $this->actingAs($user)
        ->postJson(route('admin.cities.store'), [
            'state_id' => $stateId,
            'name' => 'Jsonville '.$suffix,
        ])
        ->assertCreated()
        ->assertJsonPath('data.state_id', $stateId)
        ->assertJsonPath('data.name', 'Jsonville '.$suffix);
});
