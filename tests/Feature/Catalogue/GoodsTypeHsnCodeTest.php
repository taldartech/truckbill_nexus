<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerWebSession;
use App\Models\OwnerCatalogueItem;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array{owner: User, company: Company, branch: Branch}
 */
function goodsTypeHsnWorkspace(): array
{
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Goods HSN Co');
    $branch = $company->branches()->firstOrFail();

    return [
        'owner' => $owner,
        'company' => $company,
        'branch' => $branch,
    ];
}

function goodsTypeHsnActAs(User $owner, Company $company, Branch $branch): void
{
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $owner->id)->delete();
    test()->actingAs($owner);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($company, $branch);
}

it('stores an optional goods type hsn code and preserves leading zeros', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = goodsTypeHsnWorkspace();
    goodsTypeHsnActAs($owner, $company, $branch);

    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'Cement',
        'hsn_code' => '02523',
        'remark' => 'Create cement',
    ])->assertCreated()
        ->assertJsonPath('data.hsn_code', '02523');

    $item = OwnerCatalogueItem::query()->where('name', 'Cement')->firstOrFail();
    expect($item->hsn_code)->toBe('02523');
});

it('creates a goods type without an hsn code', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = goodsTypeHsnWorkspace();
    goodsTypeHsnActAs($owner, $company, $branch);

    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'General Cargo',
        'remark' => 'Create cargo',
    ])->assertCreated()
        ->assertJsonPath('data.hsn_code', null);

    expect(OwnerCatalogueItem::query()->where('name', 'General Cargo')->value('hsn_code'))->toBeNull();
});

it('allows two goods types to share the same hsn code', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = goodsTypeHsnWorkspace();
    goodsTypeHsnActAs($owner, $company, $branch);

    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'Cement OPC',
        'hsn_code' => '2523',
        'remark' => 'Create opc',
    ])->assertCreated();

    goodsTypeHsnActAs($owner, $company, $branch);
    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'Cement PPC',
        'hsn_code' => '2523',
        'remark' => 'Create ppc',
    ])->assertCreated();

    expect(OwnerCatalogueItem::query()->where('hsn_code', '2523')->count())->toBe(2);
});

it('rejects a goods type hsn code that is not 2 to 16 digits', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = goodsTypeHsnWorkspace();
    goodsTypeHsnActAs($owner, $company, $branch);

    $this->postJson(route('branch.goods-types.store'), [
        'name' => 'Invalid HSN Goods',
        'hsn_code' => '25A3',
        'remark' => 'Create invalid',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['hsn_code']);
});

it('lists and updates the goods type hsn code', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = goodsTypeHsnWorkspace();
    goodsTypeHsnActAs($owner, $company, $branch);

    $item = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::GoodsType->value,
        'name' => 'Tiles',
        'hsn_code' => '6907',
        'is_active' => true,
    ]);

    $this->get(route('branch.goods-types.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/masters/catalogue-type/index')
            ->where('catalogue.uses_hsn', true)
            ->where('items.data.0.hsn_code', '6907'));

    goodsTypeHsnActAs($owner, $company, $branch);
    $this->from(route('branch.goods-types.index'))
        ->patch(route('branch.catalogues.update', $item), [
            'name' => 'Tiles',
            'hsn_code' => '690721',
            'remark' => 'Correct HSN',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($item->fresh()?->hsn_code)->toBe('690721');
});

it('prohibits an hsn code on a package type', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = goodsTypeHsnWorkspace();
    tripGrantMany('customer.admin', [
        PermissionCodes::MASTERS_CREATE,
        PermissionCodes::MASTERS_EDIT,
        PermissionCodes::MASTERS_VIEW,
    ]);
    goodsTypeHsnActAs($owner, $company, $branch);

    $this->postJson(route('branch.package-types.store'), [
        'name' => 'Bag',
        'hsn_code' => '2523',
        'remark' => 'Create bag',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['hsn_code']);
});
