<?php

declare(strict_types=1);

use App\Models\Crm\Lead;
use App\Models\Ulip\UlipApi;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\UlipApiCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Cache::flush();
    config([
        'ulip.enabled' => true,
        'ulip.mca_crm_purpose_enabled' => true,
        'inertia.ssr.enabled' => false,
    ]);
    fakeUlipHttp();

    (new RbacSeeder)->run();
    (new UlipApiCatalogueSeeder)->run();
});

function ulipSuperAdmin(): User
{
    return User::factory()->internal()->superAdmin()->create();
}

function ulipBranchCustomer(): User
{
    return User::factory()->create();
}

test('super admin can access mca search and run company lookup', function (): void {
    $admin = ulipSuperAdmin();

    $this->actingAs($admin)
        ->get(route('admin.ulip.dashboard'))
        ->assertRedirect('/admin/ulip/mca');

    $this->actingAs($admin)
        ->get(route('admin.ulip.mca.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('admin.ulip.catalogue'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('admin.ulip.logs'))
        ->assertOk();

    $this->actingAs($admin)
        ->post(route('admin.ulip.mca.company'), [
            'cin' => 'U01100AP2018PTC107442',
        ])
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/ulip/mca/search')
            ->where('company_result.status', 'success'));
});

test('branch customer cannot access ulip admin routes', function (): void {
    $user = ulipBranchCustomer();

    $this->actingAs($user)
        ->get(route('admin.ulip.mca.index'))
        ->assertForbidden();
});

test('internal user without ulip permissions is rejected', function (): void {
    $internal = User::factory()->internal()->create();

    $this->actingAs($internal)
        ->get(route('admin.ulip.mca.index'))
        ->assertForbidden();
});

test('mca add to lead creates lead in mock mode and duplicate cin opens existing', function (): void {
    $admin = ulipSuperAdmin();

    $this->actingAs($admin)
        ->post(route('admin.ulip.mca.add-to-lead'), [
            'confirm' => true,
            'cin' => 'U01100AP2018PTC107442',
            'company_name' => 'TRUCKBILL MOCK LOGISTICS PRIVATE LIMITED',
        ])
        ->assertRedirect();

    $lead = Lead::query()->where('cin', 'U01100AP2018PTC107442')->first();
    expect($lead)->not->toBeNull()
        ->and($lead->source->value)->toBe('ulip_mca')
        ->and($lead->source_channel)->toBe('ULIP-MCA');

    $this->actingAs($admin)
        ->post(route('admin.ulip.mca.add-to-lead'), [
            'confirm' => true,
            'cin' => 'U01100AP2018PTC107442',
            'company_name' => 'TRUCKBILL MOCK LOGISTICS PRIVATE LIMITED',
        ])
        ->assertRedirect(route('admin.crm.leads.show', $lead));

    expect(Lead::query()->where('cin', 'U01100AP2018PTC107442')->count())->toBe(1);
});

test('production mca crm gate blocks add to lead when purpose disabled', function (): void {
    config([
        'app.env' => 'production',
        'ulip.production_enabled' => true,
        'ulip.mca_crm_purpose_enabled' => false,
    ]);

    $admin = ulipSuperAdmin();

    $this->actingAs($admin)
        ->post(route('admin.ulip.mca.add-to-lead'), [
            'confirm' => true,
            'cin' => 'U01100AP2018PTC107442',
            'company_name' => 'Example Co',
        ])
        ->assertSessionHasErrors('cin');
});

test('lead service rejects duplicate cin on create', function (): void {
    $admin = ulipSuperAdmin();

    Lead::query()->create([
        'id' => (string) Str::uuid(),
        'contact_name' => 'Existing',
        'company_name' => 'Existing Co',
        'cin' => 'U01100AP2018PTC107442',
        'source' => 'other',
        'interested_product' => 'broker',
        'interested_products' => ['broker'],
        'status' => 'new',
        'created_by_user_id' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.crm.leads.store'), [
            'contact_name' => 'New Lead',
            'source' => 'website',
            'cin' => 'U01100AP2018PTC107442',
        ])
        ->assertSessionHasErrors('cin');
});

test('catalogue enable toggle works for implemented apis', function (): void {
    $admin = ulipSuperAdmin();
    $api = UlipApi::query()->where('code', 'MCA_03')->firstOrFail();
    $api->update(['is_enabled' => true]);

    $this->actingAs($admin)
        ->post(route('admin.ulip.catalogue.update', $api), [
            '_method' => 'patch',
            'is_enabled' => false,
        ])
        ->assertRedirect(route('admin.ulip.catalogue'));

    expect($api->fresh()->is_enabled)->toBeFalse();
});
