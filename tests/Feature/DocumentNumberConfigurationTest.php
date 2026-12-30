<?php

use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\DocumentNumberConfigurationService;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Numbering\Exceptions\DocumentNumberConflictException;
use App\Domains\Numbering\Exceptions\DocumentNumberValidationException;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentNumberAllocation;
use App\Models\DocumentNumberConfiguration;
use App\Models\DocumentNumberConfigurationChange;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array{owner: User, company: Company, branch: Branch, otherBranch: Branch}
 */
function numberingOwnerWorkspace(): array
{
    $owner = User::factory()->customer()->create();
    $company = Company::factory()->create(['owner_user_id' => $owner->id, 'timezone' => 'Asia/Kolkata']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Udaipur Branch']);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Pune Branch']);

    return compact('owner', 'company', 'branch', 'otherBranch');
}

function loginNumberingOwner(User $owner): void
{
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->actingAs($owner);
}

test('default automatic numbering keeps the existing unpadded sequence', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    $first = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);
    $second = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);

    expect($first['number'])->toBe('1')
        ->and($second['number'])->toBe('2');
});

test('saved numbering pattern formats future numbers only', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;
    $existing = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::LorryReceipt, DocumentNumberScopeType::Company, $ctx['branch']->id);

    app(DocumentNumberConfigurationService::class)->save($ctx['company'], $ctx['owner'], DocumentNumberType::LorryReceipt, [
        'numbering_scope' => 'company',
        'numbering_pattern' => 'LR-{NUMBER}-A',
        'starting_number' => 1,
        'number_of_digits' => 6,
        'next_number' => 2,
        'reset_frequency' => 'never',
        'remark' => 'Use LR prefix for future bilties',
    ]);

    $next = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::LorryReceipt, DocumentNumberScopeType::Company, $ctx['branch']->id);

    expect($existing['number'])->toBe('1')
        ->and($next['number'])->toBe('LR-000002-A')
        ->and(DocumentNumberAllocation::query()->whereKey($existing['allocation']->id)->value('number'))->toBe('1');
});

test('company-wise and branch-wise sequences stay independent', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;
    $service = app(DocumentNumberConfigurationService::class);

    $service->save($ctx['company'], $ctx['owner'], DocumentNumberType::PartloadChallan, [
        'numbering_scope' => 'company',
        'numbering_pattern' => 'CH-{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 4,
        'next_number' => 1,
        'reset_frequency' => 'never',
        'remark' => 'Company challan series',
    ]);

    $companyFirst = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::PartloadChallan, DocumentNumberScopeType::Company, $ctx['branch']->id);
    $companySecond = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::PartloadChallan, DocumentNumberScopeType::Company, $ctx['otherBranch']->id);

    $service->save($ctx['company'], $ctx['owner'], DocumentNumberType::LorryReceipt, [
        'numbering_scope' => 'branch',
        'numbering_pattern' => '{BRANCH}-LR-{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 6,
        'next_number' => 1,
        'reset_frequency' => 'never',
        'remark' => 'Branch bilty series',
        'branch_id' => $ctx['branch']->id,
    ]);
    $service->save($ctx['company'], $ctx['owner'], DocumentNumberType::LorryReceipt, [
        'numbering_scope' => 'branch',
        'numbering_pattern' => '{BRANCH}-LR-{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 6,
        'next_number' => 1,
        'reset_frequency' => 'never',
        'remark' => 'Second branch bilty series',
        'branch_id' => $ctx['otherBranch']->id,
    ]);

    $branchOne = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::LorryReceipt, DocumentNumberScopeType::Branch, $ctx['branch']->id);
    $branchTwo = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::LorryReceipt, DocumentNumberScopeType::Branch, $ctx['otherBranch']->id);

    expect($companyFirst['number'])->toBe('CH-0001')
        ->and($companySecond['number'])->toBe('CH-0002')
        ->and($branchOne['number'])->toBe('UDAIPU-LR-000001')
        ->and($branchTwo['number'])->toBe('PUNEBR-LR-000001');
});

test('financial year reset starts a new sequence from the starting number', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    app(DocumentNumberConfigurationService::class)->save($ctx['company'], $ctx['owner'], DocumentNumberType::BrokerInvoice, [
        'numbering_scope' => 'company',
        'numbering_pattern' => 'INV/{FY}/{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 4,
        'next_number' => 1,
        'reset_frequency' => 'financial_year',
        'remark' => 'Invoice FY numbering',
    ]);

    $current = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        documentDate: '2026-12-23',
    );
    $nextYear = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        documentDate: '2027-04-01',
    );
    $backdated = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        documentDate: '2026-05-01',
    );

    expect($current['number'])->toBe('INV/26-27/0001')
        ->and($nextYear['number'])->toBe('INV/27-28/0001')
        ->and($backdated['number'])->toBe('INV/26-27/0002');
});

