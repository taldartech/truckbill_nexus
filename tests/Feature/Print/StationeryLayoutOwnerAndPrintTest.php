<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Stationery\StationeryLayoutService;
use App\Domains\Print\Stationery\StationeryLayoutValidator;
use App\Domains\Print\Stationery\StationeryPrintService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PrintStationeryLayout;
use App\Models\User;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array{owner: User, company: Company, branch: Branch}
 */
function stationeryOwnerWorkspace(): array
{
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Stationery Co');
    tripActivatePaidModules($owner, $company, [
        SubscriptionModule::Partload->value,
    ]);
    $branch = Branch::query()->where('company_id', $company->id)->firstOrFail();

    return compact('owner', 'company', 'branch');
}

test('stationery layout validator rejects unknown field keys', function (): void {
    $validator = new StationeryLayoutValidator;
    $layout = (new StationeryLayoutService)->samplePartloadBiltyLayoutJson();
    $layout['fields'][] = [
        'id' => 'bad',
        'field_key' => 'secret_db_column',
        'copy_key' => 'copy_1',
        'x_mm' => 1,
        'y_mm' => 1,
        'width_mm' => 10,
        'height_mm' => 5,
        'font_size_pt' => 9,
        'font_weight' => 'normal',
        'align' => 'left',
        'wrap' => false,
        'overflow' => 'warn',
        'visible' => true,
    ];

    expect(fn () => $validator->validate(PrintDocumentType::PartloadBilty->value, $layout))
        ->toThrow(ValidationException::class);
});

test('owner can create sample layout, assign default, export and import without customer-specific seed route', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationeryOwnerWorkspace();

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $this->get(route('owner.stationery-layouts.index', ['company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/stationery-layouts/index')
            ->missing('links.seed_tirupati')
            ->has('sampleLayoutJson'));

    expect(Route::has('owner.stationery-layouts.seed-tirupati'))->toBeFalse();

    $this->post(route('owner.stationery-layouts.store', $company), [
        'name' => 'Sample — Partload Bilty',
        'document_type' => PrintDocumentType::PartloadBilty->value,
        'paper_size' => 'custom',
        'paper_width_mm' => 210,
        'paper_height_mm' => 148,
        'use_sample' => true,
        'copies_per_sheet' => 2,
    ])->assertRedirect();

    $layout = PrintStationeryLayout::query()
        ->where('company_id', $company->id)
        ->where('name', 'Sample — Partload Bilty')
        ->first();

    expect($layout)->not->toBeNull()
        ->and($layout->layout_json['provisional'] ?? false)->toBeTrue()
        ->and(count($layout->layout_json['copies'] ?? []))->toBe(2)
        ->and($layout->layout_json['copies'][0]['name'] ?? null)->toBe('Copy 1');

    TenantContextHolder::set(new TenantContext(
        companyId: $company->id,
        branchId: null,
        ownerId: (string) $owner->id,
        isOwnerScope: true,
    ));
    app(StationeryLayoutService::class)->assignDefault($owner, $company, $layout, $branch);

    $resolved = app(StationeryLayoutService::class)->resolveDefault(
        $company,
        PrintDocumentType::PartloadBilty->value,
        $branch,
    );
    expect($resolved?->id)->toBe($layout->id);

    $export = app(StationeryLayoutService::class)->export($layout);
    expect($export)->toHaveKey('layout_json')
        ->and($export['reference_background_included'])->toBeFalse();

    $imported = app(StationeryLayoutService::class)->import($owner, $company, [
        ...$export,
        'name' => 'Imported stationery',
    ]);
    expect($imported->name)->toBe('Imported stationery')
        ->and($imported->company_id)->toBe($company->id);
});

test('stationery print service renders data-only pdf for partload bilty without mutating records', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationeryOwnerWorkspace();

    TenantContextHolder::set(new TenantContext(
        companyId: $company->id,
        branchId: $branch->id,
        ownerId: (string) $owner->id,
        isOwnerScope: true,
    ));
    $layout = app(StationeryPrintService::class)->ensureSampleLayout($owner, $company);
    app(StationeryLayoutService::class)->assignDefault($owner, $company, $layout, $branch);

    $lr = LorryReceipt::factory()->partload()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'lr_number' => 'PB-STAT-001',
        'created_by_user_id' => $owner->id,
    ]);
    $beforeUpdated = $lr->updated_at?->toIso8601String();

    $rendered = app(StationeryPrintService::class)->renderPartloadBilty(
        $company,
        $branch,
        $lr->fresh() ?? $lr,
        $layout,
    );

    expect($rendered['pdf'])->toStartWith('%PDF-')
        ->and($rendered['layout']->id)->toBe($layout->id)
        ->and($rendered['pdf'])->not->toContain('Tirupati')
        ->and($rendered['pdf'])->not->toContain('Road Lines');

    $lr->refresh();
    expect($lr->updated_at?->toIso8601String())->toBe($beforeUpdated)
        ->and(LorryReceipt::query()->whereKey($lr->id)->count())->toBe(1);
});

