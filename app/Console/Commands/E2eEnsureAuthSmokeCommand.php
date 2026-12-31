<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\LeadService;
use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\InternalSystemRoles;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionItem;
use App\Models\Crm\Lead;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportSetting;
use App\Models\Support\SupportSlaRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Deterministic non-production auth personas for Playwright login smoke and Support journeys.
 * Uses dedicated e2e@truckbill.test identities so contaminated local Super Admin rows do not block smoke.
 */
#[Signature('e2e:ensure-auth-smoke {--password=e2e-password-123 : Shared password for e2e auth personas}')]
#[Description('Ensure isolated Super Admin / Owner / Branch personas for auth and support E2E (non-production only)')]
class E2eEnsureAuthSmokeCommand extends Command
{
    public const SUPER_ADMIN_EMAIL = 'e2e.superadmin@truckbill.test';

    public const OWNER_EMAIL = 'e2e.support.owner@truckbill.test';

    public const BRANCH_EMAIL = 'e2e.support.branch@truckbill.test';

    public const EXPIRED_OWNER_EMAIL = 'e2e.support.expired@truckbill.test';

    public const OWNER_B_EMAIL = 'e2e.support.owner-b@truckbill.test';

    public const FIXTURE_RELATIVE = 'storage/app/e2e/auth-smoke.json';

