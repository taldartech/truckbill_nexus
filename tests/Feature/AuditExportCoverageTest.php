<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditExportService;
use App\Support\Audit\AuditQueryFilters;
use App\Support\Audit\AuditQueryService;
use App\Support\Audit\AuditWriter;
use App\Support\Audit\SensitiveFieldFilter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

test('owner audit export streams all matching rows beyond one page with redaction and formula protection', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
        'name' => 'Export Owner',
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Export Audit Co');
    $branch = $company->branches()->firstOrFail();

    TenantContextHolder::inject(new TenantContext(
        companyId: $company->id,
        branchId: $branch->id,
        ownerId: (string) $owner->id,
    ));
    $this->actingAs($owner);
    $audit = app(AuditWriter::class);

    for ($i = 1; $i <= 7; $i++) {
        $audit->write(
            AuditAction::Updated,
            'broker_invoice',
            (string) Str::uuid(),
            $i === 1 ? '=CMD() Export row 1' : 'Export row '.$i,
            ['status' => 'draft', 'api_token' => 'plain-secret'],
            [
                'status' => 'approved',
                'invoice_number' => 'INV-'.$i,
                'api_token' => 'still-secret',
            ],
        );
    }
    TenantContextHolder::clear();

    expect(AuditEntry::query()
        ->where('company_id', $company->id)
        ->where('subject_type', 'broker_invoice')
        ->count())->toBe(7);

    $this->actingAs($owner)
        ->get(route('owner.audit.all', [
            'company' => $company->id,
            'subject_type' => 'broker_invoice',
            'per_page' => 2,
        ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entries.meta.per_page', 2)
            ->where('entries.meta.total', 7)
            ->has('entries.data', 2));

    $filters = AuditQueryFilters::fromRequestArray([
        'company' => $company->id,
        'subject_type' => 'broker_invoice',
    ]);
    $query = app(AuditQueryService::class)->baseOwnerQuery($owner, $filters);
    $response = app(AuditExportService::class)->stream($query, 'csv', 'test-audit-export');

    ob_start();
    $response->sendContent();
    $csv = (string) ob_get_clean();

    expect($csv)->toContain('Export row 1')
        ->and($csv)->toContain('Export row 7')
        ->and($csv)->not->toContain('plain-secret')
        ->and($csv)->not->toContain('still-secret')
        ->and($csv)->toContain("'=CMD() Export row 1")
        ->and(substr_count($csv, 'broker_invoice'))->toBe(7);

});

test('sensitive field filter redacts export-bound payloads at read time', function () {
    $payload = (new SensitiveFieldFilter)->filter([
        'invoice_number' => 'INV-1',
        'nested' => ['refresh_token' => 'abc', 'amount' => '10.00'],
    ]);

    expect($payload['invoice_number'])->toBe('INV-1')
        ->and($payload['nested']['refresh_token'])->toBe('[redacted]')
        ->and($payload['nested']['amount'])->toBe('10.00');
});
