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
                ->has('usage_cards')
                ->has('feature_entitlements')
                ->where('catalogue.code', fn ($code): bool => is_string($code) && $code !== '');

            $props = $page->toArray()['props'];
            $available = collect($props['available_modules'])->pluck('module')->all();
            expect($available)->not->toContain(SubscriptionModule::Broker->value);
            expect($available)->toContain(SubscriptionModule::OwnFleet->value);

            $features = collect($props['feature_entitlements']);
            $lorryHire = $features->firstWhere('code', 'lorry_hire_voucher');
            $invoice = $features->firstWhere('code', 'invoice');
            expect($lorryHire)->not->toBeNull()
                ->and($lorryHire['status'])->toBe('available')
                ->and($invoice)->not->toBeNull()
                ->and($invoice['status'])->toBe('available');

            $usageKeys = collect($props['usage_cards'])->pluck('key')->all();
            expect($usageKeys)->toContain('branches')
                ->and($usageKeys)->toContain('seats')
                ->and($usageKeys)->toContain('storage');
        });

    expect(session()->get('management.company'))->toBeNull();
});