test('owner can save print_offset on layout and designer uses simplified inertia page', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationeryOwnerWorkspace();

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    TenantContextHolder::set(new TenantContext(
        companyId: $company->id,
        branchId: null,
        ownerId: (string) $owner->id,
        isOwnerScope: true,
    ));
    $layout = app(StationeryPrintService::class)->ensureSampleLayout($owner, $company);

    $json = $layout->layout_json;
    $json['print_offset'] = [
        'offset_x_mm' => 0.75,
        'offset_y_mm' => -1.0,
    ];

    $this->post(route('owner.stationery-layouts.update', [$company, $layout]), [
        'name' => $layout->name,
        'paper_size' => 'custom',
        'paper_width_mm' => $layout->paper_width_mm,
        'paper_height_mm' => $layout->paper_height_mm,
        'orientation' => $layout->orientation,
        'copies_per_sheet' => $layout->copies_per_sheet,
        'layout_json' => $json,
        'is_active' => true,
    ])->assertRedirect();

    $layout->refresh();
    expect((float) ($layout->layout_json['print_offset']['offset_x_mm'] ?? 0))->toBe(0.75)
        ->and((float) ($layout->layout_json['print_offset']['offset_y_mm'] ?? 0))->toBe(-1.0);

    $this->get(route('owner.stationery-layouts.edit', [$company, $layout]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/stationery-layouts/designer')
            ->where('layout.layout_json.print_offset.offset_x_mm', 0.75)
            ->where('layout.layout_json.print_offset.offset_y_mm', -1));

    $rendered = app(StationeryPrintService::class)->renderPartloadBilty(
        $company,
        $branch,
        LorryReceipt::factory()->partload()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'lr_number' => 'PB-OFFSET-001',
            'created_by_user_id' => $owner->id,
        ]),
        $layout,
    );
    expect($rendered['pdf'])->toStartWith('%PDF-');
});

test('owner can persist field formatting changes from designer save', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = stationeryOwnerWorkspace();

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    TenantContextHolder::set(new TenantContext(
        companyId: $company->id,
        branchId: null,
        ownerId: (string) $owner->id,
        isOwnerScope: true,
    ));
    $layout = app(StationeryPrintService::class)->ensureSampleLayout($owner, $company);
    $json = $layout->layout_json;
    expect($json['fields'] ?? [])->not->toBeEmpty();

    $json['fields'][0]['font_size_pt'] = 14;
    $json['fields'][0]['font_weight'] = 'bold';
    $json['fields'][0]['align'] = 'center';

    $this->post(route('owner.stationery-layouts.update', [$company, $layout]), [
        'name' => $layout->name,
        'paper_size' => 'custom',
        'paper_width_mm' => $layout->paper_width_mm,
        'paper_height_mm' => $layout->paper_height_mm,
        'orientation' => $layout->orientation,
        'copies_per_sheet' => $layout->copies_per_sheet,
        'layout_json' => $json,
        'is_active' => true,
    ])->assertRedirect();

    $layout->refresh();
    expect($layout->layout_json['fields'][0]['font_size_pt'])->toBe(14)
        ->and($layout->layout_json['fields'][0]['font_weight'])->toBe('bold')
        ->and($layout->layout_json['fields'][0]['align'])->toBe('center');

    $this->get(route('owner.stationery-layouts.edit', [$company, $layout]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/stationery-layouts/designer')
            ->where('layout.layout_json.fields.0.font_size_pt', 14)
            ->where('layout.layout_json.fields.0.font_weight', 'bold')
            ->where('layout.layout_json.fields.0.align', 'center'));

    $rendered = app(StationeryPrintService::class)->renderPartloadBilty(
        $company,
        $branch,
        LorryReceipt::factory()->partload()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'lr_number' => 'PB-FMT-001',
            'created_by_user_id' => $owner->id,
        ]),
        $layout,
    );
    expect($rendered['pdf'])->toStartWith('%PDF-');
});