    public function handle(
        CompanyWorkspaceService $workspace,
        RoleAssignmentService $roles,
        LeadService $leads,
    ): int {
        if (app()->isProduction()) {
            $this->error('Refused: e2e:ensure-auth-smoke must not run in production.');

            return self::FAILURE;
        }

        (new RbacSeeder)->run();
        (new SubscriptionCatalogueSeeder)->run();
        (new SupportCategorySeeder)->run();
        $this->ensureE2eSlaRule();
        $this->resetSupportSlaToggle();

        $password = (string) ($this->option('password') ?: 'e2e-password-123');
        $category = SupportCategory::query()->where('slug', 'billing-subscription')->firstOrFail();

        $superAdmin = $this->upsertInternalSuperAdmin($password);
        $owner = $this->upsertCustomer(self::OWNER_EMAIL, 'E2E Support Owner', $password);
        $company = Company::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', 'E2E Support Co')
            ->first()
            ?? $workspace->createCompany($owner, 'E2E Support Co');
        $branch = $company->branches()->firstOrFail();
        $this->ensureActivePaidSubscription($company);
        $this->grantCustomerAdminOnHeadBranch($workspace, $roles, $superAdmin, $company, $branch, $owner);

        $branchUser = $this->upsertCustomer(self::BRANCH_EMAIL, 'E2E Support Branch', $password);
        $membership = CompanyMembership::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'user_id' => $branchUser->id,
            ],
            [
                'status' => 'active',
                'joined_at' => now(),
            ],
        );
        $assignment = $membership->branchAssignments()->where('branch_id', $branch->id)->first()
            ?? $workspace->assignBranch($membership, $branch, 'E2E support branch assignment');

        $role = Role::query()
            ->where('slug', 'customer.admin')
            ->where('domain', PermissionDomain::Customer->value)
            ->firstOrFail();
        try {
            $roles->assignCustomerBranchRole(
                $superAdmin,
                $membership,
                $branch,
                $assignment,
                $role,
                'E2E support branch role',
            );
        } catch (\Throwable) {
            // Idempotent: active branch role may already exist from a prior ensure run.
        }

        $expiredOwner = $this->upsertCustomer(self::EXPIRED_OWNER_EMAIL, 'E2E Expired Support Owner', $password);
        $expiredCompany = Company::query()
            ->where('owner_user_id', $expiredOwner->id)
            ->where('name', 'E2E Support Expired Co')
            ->first()
            ?? $workspace->createCompany($expiredOwner, 'E2E Support Expired Co');
        $expiredBranch = $expiredCompany->branches()->firstOrFail();
        $this->ensureActivePaidSubscription($expiredCompany);
        $this->markSubscriptionExpired($expiredCompany);
        $this->grantCustomerAdminOnHeadBranch($workspace, $roles, $superAdmin, $expiredCompany, $expiredBranch, $expiredOwner);

        $ownerB = $this->upsertCustomer(self::OWNER_B_EMAIL, 'E2E Support Owner B', $password);
        $companyB = Company::query()
            ->where('owner_user_id', $ownerB->id)
            ->where('name', 'E2E Support Co B')
            ->first()
            ?? $workspace->createCompany($ownerB, 'E2E Support Co B');
        $branchB = $companyB->branches()->firstOrFail();
        $this->ensureActivePaidSubscription($companyB);
        $this->grantCustomerAdminOnHeadBranch($workspace, $roles, $superAdmin, $companyB, $branchB, $ownerB);

        $crmLeadWithCompany = $this->ensureCrmLeadLinkedToCompany($leads, $superAdmin, $company, $owner);
        $crmLeadWithoutCompany = $this->ensureCrmLeadWithoutCompany($leads, $superAdmin);

        $slaRule = SupportSlaRule::query()
            ->where('name', 'E2E Playwright Normal SLA')
            ->firstOrFail();

        $payload = [
            'super_admin_email' => self::SUPER_ADMIN_EMAIL,
            'owner_email' => self::OWNER_EMAIL,
            'branch_email' => self::BRANCH_EMAIL,
            'expired_owner_email' => self::EXPIRED_OWNER_EMAIL,
            'owner_b_email' => self::OWNER_B_EMAIL,
            'password' => $password,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'company_name' => $company->name,
            'expired_company_id' => $expiredCompany->id,
            'expired_branch_id' => $expiredBranch->id,
            'expired_company_name' => $expiredCompany->name,
            'company_b_id' => $companyB->id,
            'branch_b_id' => $branchB->id,
            'company_b_name' => $companyB->name,
            'category_id' => $category->id,
            'crm_lead_with_company_id' => $crmLeadWithCompany->id,
            'crm_lead_without_company_id' => $crmLeadWithoutCompany->id,
            'sla_rule_id' => $slaRule->id,
            'database' => (string) config('database.connections.'.config('database.default').'.database'),
            'connection' => (string) config('database.default'),
        ];

        $absolute = base_path(self::FIXTURE_RELATIVE);
        File::ensureDirectoryExists(dirname($absolute));
        File::put($absolute, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->info('Auth smoke fixtures ready at '.self::FIXTURE_RELATIVE);

        return self::SUCCESS;
    }

    private function ensureE2eSlaRule(): void
    {
        SupportSlaRule::query()->updateOrCreate(
            ['name' => 'E2E Playwright Normal SLA'],
            [
                'priority' => SupportTicketPriority::Normal->value,
                'first_response_minutes' => 5,
                'resolution_minutes' => 120,
                'is_active' => true,
            ],
        );
    }

    private function resetSupportSlaToggle(): void
    {
        $settings = SupportSetting::query()->first();
        if ($settings === null) {
            return;
        }

        $settings->forceFill([
            'sla_enabled' => false,
            'default_sla_rule_id' => null,
        ])->save();
    }

    private function ensureCrmLeadLinkedToCompany(
        LeadService $leads,
        User $superAdmin,
        Company $company,
        User $owner,
    ): Lead {
        $email = 'e2e.crm.linked@truckbill.test';

        $lead = Lead::query()->where('email', $email)->first();
        if ($lead === null) {
            $lead = $leads->create($superAdmin, [
                'contact_name' => 'E2E CRM Linked Lead',
                'email' => $email,
                'source' => LeadSource::Referral->value,
                'interested_product' => InterestedProduct::Broker->value,
                'interested_products' => [InterestedProduct::Broker->value],
            ]);
        }

        $lead->forceFill([
            'converted_company_id' => $company->id,
            'converted_user_id' => $owner->id,
            'status' => LeadStatus::Converted,
        ])->save();

        return $lead->refresh();
    }

    private function ensureCrmLeadWithoutCompany(LeadService $leads, User $superAdmin): Lead
    {
        $email = 'e2e.crm.noco@truckbill.test';

        $lead = Lead::query()->where('email', $email)->first();
        if ($lead !== null) {
            return $lead;
        }

        return $leads->create($superAdmin, [
            'contact_name' => 'E2E CRM Lead No Company',
            'email' => $email,
            'source' => LeadSource::Website->value,
            'interested_product' => InterestedProduct::Broker->value,
            'interested_products' => [InterestedProduct::Broker->value],
        ]);
    }

    private function grantCustomerAdminOnHeadBranch(
        CompanyWorkspaceService $workspace,
        RoleAssignmentService $roles,
        User $superAdmin,
        Company $company,
        Branch $branch,
        User $owner,
    ): void {
        $membership = CompanyMembership::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'user_id' => $owner->id,
            ],
            [
                'status' => 'active',
                'joined_at' => now(),
            ],
        );
        $assignment = $membership->branchAssignments()->where('branch_id', $branch->id)->first()
            ?? $workspace->assignBranch($membership, $branch, 'E2E owner head branch');

        $role = Role::query()
            ->where('slug', 'customer.admin')
            ->where('domain', PermissionDomain::Customer->value)
            ->firstOrFail();

        try {
            $roles->assignCustomerBranchRole(
                $superAdmin,
                $membership,
                $branch,
                $assignment,
                $role,
                'E2E owner head branch role',
            );
        } catch (\Throwable) {
            // Idempotent.
        }
    }

    private function ensureActivePaidSubscription(Company $company): void
    {
        $active = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->whereDate('paid_through_date', '>=', now()->toDateString())
            ->first();

        if ($active !== null) {
            $this->ensureFixtureModuleEntitlement($company, $active);
            $this->ensureFixtureBranchCapacity($company, $active);

            return;
        }

        $catalogue = app(EffectiveCatalogueResolver::class)->resolveLive();
        if ($catalogue === null) {
            throw new RuntimeException('Subscription catalogue missing for E2E support fixtures.');
        }

        $paidThrough = CarbonImmutable::now()->addYear()->toDateString();

        $subscription = CompanySubscription::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'catalogue_version_id' => $catalogue->id,
            'status' => 'active',
            'common_renewal_date' => $paidThrough,
            'tenure' => 'yearly',
            'renewal_eligible' => true,
            'core_module_count' => 1,
            'list_annual_total' => '0.00',
            'discounted_annual_total' => '0.00',
            'pricing_breakdown' => ['e2e_support_fixture' => true],
            'activated_at' => now(),
            'paid_through_date' => $paidThrough,
            'grace_ends_on' => CarbonImmutable::parse($paidThrough)->addDays(7)->toDateString(),
        ]);

        $this->ensureFixtureModuleEntitlement($company, $subscription);
        $this->ensureFixtureBranchCapacity($company, $subscription);
    }

    private function markSubscriptionExpired(Company $company): void
    {
        $subscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->orderByDesc('created_at')
            ->first();

        if ($subscription === null) {
            throw new RuntimeException('Expected active subscription before marking expired for company '.$company->id);
        }

        $expiredOn = CarbonImmutable::now()->subDays(30)->toDateString();

        $subscription->forceFill([
            'paid_through_date' => $expiredOn,
            'common_renewal_date' => $expiredOn,
            'grace_ends_on' => CarbonImmutable::now()->subDays(10)->toDateString(),
        ])->save();

        CompanyCapabilityResolver::invalidate($company);
    }

    private function ensureFixtureModuleEntitlement(Company $company, CompanySubscription $subscription): void
    {
        $breakdown = (array) $subscription->pricing_breakdown;
        if (($breakdown['e2e_support_fixture'] ?? false) !== true && ($breakdown['e2e_fixture'] ?? false) !== true) {
            return;
        }

        $plan = SubscriptionPlan::query()
            ->where('catalogue_version_id', $subscription->catalogue_version_id)
            ->where('module', SubscriptionModule::Broker->value)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        if ($plan === null) {
            throw new RuntimeException('Broker plan missing for E2E support subscription fixture.');
        }

        CompanySubscriptionItem::query()->firstOrCreate(
            [
                'company_subscription_id' => $subscription->id,
                'item_type' => 'plan',
                'plan_id' => $plan->id,
            ],
            [
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'module' => $plan->module,
                'code' => $plan->code,
                'name' => $plan->name,
                'annual_price_snapshot' => $plan->annual_price,
                'capacity_units_snapshot' => $plan->capacity_units,
                'quantity' => 1,
            ],
        );

        CompanyCapabilityResolver::invalidate($company);
    }

    private function ensureFixtureBranchCapacity(Company $company, CompanySubscription $subscription): void
    {
        $breakdown = (array) $subscription->pricing_breakdown;
        if (($breakdown['e2e_support_fixture'] ?? false) !== true && ($breakdown['e2e_fixture'] ?? false) !== true) {
            return;
        }

        $included = (int) config('subscription.capacity.included_branches', 2);
        $activeBranches = $company->branches()->whereNull('deactivated_at')->count();
        $needed = max($included, $activeBranches + 1);

        CompanySubscriptionItem::query()->firstOrCreate(
            [
                'company_subscription_id' => $subscription->id,
                'item_type' => 'branch_capacity',
                'code' => 'branch_capacity',
            ],
            [
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'module' => null,
                'name' => 'Branch capacity (E2E support)',
                'annual_price_snapshot' => '0.00',
                'capacity_units_snapshot' => $needed,
                'quantity' => 1,
            ],
        );
    }

    private function upsertInternalSuperAdmin(string $password): User
    {
        $user = User::query()->where('email', self::SUPER_ADMIN_EMAIL)->first();
        if ($user === null) {
            $user = new User;
            $user->forceFill([
                'name' => 'E2E Super Admin',
                'email' => self::SUPER_ADMIN_EMAIL,
                'identity_type' => IdentityType::Internal,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ])->save();

            InternalSystemRoles::assignSuperAdmin($user);

            return $user->refresh();
        }

        $user->forceFill([
            'name' => 'E2E Super Admin',
            'identity_type' => IdentityType::Internal,
            'password' => Hash::make($password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        InternalSystemRoles::assignSuperAdmin($user);

        return $user->refresh();
    }

    private function upsertCustomer(string $email, string $name, string $password): User
    {
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $user = User::factory()->customer()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            return $user;
        }

        $user->forceFill([
            'name' => $name,
            'identity_type' => IdentityType::Customer,
            'password' => Hash::make($password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        return $user->refresh();
    }
}
