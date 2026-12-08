<?php

use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditChangeDiff;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditPresentationService;
use App\Support\Audit\AuditWriter;
use App\Support\Audit\Harness\AuditHarnessService;
use App\Support\Audit\SensitiveFieldFilter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;

beforeEach(function () {
    TenantContextHolder::clear();
    TenantContextHolder::inject(new TenantContext(
        companyId: 'co-diff',
        branchId: 'br-diff',
        ownerId: 'own-diff',
        isInternal: false,
        isOwnerScope: false,
    ));
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('nested audit change diff reports added removed and modified with stable list identities', function () {
    $diff = (new AuditChangeDiff)->withPresentedRows((new AuditChangeDiff)->diff(
        [
            'name' => 'Alpha',
            'freight_total' => '100.00',
            'active' => true,
            'lines' => [
                ['id' => 'a1', 'qty' => 1],
                ['id' => 'a2', 'qty' => 2],
            ],
            'notes' => 'keep',
        ],
        [
            'name' => 'Beta',
            'freight_total' => '150.5',
            'active' => false,
            'lines' => [
                ['id' => 'a2', 'qty' => 5],
                ['id' => 'a3', 'qty' => 3],
            ],
            'notes' => 'keep',
        ],
    ));

    expect($diff['changed_field_count'])->toBeGreaterThan(0)
        ->and(collect($diff['modified'])->pluck('path')->all())->toContain('name', 'freight_total', 'active', 'lines.id:a2.qty')
        ->and(collect($diff['added'])->pluck('path')->all())->toContain('lines.id:a3.qty')
        ->and(collect($diff['removed'])->pluck('path')->all())->toContain('lines.id:a1.qty')
        ->and(collect($diff['rows'])->firstWhere('path', 'freight_total')['revised'])->toBe('150.50')
        ->and(collect($diff['rows'])->firstWhere('path', 'active')['previous'])->toBe('Yes')
        ->and(collect($diff['rows'])->firstWhere('path', 'active')['revised'])->toBe('No')
        ->and(collect($diff['rows'])->pluck('path'))->not->toContain('notes');
});

test('noop normalization treats empty string and null as equal', function () {
    $diff = (new AuditChangeDiff)->diff(
        ['remark' => '', 'code' => null],
        ['remark' => null, 'code' => ''],
    );

    expect($diff['changed_field_count'])->toBe(0);
});

test('audit writer populates module submodule and record number from subject catalog', function () {
    $entry = (new AuditWriter)->write(
        action: AuditAction::Created,
        subjectType: 'lorry_receipt',
        subjectId: 'lr-1',
        after: ['lr_number' => 'LR-9001', 'status' => 'pending'],
    );

    expect($entry->module)->toBe('broker')
        ->and($entry->submodule)->toBe('lorry_receipt')
        ->and($entry->record_number)->toBe('LR-9001');
});

test('sensitive field filter redacts nested secrets and naming variants', function () {
    $filtered = (new SensitiveFieldFilter)->filter([
        'name' => 'Visible',
        'nested' => [
            'apiKey' => 'should-hide',
            'client-secret' => 'hide-me',
            'profile' => ['password_hash' => 'also-hide'],
        ],
        'webhookSecret' => 'nope',
    ]);

    expect($filtered['name'])->toBe('Visible')
        ->and($filtered['nested']['apiKey'])->toBe('[redacted]')
        ->and($filtered['nested']['client-secret'])->toBe('[redacted]')
        ->and($filtered['nested']['profile']['password_hash'])->toBe('[redacted]')
        ->and($filtered['webhookSecret'])->toBe('[redacted]');
});

test('secret redaction persists on write and presents on read', function () {
    $service = new AuditHarnessService;
    $service->create([
        'name' => 'Secretive',
        'secret_token' => 'super-secret-value',
    ]);

    $entry = AuditEntry::query()->first();
    expect($entry->after['secret_token'])->toBe('[redacted]');

    $presented = app(AuditPresentationService::class)->presentDetail($entry);
    expect($presented['after']['secret_token'])->toBe('[redacted]')
        ->and($presented['module'])->toBe('harness');
});
