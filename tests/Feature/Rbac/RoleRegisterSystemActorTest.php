<?php

use App\Domains\Rbac\Enums\PermissionDomain;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('roles register and role audit history load when a system actor is recorded', function () {
    $superAdmin = User::factory()->superAdmin()->create();
    $customerRole = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.operator')
        ->firstOrFail();

    AuditEntry::insertAppendOnly([
        'actor_type' => 'system',
        'actor_id' => 'phase1-system',
        'actor_label' => 'Phase 1 system',
        'is_internal' => true,
        'is_owner_scope' => false,
        'subject_type' => Role::class,
        'subject_id' => (string) $customerRole->id,
        'action' => AuditAction::Updated->value,
        'remark' => 'Seeded customer operator permissions',
    ]);

    $this->actingAs($superAdmin)
        ->get('/admin/roles')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/roles/index')
            ->where('auditHistory', fn ($history): bool => collect($history)->contains(
                fn (array $entry): bool => ($entry['remark'] ?? null) === 'Seeded customer operator permissions'
                    && ($entry['actor_name'] ?? null) === 'System'
            ))
        );

    $this->actingAs($superAdmin)
        ->get('/admin/roles/'.$customerRole->id.'/edit')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('auditHistory.0.actor_name', 'System')
            ->where('auditHistory.0.remark', 'Seeded customer operator permissions')
        );
});
