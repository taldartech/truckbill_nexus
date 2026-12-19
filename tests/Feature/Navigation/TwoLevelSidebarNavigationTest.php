<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    TenantContextHolder::clear();
    $this->seed(RbacSeeder::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('sidebar navigation source enforces maximum two levels with zero third-level constructs', function (): void {
    $navFiles = collect([
        resource_path('js/navigation/types.ts'),
        resource_path('js/navigation/index.ts'),
        resource_path('js/navigation/active.ts'),
        resource_path('js/navigation/use-nav-expansion.ts'),
        resource_path('js/navigation/nav-styles.ts'),
        resource_path('js/navigation/branch-nav.ts'),
        resource_path('js/navigation/owner-nav.ts'),
        resource_path('js/navigation/admin-nav.ts'),
        resource_path('js/components/nav-main.tsx'),
    ]);

    foreach ($navFiles as $path) {
        $contents = File::get($path);
        expect($contents)
            ->not->toContain('NavSubcategory')
            ->not->toContain('isSubExpanded')
            ->not->toContain('setSubExpanded')
            ->not->toContain('subcategoryContainsActive')
            ->not->toContain('nestedTrigger')
            ->not->toContain('nestedList')
            ->not->toContain('nestedLink')
            ->not->toContain('depth="nested"')
            ->not->toContain("'nested'");
    }

    $branchNav = File::get(resource_path('js/navigation/branch-nav.ts'));
    expect($branchNav)
        ->not->toContain('children:')
        ->not->toContain('Trip Register')
        ->not->toContain("item('Trip")
        ->toContain("'/lorry-receipts'")
        ->toContain("'/quick-bilty-search'")
        ->and(substr_count($branchNav, "'Quick Bilty Search'"))->toBe(1);

    $ownerNav = File::get(resource_path('js/navigation/owner-nav.ts'));
    expect($ownerNav)->not->toContain('children:');

    $adminNav = File::get(resource_path('js/navigation/admin-nav.ts'));
    expect($adminNav)->not->toContain('children:');
});

test('all static routes referenced in branch, owner, and admin sidebars exist', function (): void {
    $routePatterns = collect(Route::getRoutes()->getRoutesByMethod()['GET'] ?? [])
        ->map(fn ($route): string => '/'.ltrim($route->uri(), '/'))
        ->values();

    expect($routePatterns)->toContain('/operations')
        ->toContain('/enquiries')
        ->toContain('/lorry-receipts')
        ->toContain('/broker/lorry-hires')
        ->toContain('/broker/vouchers')
        ->toContain('/broker/reports')
        ->toContain('/partload/bilties')
        ->toContain('/partload/challans')
        ->toContain('/partload/main-challans')
        ->toContain('/partload/inwards')
        ->toContain('/partload/delivery-receipts')
        ->toContain('/invoices')
        ->toContain('/payments')
        ->toContain('/vehicle-drivers')
        ->toContain('/accounting')
        ->toContain('/accounting/vouchers')
        ->toContain('/accounting/reports/trial-balance')
        ->toContain('/accounting/reports/profit-and-loss')
        ->toContain('/accounting/reports/balance-sheet')
        ->toContain('/accounting/reports/cash-flow')
        ->toContain('/accounting/reports/funds-flow')
        ->toContain('/accounting/reports/outstanding')
        ->toContain('/accounting/reports/tax-summary')
        ->toContain('/parties')
        ->toContain('/drivers')
        ->toContain('/vehicles')
        ->toContain('/management')
        ->toContain('/management/companies')
        ->toContain('/management/branches')
        ->toContain('/management/users')
        ->toContain('/management/subscriptions')
        ->toContain('/management/subscription/purchase')
        ->toContain('/management/audit')
        ->toContain('/admin/crm')
        ->toContain('/admin/crm/leads')
        ->toContain('/admin/crm/tickets')
        ->toContain('/admin/companies')
        ->toContain('/admin/summary-dashboard')
        ->toContain('/admin/subscription-catalogue')
        ->toContain('/admin/subscription-calculator')
        ->toContain('/admin/subscription-promo-codes')
        ->toContain('/admin/subscription-invoices')
        ->toContain('/admin/billing-profiles')
        ->toContain('/admin/communication-templates')
        ->toContain('/admin/internal-users')
        ->toContain('/admin/roles')
        ->toContain('/admin/gst-rates')
        ->toContain('/admin/tds-rules')
        ->toContain('/admin/states')
        ->toContain('/admin/cities');
});

test('owner panel sidebar links resolve without operational company session and unauthorized users are blocked', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'TwoLevel Nav Owner Co');

    $loginResp = $this->post(route('login.store'), [
        'email' => $owner->email,
        'password' => 'owner-secret',
    ]);
    $loginResp->assertRedirect();
    foreach ($loginResp->headers->getCookies() as $cookie) {
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    $this->get(route('owner.companies.print-templates', ['company' => $company]))->assertOk();
    $this->get(route('owner.communication-settings.index', ['company' => $company]))->assertOk();
    $this->get(route('owner.companies.subscription.credits', ['company' => $company]))->assertOk();
    $this->get(route('owner.companies.subscription.payments', ['company' => $company]))->assertOk();
    $this->get(route('owner.companies.subscription.invoices', ['company' => $company]))->assertOk();

    $this->get(route('admin.subscription-catalogue'))->assertForbidden();
});
