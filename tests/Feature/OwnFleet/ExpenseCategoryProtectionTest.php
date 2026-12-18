<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Catalogue\DefaultExpenseCategoryCatalogue;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\Enums\ProtectedExpenseCategory;
use App\Domains\Master\Catalogue\OwnerCatalogueService;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Models\AccountingPostingLink;
use App\Models\CustomerWebSession;
use App\Models\OwnerCatalogueItem;
use App\Models\TripExpense;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return Collection<int, OwnerCatalogueItem>
 */
function ownerExpenseCategories(int $ownerUserId)
{
    return OwnerCatalogueItem::withTrashed()
        ->where('owner_user_id', $ownerUserId)
        ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
        ->orderBy('sort_order')
        ->orderBy('name')
        ->get();
}

test('the first company receives owner-scoped default expense categories', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Fleet Alpha', 'HQ');

    $categories = ownerExpenseCategories($owner->id);

    expect($categories)->toHaveCount(7)
        ->and($categories->pluck('name')->all())->toBe([
            'Fuel',
            'Toll / FASTag',
            'Driver Allowance',
            'Loading / Unloading',
            'Repairs & Maintenance',
            'RTO',
            'Other',
        ])
        ->and($categories->every(fn (OwnerCatalogueItem $item): bool => (int) $item->owner_user_id === (int) $company->owner_user_id))->toBeTrue()
        ->and($categories->firstWhere('name', 'Fuel')?->system_key)->toBe(ProtectedExpenseCategory::Fuel->value)
        ->and($categories->firstWhere('name', 'RTO')?->system_key)->toBe(ProtectedExpenseCategory::Rto->value)
        ->and($categories->firstWhere('name', 'Toll / FASTag')?->system_key)->toBeNull();
});

test('another company for the same owner reuses categories and an employee does not receive a copy', function () {
    $owner = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $first = $workspace->createCompany($owner, 'Fleet Alpha', 'HQ');
    $ids = ownerExpenseCategories($owner->id)->pluck('id')->all();

    $employee = User::factory()->customer()->create();
    $workspace->addMembership($first, $employee, 'Employ the dispatcher');
    $second = $workspace->createCompany($owner, 'Fleet Beta', 'Depot');
    app(DefaultExpenseCategoryCatalogue::class)->ensureForCompany($second);

    expect(ownerExpenseCategories($owner->id)->pluck('id')->all())->toBe($ids)
        ->and(ownerExpenseCategories($employee->id))->toHaveCount(0)
        ->and((int) $second->owner_user_id)->toBe($owner->id);
});

test('an existing active category is reused and a deleted category is not restored', function () {
    $owner = User::factory()->customer()->create();
    $existingFuel = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'fuel',
        'is_active' => false,
        'sort_order' => 4,
    ]);

    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Reuse Co', 'HQ');
    $catalogue = app(DefaultExpenseCategoryCatalogue::class);
    $catalogue->ensureForCompany($company);

    $fuels = OwnerCatalogueItem::withTrashed()
        ->where('owner_user_id', $owner->id)
        ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
        ->whereRaw('LOWER(name) = ?', ['fuel'])
        ->get();

    expect($fuels)->toHaveCount(1)
        ->and($fuels->first()?->id)->toBe($existingFuel->id)
        ->and($fuels->first()?->is_active)->toBeFalse()
        ->and($fuels->first()?->system_key)->toBe(ProtectedExpenseCategory::Fuel->value)
        ->and($fuels->first()?->name)->toBe('fuel')
        ->and(ownerExpenseCategories($owner->id))->toHaveCount(7);

    $toll = ownerExpenseCategories($owner->id)->firstWhere('name', 'Toll / FASTag');
    expect($toll)->not->toBeNull();
    app(OwnerCatalogueService::class)->softDelete($owner, $toll, $company, 'Remove toll');
    $catalogue->ensureForCompany($company->fresh());
    app(CompanyWorkspaceService::class)->createCompany($owner, 'Reuse Co Two', 'Yard');

    $tolls = OwnerCatalogueItem::withTrashed()
        ->where('owner_user_id', $owner->id)
        ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
        ->where('name', 'Toll / FASTag')
        ->get();

    expect($tolls)->toHaveCount(1)
        ->and($tolls->first()?->trashed())->toBeTrue()
        ->and(ownerExpenseCategories($owner->id))->toHaveCount(7);
});