test('manual numbers are retained and duplicate active numbers are rejected', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    $manual = $allocator->allocateManual(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        'ENQ-MANUAL-1',
    );
    $auto = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);

    expect($manual->number)->toBe('ENQ-MANUAL-1')
        ->and($auto['number'])->toBe('1');

    expect(fn () => $allocator->allocateManual(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        '1',
    ))->toThrow(DocumentNumberConflictException::class);
});

test('automatic allocation skips an occupied next number without using count plus one', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;
    $allocator->allocateManual($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company, '1');

    $allocated = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);
    $again = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);

    expect($allocated['number'])->toBe('2')
        ->and($again['number'])->toBe('3');
});

test('soft-deleted enquiry numbers can be reused while invoice numbers stay reserved', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    $enquiry = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        allocatedToId: '11111111-1111-1111-1111-111111111111',
        allocatedToType: 'enquiry',
    );
    $allocator->releaseForAllocatedDocument('enquiry', '11111111-1111-1111-1111-111111111111');
    $reused = $allocator->allocateManual(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        $enquiry['number'],
    );

    $invoice = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        allocatedToId: '22222222-2222-2222-2222-222222222222',
        allocatedToType: 'broker_invoice',
    );
    $released = $allocator->releaseForAllocatedDocument('broker_invoice', '22222222-2222-2222-2222-222222222222');

    expect($reused->number)->toBe($enquiry['number'])
        ->and($released)->toBe(0)
        ->and(fn () => $allocator->allocateManual(
            $ctx['company']->id,
            DocumentNumberType::BrokerInvoice,
            DocumentNumberScopeType::Company,
            $invoice['number'],
        ))->toThrow(DocumentNumberConflictException::class);
});

test('overlapping allocations keep unique numbers under nested locks', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;
    $numbers = [];

    DB::transaction(function () use ($allocator, $ctx, &$numbers): void {
        $numbers[] = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company)['number'];
        $numbers[] = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company)['number'];
    });
    DB::transaction(function () use ($allocator, $ctx, &$numbers): void {
        $numbers[] = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company)['number'];
    });

    expect($numbers)->toBe(['1', '2', '3']);
});

test('preview does not consume the next sequence value', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    $preview = $allocator->peekNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);
    $allocated = $allocator->allocateNext($ctx['company']->id, DocumentNumberType::Enquiry, DocumentNumberScopeType::Company);

    expect($preview)->toBe('1')
        ->and($allocated['number'])->toBe('1');
});

test('owner can open and save document number configuration', function (): void {
    $ctx = numberingOwnerWorkspace();
    loginNumberingOwner($ctx['owner']);

    $this->get(route('owner.companies.document-number-configuration', [
        'company' => $ctx['company'],
        'override_branch' => $ctx['branch']->id,
    ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/document-number-configuration')
            ->where('selected.document_type', 'lorry_receipt')
            ->where('selected.branch_id', $ctx['branch']->id));

    $this->get(route('owner.companies.document-number-configuration', [
        'company' => $ctx['company'],
        'branch_id' => $ctx['branch']->id,
    ]))->assertForbidden();

    $this->post(route('owner.companies.document-number-configuration.update', $ctx['company']), [
        'document_type' => 'lorry_receipt',
        'numbering_scope' => 'company',
        'numbering_pattern' => 'LR-{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 6,
        'next_number' => 1,
        'reset_frequency' => 'never',
        'remark' => 'Owner configured bilty numbering',
        'override_branch' => '',
    ])->assertRedirect();

    expect(DocumentNumberConfigurationChange::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);
});

test('saving configuration without a remark is rejected', function (): void {
    $ctx = numberingOwnerWorkspace();
    loginNumberingOwner($ctx['owner']);

    $this->from(route('owner.companies.document-number-configuration', $ctx['company']))
        ->post(route('owner.companies.document-number-configuration.update', $ctx['company']), [
            'document_type' => 'enquiry',
            'numbering_scope' => 'company',
            'numbering_pattern' => '{NUMBER}',
            'starting_number' => 1,
            'number_of_digits' => 0,
            'next_number' => 1,
            'reset_frequency' => 'never',
            'remark' => '',
            'override_branch' => '',
        ])
        ->assertRedirect(route('owner.companies.document-number-configuration', $ctx['company']))
        ->assertSessionHasErrors('remark');
});

test('custom numbering patterns render the configured placeholders without inserting separators', function (string $pattern, int $digits, string $date, string $expected): void {
    $ctx = numberingOwnerWorkspace();

    app(DocumentNumberConfigurationService::class)->save($ctx['company'], $ctx['owner'], DocumentNumberType::Enquiry, [
        'numbering_scope' => 'company',
        'numbering_pattern' => $pattern,
        'starting_number' => 29,
        'number_of_digits' => $digits,
        'next_number' => 29,
        'reset_frequency' => 'never',
        'remark' => 'Custom pattern',
    ]);

    $allocated = (new DocumentNumberAllocator)->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        documentDate: $date,
    );

    expect($allocated['number'])->toBe($expected);
})->with([
    ['ABC-{YEAR}-{NUMBER}', 4, '2026-12-23', 'ABC-2026-0029'],
    ['ABC-{FY}-{NUMBER}', 4, '2026-12-23', 'ABC-26-27-0029'],
    ['{YEAR}-{NUMBER}', 4, '2026-12-23', '2026-0029'],
    ['{FY}/{NUMBER}', 4, '2026-12-23', '26-27/0029'],
    ['{NUMBER}/ABC/{FY}', 4, '2026-12-23', '0029/ABC/26-27'],
    ['{BRANCH}/LR/{NUMBER}', 4, '2026-12-23', 'UDAIPU/LR/0029'],
    ['INV/{YEAR}/{MONTH}/{NUMBER}', 4, '2026-12-23', 'INV/2026/12/0029'],
    ['ABC{NUMBER}', 4, '2026-12-23', 'ABC0029'],
    ['{NUMBER}', 4, '2026-12-23', '0029'],
    ['FY-{FY_FULL}-{YY}-{NUMBER}', 0, '2026-12-23', 'FY-2026-2027-26-29'],
]);

test('legacy saved prefix configuration keeps the previous generated number', function (): void {
    $ctx = numberingOwnerWorkspace();
    DocumentNumberConfiguration::query()->create([
        'company_id' => $ctx['company']->id,
        'document_type' => DocumentNumberType::BrokerInvoice,
        'numbering_scope' => 'company',
        'numbering_pattern' => null,
        'prefix' => 'INV/',
        'suffix' => null,
        'starting_number' => 1,
        'number_of_digits' => 4,
        'reset_frequency' => 'financial_year',
        'include_financial_year' => true,
        'include_branch_code' => false,
    ]);

    $allocated = (new DocumentNumberAllocator)->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        documentDate: '2026-12-23',
    );

    expect($allocated['number'])->toBe('INV/26-27/0001');
});

