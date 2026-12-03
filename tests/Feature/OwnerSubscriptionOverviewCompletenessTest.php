<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('owner subscription overview exposes capacity lifecycle modules and billing summaries without workspace session', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Overview Completeness Co');
    tripActivatePaidModules($owner, $company, [SubscriptionModule::Broker->value]);

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $this->get(route('owner.companies.subscription', ['company' => $company]))
        ->assertOk()
        ->assertInertia(function ($page): void {
            $page->component('owner/subscription/overview')
                ->has('subscription.activated_at')
                ->has('lifecycle.common_renewal_date')
                ->has('lifecycle.remaining_period_days')
                ->has('capacity.branch_limit')
                ->has('capacity.seat_limit')
                ->has('capacity.available_branch_slots')
                ->has('capacity.available_seat_slots')
                ->has('available_modules')
                ->has('recent_payments')
                ->has('recent_invoices')
                ->where('catalogue.code', fn ($code): bool => is_string($code) && $code !== '');

            $available = collect($page->toArray()['props']['available_modules'])->pluck('module')->all();
            expect($available)->not->toContain(SubscriptionModule::Broker->value);
            expect($available)->toContain(SubscriptionModule::OwnFleet->value);
        });

    expect(session()->get('management.company'))->toBeNull();
});
