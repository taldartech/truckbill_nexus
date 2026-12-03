<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Print\PrintTemplateResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Branch;
use App\Models\PrintTemplateConfiguration;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('owner can configure company print template and branch override resolves', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Print Co');
    tripActivatePaidModules($owner, $company, [
        SubscriptionModule::Broker->value,
        SubscriptionModule::OwnFleet->value,
        SubscriptionModule::Partload->value,
    ]);
    $branch = Branch::query()->where('company_id', $company->id)->first();
    expect($branch)->not->toBeNull();

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $this->get(route('owner.companies.print-templates', ['company' => $company]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/print-templates/index')
            ->has('documents', 12));

    $this->post(route('owner.companies.print-templates.store', ['company' => $company]), [
        'document_type' => PrintDocumentType::Bilty->value,
        'template_key' => 'compact',
    ])->assertRedirect();

    $resolver = app(PrintTemplateResolver::class);
    expect($resolver->resolve($company, $branch, PrintDocumentType::Bilty)['template_key'])
        ->toBe('compact')
        ->and($resolver->resolve($company, $branch, PrintDocumentType::Bilty)['resolution'])
        ->toBe('company_default');

    app(PrintTemplateConfigurationService::class)->save(
        $owner,
        $company,
        $branch,
        PrintDocumentType::Bilty->value,
        'standard',
    );

    expect($resolver->resolve($company, $branch, PrintDocumentType::Bilty)['template_key'])
        ->toBe('standard')
        ->and($resolver->resolve($company, $branch, PrintDocumentType::Bilty)['resolution'])
        ->toBe('branch_override');

    app(PrintTemplateConfigurationService::class)->reset(
        $owner,
        $company,
        $branch,
        PrintDocumentType::Bilty->value,
    );

    expect($resolver->resolve($company, $branch, PrintDocumentType::Bilty)['template_key'])
        ->toBe('compact')
        ->and($resolver->resolve($company, $branch, PrintDocumentType::Bilty)['resolution'])
        ->toBe('company_default');

    expect(PrintTemplateConfiguration::query()->where('company_id', $company->id)->count())->toBe(1);
});
