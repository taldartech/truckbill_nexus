<?php

declare(strict_types=1);

namespace Tests\Feature\OwnFleet;

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\OwnerCatalogueService;
use App\Models\OwnerCatalogueItem;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExpenseCategoryProtectionTest extends TestCase
{

    public function test_new_company_onboarding_seeds_default_expense_categories_including_rto(): void
    {
        $owner = User::factory()->create();
        $company = app(CompanyWorkspaceService::class)->createCompany(
            owner: $owner,
            name: 'Test Fleet Co',
            initialBranchName: 'HQ',
        );

        $names = OwnerCatalogueItem::query()
            ->where('owner_user_id', $owner->id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->orderBy('sort_order')
            ->pluck('name')
            ->all();

        $this->assertEquals([
            'Fuel',
            'Toll / FASTag',
            'Driver Allowance',
            'Loading / Unloading',
            'Repairs & Maintenance',
            'RTO',
            'Other',
        ], $names);
        $this->assertNotNull($company->id);
    }

    public function test_fuel_category_cannot_be_deleted_or_renamed_but_can_be_toggled_active(): void
    {
        $owner = User::factory()->create();
        $company = app(CompanyWorkspaceService::class)->createCompany(
            owner: $owner,
            name: 'Fuel Guard Co',
            initialBranchName: 'HQ',
        );

        $fuel = OwnerCatalogueItem::query()
            ->where('owner_user_id', $owner->id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('name', 'Fuel')
            ->firstOrFail();

        $service = app(OwnerCatalogueService::class);

        try {
            $service->softDelete($owner, $fuel, $company, 'Attempt delete Fuel');
            $this->fail('Expected ValidationException when deleting Fuel category.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('catalogue', $e->errors());
        }

        try {
            $service->update($owner, $fuel, $company, ['name' => 'Diesel'], 'Attempt rename Fuel');
            $this->fail('Expected ValidationException when renaming Fuel category.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }

        $updated = $service->update($owner, $fuel, $company, ['is_active' => false], 'Deactivate Fuel');
        $this->assertFalse($updated->is_active);
    }

    public function test_deleted_expense_category_is_restored_case_insensitively(): void
    {
        $owner = User::factory()->create();
        $company = app(CompanyWorkspaceService::class)->createCompany(
            owner: $owner,
            name: 'Restore Co',
            initialBranchName: 'HQ',
        );

        $rto = OwnerCatalogueItem::query()
            ->where('owner_user_id', $owner->id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('name', 'RTO')
            ->firstOrFail();

        $service = app(OwnerCatalogueService::class);
        $service->softDelete($owner, $rto, $company, 'Remove RTO');
        $this->assertSoftDeleted('owner_catalogue_items', ['id' => $rto->id]);

        $restored = $service->create(
            actor: $owner,
            company: $company,
            type: OwnerCatalogueType::ExpenseCategory,
            attributes: ['name' => 'rto'],
            remark: 'Re-add rto',
        );

        $this->assertSame($rto->id, $restored->id);
        $this->assertSame('rto', $restored->name);
        $this->assertNull($restored->deleted_at);
        $this->assertTrue($restored->is_active);
    }

    public function test_expense_category_actions_cannot_access_another_companys_category(): void
    {
        $ownerA = User::factory()->create();
        $companyA = app(CompanyWorkspaceService::class)->createCompany(
            owner: $ownerA,
            name: 'Company A',
            initialBranchName: 'HQ',
        );

        $ownerB = User::factory()->create();
        $companyB = app(CompanyWorkspaceService::class)->createCompany(
            owner: $ownerB,
            name: 'Company B',
            initialBranchName: 'HQ',
        );

        $categoryA = OwnerCatalogueItem::query()
            ->where('owner_user_id', $ownerA->id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('name', 'RTO')
            ->firstOrFail();

        $service = app(OwnerCatalogueService::class);

        $this->expectException(\App\Domains\Master\Exceptions\MasterDomainException::class);
        $service->softDelete($ownerB, $categoryA, $companyB, 'Cross-company delete attempt');
    }
}
