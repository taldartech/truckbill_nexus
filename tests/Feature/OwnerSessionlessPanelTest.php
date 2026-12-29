<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;

beforeEach(function (): void {
    TenantContextHolder::clear();
    $this->seed(RbacSeeder::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('owner can open subscription and branch admin without management company session', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Panel Co');
    $branch = $company->branches()->where('name', 'Head Office')->firstOrFail();

    loginOwnerPanelCustomer($owner);
    $this->withoutMiddleware(EnsureEmailIsVerified::class);

    $this->get(route('owner.companies.subscription', $company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/subscription/overview'));

    $this->get(route('owner.companies.subscription.payments', $company))
        ->assertOk();

    $this->get(route('owner.companies.branches.show', ['company' => $company, 'branch' => $branch]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/branches/show')
            ->where('branch.id', $branch->id));

    $this->get(route('owner.companies.settings', $company))->assertOk();

    $this->get(route('owner.subscription'))
        ->assertRedirect('/subscriptions');
});

test('owner companies audit route redirects to global audit filter', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Audit Co');

    loginOwnerPanelCustomer($owner);
    $this->withoutMiddleware(EnsureEmailIsVerified::class);

    $this->get(route('owner.companies.audit', $company))
        ->assertRedirect(route('owner.audit.all', ['company' => $company->id]));
});