test('overlapping default initialisation cannot duplicate categories and the active name stays unique', function () {
    $owner = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $catalogue = app(DefaultExpenseCategoryCatalogue::class);
    $company = $workspace->createCompany($owner, 'Locked Fleet', 'HQ');

    DB::transaction(function () use ($catalogue, $company): void {
        $catalogue->ensureForCompany($company);
        $catalogue->ensureForCompany($company->fresh());
    });

    expect(ownerExpenseCategories($owner->id))->toHaveCount(7);

    $rejected = false;
    try {
        DB::transaction(function () use ($owner): void {
            OwnerCatalogueItem::query()->create([
                'owner_user_id' => $owner->id,
                'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
                'name' => 'Fuel',
                'is_active' => true,
                'sort_order' => 0,
            ]);
        });
    } catch (UniqueConstraintViolationException) {
        $rejected = true;
    }

    expect($rejected)->toBeTrue()
        ->and(ownerExpenseCategories($owner->id))->toHaveCount(7);
});

test('fuel and rto cannot be renamed or deleted and can be deactivated and reactivated', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Protected Fleet', 'HQ');
    $service = app(OwnerCatalogueService::class);

    foreach (['Fuel' => 'Diesel', 'RTO' => 'Permit'] as $current => $renamed) {
        $category = ownerExpenseCategories($owner->id)->firstWhere('name', $current);
        expect($category)->not->toBeNull();

        expect(fn () => $service->update($owner, $category, $company, ['name' => $renamed], 'Rename protected category'))
            ->toThrow(ValidationException::class);
        expect(fn () => $service->softDelete($owner, $category, $company, 'Delete protected category'))
            ->toThrow(ValidationException::class);

        $deactivated = $service->update($owner, $category->fresh(), $company, ['is_active' => false], 'Deactivate protected category');
        expect($deactivated->is_active)->toBeFalse()
            ->and($deactivated->name)->toBe($current)
            ->and($deactivated->system_key)->not->toBeNull();

        $reactivated = $service->update($owner, $deactivated, $company, ['is_active' => true], 'Reactivate protected category');
        expect($reactivated->is_active)->toBeTrue()
            ->and($reactivated->id)->toBe($category->id)
            ->and(OwnerCatalogueItem::withTrashed()->find($category->id)?->trashed())->toBeFalse();
    }
});

test('another expense category can be edited and deleted and recreation keeps a new identity', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Editable Fleet', 'HQ');
    $service = app(OwnerCatalogueService::class);

    $parking = $service->create($owner, $company, OwnerCatalogueType::ExpenseCategory, ['name' => 'Parking']);
    $renamed = $service->update($owner, $parking, $company, ['name' => 'Parking Yard'], 'Rename parking');
    expect($renamed->id)->toBe($parking->id)
        ->and($renamed->name)->toBe('Parking Yard')
        ->and($renamed->system_key)->toBeNull();

    $service->softDelete($owner, $renamed, $company, 'Remove parking');
    expect(OwnerCatalogueItem::withTrashed()->find($parking->id)?->trashed())->toBeTrue();

    $recreated = $service->create($owner, $company, OwnerCatalogueType::ExpenseCategory, ['name' => 'parking yard']);
    expect($recreated->id)->not->toBe($parking->id)
        ->and($recreated->trashed())->toBeFalse()
        ->and(OwnerCatalogueItem::withTrashed()->find($parking->id)?->trashed())->toBeTrue();
});

test('recreating a deleted fuel category does not restore or retarget the historical row', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Historical Fleet', 'HQ');
    $fuel = ownerExpenseCategories($owner->id)->firstWhere('system_key', ProtectedExpenseCategory::Fuel->value);
    expect($fuel)->not->toBeNull();
    $fuel->delete();

    app(DefaultExpenseCategoryCatalogue::class)->ensureForCompany($company->fresh());
    expect(OwnerCatalogueItem::withTrashed()->find($fuel->id)?->trashed())->toBeTrue()
        ->and(OwnerCatalogueItem::query()->where('owner_user_id', $owner->id)->where('system_key', ProtectedExpenseCategory::Fuel->value)->exists())->toBeFalse();

    $replacement = app(OwnerCatalogueService::class)->create(
        $owner,
        $company,
        OwnerCatalogueType::ExpenseCategory,
        ['name' => 'Fuel'],
        'Recreate fuel',
    );

    expect($replacement->id)->not->toBe($fuel->id)
        ->and($replacement->system_key)->toBe(ProtectedExpenseCategory::Fuel->value)
        ->and(OwnerCatalogueItem::withTrashed()->find($fuel->id)?->trashed())->toBeTrue();
});

test('catalogue actions cannot cross owners', function () {
    $ownerA = User::factory()->customer()->create();
    $companyA = app(CompanyWorkspaceService::class)->createCompany($ownerA, 'Company A', 'HQ');
    $ownerB = User::factory()->customer()->create();
    $companyB = app(CompanyWorkspaceService::class)->createCompany($ownerB, 'Company B', 'HQ');
    $categoryA = ownerExpenseCategories($ownerA->id)->firstWhere('name', 'RTO');

    expect(fn () => app(OwnerCatalogueService::class)->softDelete($ownerB, $categoryA, $companyB, 'Cross-owner delete'))
        ->toThrow(MasterDomainException::class);
    expect(OwnerCatalogueItem::query()->find($categoryA->id)?->owner_user_id)->toBe($ownerA->id)
        ->and($companyA->owner_user_id)->toBe($ownerA->id);
});