test('calendar year reset starts a new sequence independently of the pattern', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    app(DocumentNumberConfigurationService::class)->save($ctx['company'], $ctx['owner'], DocumentNumberType::Enquiry, [
        'numbering_scope' => 'company',
        'numbering_pattern' => '{YEAR}-{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 0,
        'next_number' => 1,
        'reset_frequency' => 'calendar_year',
        'remark' => 'Reset sequence each calendar year',
    ]);

    $current = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        documentDate: '2026-12-23',
    );
    $nextYear = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        documentDate: '2027-01-01',
    );
    $sameYear = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::Enquiry,
        DocumentNumberScopeType::Company,
        documentDate: '2026-06-01',
    );

    expect($current['number'])->toBe('2026-1')
        ->and($nextYear['number'])->toBe('2027-1')
        ->and($sameYear['number'])->toBe('2026-2');
});

test('preview uses the document date and does not consume the sequence', function (): void {
    $ctx = numberingOwnerWorkspace();
    $allocator = new DocumentNumberAllocator;

    app(DocumentNumberConfigurationService::class)->save($ctx['company'], $ctx['owner'], DocumentNumberType::BrokerInvoice, [
        'numbering_scope' => 'company',
        'numbering_pattern' => 'INV/{YEAR}/{MONTH}/{NUMBER}',
        'starting_number' => 1,
        'number_of_digits' => 4,
        'next_number' => 1,
        'reset_frequency' => 'never',
        'remark' => 'Preview invoice pattern',
    ]);

    $preview = $allocator->peekNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        '2027-01-15',
    );
    $allocated = $allocator->allocateNext(
        $ctx['company']->id,
        DocumentNumberType::BrokerInvoice,
        DocumentNumberScopeType::Company,
        $ctx['branch']->id,
        documentDate: '2027-01-15',
    );

    expect($preview)->toBe('INV/2027/01/0001')
        ->and($allocated['number'])->toBe('INV/2027/01/0001');
});

test('unsupported numbering placeholders are rejected', function (): void {
    $ctx = numberingOwnerWorkspace();
    loginNumberingOwner($ctx['owner']);

    $this->from(route('owner.companies.document-number-configuration', $ctx['company']))
        ->post(route('owner.companies.document-number-configuration.update', $ctx['company']), [
            'document_type' => 'enquiry',
            'numbering_scope' => 'company',
            'numbering_pattern' => '{YEAR}-{SEQ}',
            'starting_number' => 1,
            'number_of_digits' => 0,
            'next_number' => 1,
            'reset_frequency' => 'never',
            'remark' => 'Invalid placeholder',
            'override_branch' => '',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('numbering_pattern');

    expect(fn () => app(DocumentNumberConfigurationService::class)->save(
        $ctx['company'],
        $ctx['owner'],
        DocumentNumberType::Enquiry,
        [
            'numbering_scope' => 'company',
            'numbering_pattern' => '{NUMBER}-{NUMBER}',
            'starting_number' => 1,
            'number_of_digits' => 0,
            'next_number' => 1,
            'reset_frequency' => 'never',
            'remark' => 'Duplicate number placeholder',
        ],
    ))->toThrow(DocumentNumberValidationException::class);
});
