<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('owner print templates omit modules not included in subscription', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Broker Print Co');
    tripActivatePaidModules($owner, $company, [SubscriptionModule::Broker->value]);

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $this->get(route('owner.companies.print-templates', ['company' => $company]))
        ->assertOk()
        ->assertInertia(function ($page): void {
            $types = collect($page->toArray()['props']['documents'])->pluck('document_type')->all();
            expect($types)->toContain(PrintDocumentType::LorryHire->value)
                ->and($types)->not->toContain(PrintDocumentType::DriverSettlement->value)
                ->and($types)->not->toContain(PrintDocumentType::Challan->value);

            $bilty = collect($page->toArray()['props']['documents'])
                ->firstWhere('document_type', PrintDocumentType::Bilty->value);
            expect($bilty)->not->toBeNull();
            $keys = collect($bilty['templates'])->pluck('key')->all();
            expect($keys)->toContain('legacy_modern_a')
                ->and($keys)->not->toContain('partload');
        });

    $service = app(PrintTemplateConfigurationService::class);
    expect(fn () => $service->save(
        $owner,
        $company,
        null,
        PrintDocumentType::Challan->value,
        'standard',
    ))->toThrow(InvalidArgumentException::class);
});