test('http rename and delete of fuel are rejected', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Http Fleet', 'HQ');
    $branch = $company->branches()->firstOrFail();
    $fuel = ownerExpenseCategories($owner->id)->firstWhere('name', 'Fuel');

    $act = function () use ($owner, $company, $branch): void {
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->flushSession();
        CustomerWebSession::query()->where('user_id', $owner->id)->delete();
        $this->actingAs($owner);
        session()->forget(WebSessionService::SESSION_VERSION_KEY);
        seedBranchSession($company, $branch);
    };

    $act();
    $this->from(route('branch.expense-categories.index'))
        ->patch(route('branch.catalogues.update', $fuel), [
            'name' => 'Diesel',
            'remark' => 'Rename fuel',
        ])
        ->assertSessionHasErrors('name');

    $act();
    $this->from(route('branch.expense-categories.index'))
        ->delete(route('branch.catalogues.destroy', $fuel), [
            'remark' => 'Delete fuel',
        ])
        ->assertSessionHasErrors('catalogue');

    expect($fuel->fresh()?->name)->toBe('Fuel')
        ->and($fuel->fresh()?->trashed())->toBeFalse();
});

test('trip expenses treat fuel as diesel, keep rto and toll distinct, and leave history readable', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $expenses = app(TripExpenseService::class);
    $catalogues = app(OwnerCatalogueService::class);
    $fuel = tripOwnerExpenseCategory($ctx, 'Fuel');
    $rto = tripOwnerExpenseCategory($ctx, 'RTO');
    $toll = tripOwnerExpenseCategory($ctx, 'Toll / FASTag');

    $fuelPlain = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuel->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => false,
        'amount' => '250',
    ]);
    $diesel = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $fuel->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '10',
        'diesel_rate_per_litre' => '100',
        'diesel_odometer' => '1000',
    ]);
    $rtoExpense = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $rto->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '150',
    ]);
    $tollExpense = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '80',
    ]);

    expect($fuelPlain->is_diesel)->toBeFalse()
        ->and($fuelPlain->amount)->toBe('250.00')
        ->and($diesel->is_diesel)->toBeTrue()
        ->and($diesel->amount)->toBe('1000.00')
        ->and($rtoExpense->is_diesel)->toBeFalse()
        ->and($tollExpense->is_diesel)->toBeFalse();

    $summary = $expenses->profitSummary($trip->fresh(['lorryReceipt']));
    expect($summary['diesel_cost'])->toBe('1000.00')
        ->and($summary['other_expenses'])->toBe('480.00');

    expect(fn () => $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $rto->id,
        'expense_date' => tripCompanyToday($ctx),
        'is_diesel' => true,
        'diesel_litres' => '5',
        'diesel_rate_per_litre' => '90',
        'diesel_odometer' => '1100',
    ]))->toThrow(ValidationException::class);

    $catalogues->update($ctx['owner'], $toll, $ctx['company'], ['is_active' => false], 'Deactivate toll');
    expect(fn () => $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '25',
    ]))->toThrow(ValidationException::class);

    expect($tollExpense->fresh()?->category?->name)->toBe('Toll / FASTag')
        ->and($tollExpense->expense_category_id)->toBe($toll->id);

    $parking = $catalogues->create($ctx['owner'], $ctx['company'], OwnerCatalogueType::ExpenseCategory, ['name' => 'Parking']);
    $parkingExpense = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $parking->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '40',
    ]);
    $catalogues->softDelete($ctx['owner'], $parking, $ctx['company'], 'Remove parking');
    $replacement = $catalogues->create($ctx['owner'], $ctx['company'], OwnerCatalogueType::ExpenseCategory, ['name' => 'Parking']);

    $expenseCount = TripExpense::query()->count();
    $postingCount = AccountingPostingLink::query()->count();
    app(DefaultExpenseCategoryCatalogue::class)->ensureForCompany($ctx['company']);

    expect($replacement->id)->not->toBe($parking->id)
        ->and($parkingExpense->fresh()?->expense_category_id)->toBe($parking->id)
        ->and($parkingExpense->fresh()?->category?->name)->toBe('Parking')
        ->and($parkingExpense->fresh()?->category?->trashed())->toBeTrue()
        ->and(TripExpense::query()->count())->toBe($expenseCount)
        ->and(AccountingPostingLink::query()->count())->toBe($postingCount)
        ->and(ownerExpenseCategories($ctx['owner']->id)->whereNull('deleted_at')->count())->toBe(8);
});
