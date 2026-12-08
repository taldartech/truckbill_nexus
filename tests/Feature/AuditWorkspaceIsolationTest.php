<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditQueryFilters;
use App\Support\Audit\AuditQueryService;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function auditIsolationWorkspace(): CompanyWorkspaceService
{
    return app(CompanyWorkspaceService::class);
}

test('owner audit isolates tenant rows between Owner A and Owner B', function () {
    $ownerA = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
        'name' => 'Owner A Audit',
    ]);
    $ownerB = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
        'name' => 'Owner B Audit',
    ]);

    $coA = auditIsolationWorkspace()->createCompany($ownerA, 'Owner A Co');
    $coB = auditIsolationWorkspace()->createCompany($ownerB, 'Owner B Co');
    $branchA = $coA->branches()->firstOrFail();
    $branchB = $coB->branches()->firstOrFail();

    $audit = app(AuditWriter::class);

    TenantContextHolder::inject(new TenantContext(
        companyId: $coA->id,
        branchId: $branchA->id,
        ownerId: (string) $ownerA->id,
    ));
    $this->actingAs($ownerA);
    $audit->write(
        AuditAction::Updated,
        'lorry_receipt',
        (string) Str::uuid(),
        'Owner A secret remark',
        ['status' => 'pending'],
        ['status' => 'dispatched', 'lr_number' => 'A-100'],
    );

    TenantContextHolder::inject(new TenantContext(
        companyId: $coB->id,
        branchId: $branchB->id,
        ownerId: (string) $ownerB->id,
    ));
    $this->actingAs($ownerB);
    $audit->write(
        AuditAction::Updated,
        'lorry_receipt',
        (string) Str::uuid(),
        'Owner B secret remark',
        ['status' => 'pending'],
        ['status' => 'dispatched', 'lr_number' => 'B-200'],
    );
    TenantContextHolder::clear();

    $this->actingAs($ownerA)
        ->get(route('owner.audit.all', ['q' => 'Owner A secret remark']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/audit/all')
            ->where('entries.meta.total', 1)
            ->where('entries.data.0.remark', 'Owner A secret remark'));

    $this->actingAs($ownerB)
        ->get(route('owner.audit.all', ['q' => 'Owner B secret remark']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('entries.meta.total', 1)
            ->where('entries.data.0.remark', 'Owner B secret remark'));

    $foreignUuid = AuditEntry::query()->where('remark', 'Owner B secret remark')->value('uuid');
    expect($foreignUuid)->not->toBeNull();

    expect(fn () => app(AuditQueryService::class)->findOwnedEntryOrFail($ownerA, (string) $foreignUuid))
        ->toThrow(ModelNotFoundException::class);

    $ownedByA = app(AuditQueryService::class)
        ->baseOwnerQuery($ownerA, AuditQueryFilters::fromRequestArray([
            'q' => 'Owner B secret remark',
        ]))
        ->count();
    expect($ownedByA)->toBe(0);
});

test('internal audit view is denied without INTERNAL_AUDIT_VIEW', function () {
    $sa = User::factory()->superAdmin()->create();
    $rbac = app(RoleAssignmentService::class);

    $role = Role::query()->create([
        'id' => (string) Str::uuid(),
        'domain' => PermissionDomain::Internal->value,
        'name' => 'Audit Denied Role',
        'slug' => 'internal.audit_denied_'.Str::lower(Str::random(6)),
        'description' => 'No audit permission',
        'is_system' => false,
    ]);

    $internal = $rbac->createInternalUser($sa, [
        'name' => 'No Audit Internal',
        'email' => 'no-audit-'.Str::lower(Str::random(6)).'@example.com',
        'password' => 'password',
    ], $role);

    $this->actingAs($internal)
        ->get(route('admin.audit.index'))
        ->assertForbidden();

    $this->actingAs($internal)
        ->get(route('admin.audit.export'))
        ->assertForbidden();
});

test('internal audit export requires INTERNAL_AUDIT_EXPORT even when view is granted', function () {
    $sa = User::factory()->superAdmin()->create();
    $rbac = app(RoleAssignmentService::class);

    $role = Role::query()->create([
        'id' => (string) Str::uuid(),
        'domain' => PermissionDomain::Internal->value,
        'name' => 'Audit View Only',
        'slug' => 'internal.audit_view_only_'.Str::lower(Str::random(6)),
        'description' => 'View without export',
        'is_system' => false,
    ]);

    $view = Permission::query()->where('code', PermissionCodes::INTERNAL_AUDIT_VIEW)->firstOrFail();
    RolePermission::query()->firstOrCreate(
        ['role_id' => $role->id, 'permission_id' => $view->id],
        ['deactivated_at' => null],
    );

    $internal = $rbac->createInternalUser($sa, [
        'name' => 'Audit Viewer',
        'email' => 'audit-view-'.Str::lower(Str::random(6)).'@example.com',
        'password' => 'password',
    ], $role);

    $this->actingAs($internal)
        ->get(route('admin.audit.index'))
        ->assertOk();

    $this->actingAs($internal)
        ->get(route('admin.audit.export'))
        ->assertForbidden();
});

test('super admin can open internal audit workspace', function () {
    $sa = User::factory()->superAdmin()->create();

    $this->actingAs($sa)
        ->get(route('admin.audit.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/audit/index'));
});
