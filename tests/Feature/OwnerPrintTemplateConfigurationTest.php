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

test('owner can configure company print template, paper size, orientation, copies, and freight visibility', function (): void {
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

    $this->get(route('owner.print-configuration.index', ['company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/print-templates/index')
            ->where('mode', 'single')
            ->has('branchOptions')
            ->has('documents', 15));

    $this->post(route('owner.print-configuration.store'), [
        'company' => $company->id,
        'document_type' => PrintDocumentType::BrokerBilty->value,
        'template_key' => 'compact',
        'paper_size' => 'A5',
        'orientation' => 'landscape',
        'copies' => [
            ['key' => 'consignor', 'enabled' => true, 'show_freight' => true],
            ['key' => 'consignee', 'enabled' => false, 'show_freight' => false],
            ['key' => 'driver', 'enabled' => true, 'show_freight' => false],
            ['key' => 'office', 'enabled' => true, 'show_freight' => true],
        ],
    ])->assertRedirect();

    $resolver = app(PrintTemplateResolver::class);
    $resolved = $resolver->resolve($company, $branch, PrintDocumentType::BrokerBilty);
    expect($resolved['template_key'])->toBe('compact')
        ->and($resolved['paper_size'])->toBe('A5')
        ->and($resolved['orientation'])->toBe('landscape')
        ->and($resolved['copy_count'])->toBe(3)
        ->and($resolved['any_copy_allows_freight'])->toBeTrue()
        ->and($resolved['resolution'])->toBe('company_default');

    expect(PrintTemplateConfiguration::query()->where('company_id', $company->id)->count())->toBe(1);

    app(PrintTemplateConfigurationService::class)->save(
        $owner,
        $company,
        $branch,
        PrintDocumentType::BrokerBilty->value,
        'standard',
    );

    expect($resolver->resolve($company, $branch, PrintDocumentType::BrokerBilty)['template_key'])
        ->toBe('standard')
        ->and($resolver->resolve($company, $branch, PrintDocumentType::BrokerBilty)['resolution'])
        ->toBe('branch_override')
        ->and($resolver->resolve($company, null, PrintDocumentType::BrokerBilty)['template_key'])
        ->toBe('compact')
        ->and($resolver->resolve($company, null, PrintDocumentType::BrokerBilty)['resolution'])
        ->toBe('company_default');

    app(PrintTemplateConfigurationService::class)->reset(
        $owner,
        $company,
        $branch,
        PrintDocumentType::BrokerBilty->value,
    );

    expect($resolver->resolve($company, $branch, PrintDocumentType::BrokerBilty)['template_key'])
        ->toBe('compact')
        ->and($resolver->resolve($company, $branch, PrintDocumentType::BrokerBilty)['resolution'])
        ->toBe('company_default');

    expect(PrintTemplateConfiguration::query()->where('company_id', $company->id)->count())->toBe(1);
});

test('all companies save overwrites applicable companies and skips non-applicable companies', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $brokerCompany = $workspace->createCompany($owner, 'Broker Co');
    $partloadCompany = $workspace->createCompany($owner, 'Partload Co');

    tripActivatePaidModules($owner, $brokerCompany, [SubscriptionModule::Broker->value]);
    tripActivatePaidModules($owner, $partloadCompany, [SubscriptionModule::Partload->value]);

    $service = app(PrintTemplateConfigurationService::class);
    $result = $service->saveForAllCompanies(
        owner: $owner,
        documentType: PrintDocumentType::LorryHire->value,
        templateKey: 'detailed',
        paperSize: 'A4',
        orientation: 'landscape',
    );

    expect($result['updated_count'])->toBe(1)
        ->and($result['skipped_count'])->toBe(1)
        ->and($result['updated_companies'])->toBe(['Broker Co']);
});

test('sample preview generates valid PDF with unsaved settings without DB mutations', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Preview Co');

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $response = $this->get(route('owner.print-configuration.preview', [
        'company' => $company->id,
        'document_type' => PrintDocumentType::BrokerBilty->value,
        'template_key' => 'compact',
        'paper_size' => 'A5',
        'orientation' => 'landscape',
        'copy_key' => 'driver',
        'with_freight' => '1',
    ]));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Print-Template-Key', 'compact')
        ->assertHeader('X-Print-Paper-Size', 'A5')
        ->assertHeader('X-Print-Orientation', 'landscape');

    expect(PrintTemplateConfiguration::query()->where('company_id', $company->id)->count())->toBe(0);
});
