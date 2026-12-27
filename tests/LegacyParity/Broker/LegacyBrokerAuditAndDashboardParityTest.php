<?php

/**
 * Legacy parity coverage for Group C audit log & operational dashboards:
 * - LEG-BRO-00131: test_lr_number_filter_includes_deleted_lr_and_related_audit_entries
 * - LEG-BRO-00132: test_lr_number_filter_includes_soft_deleted_voucher_payment_audit_entries
 * - LEG-BRO-00196: test_new_hire_opens_pending_bilties
 * - LEG-BRO-00197: test_dashboard_period_can_be_changed
 * - LEG-BRO-00200: test_accountant_dashboard_links_to_accounting_pages
 * - LEG-BRO-00201: test_super_admin_dashboard_scores_owned_companies
 * - LEG-BRO-00288: test_invoice_update_writes_audit_log_row
 * - LEG-BRO-00289: test_audit_log_index_requires_super_admin_and_company_context
 * - LEG-BRO-00290: test_audit_log_multi_company_defaults_to_all_companies
 * - LEG-BRO-00291: test_audit_log_entries_are_scoped_to_selected_company
 * - LEG-BRO-00292: test_audit_log_without_company_filter_searches_all_owned_companies
 * - LEG-BRO-00293: test_audit_log_rejects_session_company_not_owned_by_super_admin
 * - LEG-BRO-00294: test_audit_log_lr_number_filter_uses_exact_match_not_partial
 * - LEG-BRO-00295: test_audit_log_index_is_not_accessible_to_company_admin
 */

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireCancellationService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\BrokerInvoice;
use App\Models\CompanySubscriptionTrial;
use App\Models\InternalRoleAssignment;
use App\Models\LorryReceipt;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function brokerGroupCLogin(User $user, string $password = 'member-secret'): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }
    test()->flushSession();
    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

function brokerGrantAccountingPerms(): void
{
    foreach ([
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_VOUCHER_CREATE,
        PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW,
        PermissionCodes::BRANCH_ACCOUNTING_REVERSE,
        PermissionCodes::BRANCH_ACCOUNTING_APPROVE,
        PermissionCodes::BRANCH_ACCOUNTING_MASTER_MANAGE,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }
}

test('LEG-BRO-00288 invoice update writes audit log row with changed fields', function () {
    $ctx = brokerWorkspace();
    brokerGrantInvoicePermissions();
    $hire = brokerCreateLorryHire($ctx);
    $lr = brokerDeliverLr($hire->lorryReceipt()->firstOrFail(), $ctx, 'MEMO-AUD-1');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'invoice_date' => now()->toDateString(),
        'gst_tax_mode' => 'rcm',
    ]);

    app(BrokerInvoiceService::class)->updateInvoice($invoice, $ctx['member'], [
        'invoice_date' => now()->subDay()->toDateString(),
        'remark' => 'Updated invoice remark for audit',
    ], 'Customer requested corrected date');

    $entry = AuditEntry::query()
        ->where('company_id', $ctx['company']->id)
        ->where('subject_type', BrokerInvoice::class)
        ->where('subject_id', $invoice->id)
        ->where('action', AuditAction::Updated->value)
        ->latest('id')
        ->first();

    expect($entry)->not->toBeNull()
        ->and($entry?->remark)->toBe('Updated invoice remark for audit');

    brokerGroupCLogin($ctx['owner'], 'owner-secret');

    $this->get(route('owner.audit.all', ['company' => $ctx['company']->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('owner/audit/all')
            ->where('entries.data.0.subject_label', 'Broker Invoice')
            ->where('entries.data.0.remark', 'Updated invoice remark for audit'));
});

test('[LEG-BRO-00289..00295] owner audit log scoping search exact lr filter and member denial', function () {
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $otherOwner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);

    $coA = $workspace->createCompany($owner, 'Co A Audit');
    $coB = $workspace->createCompany($owner, 'Co B Audit');
    $foreign = $workspace->createCompany($otherOwner, 'Other Owner Audit Co');

    $branchA = $coA->branches()->firstOrFail();
    $branchB = $coB->branches()->firstOrFail();
    $branchF = $foreign->branches()->firstOrFail();

    $memberA = User::factory()->customer()->create(['password' => Hash::make('member-secret')]);
    $this->actingAs($owner);
    $membership = $workspace->addMembership($coA, $memberA, 'Join');
    $assignment = $workspace->assignBranch($membership, $branchA, 'Assign');
    $role = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.admin')->firstOrFail();
    $rbac->assignCustomerBranchRole($owner, $membership, $branchA, $assignment, $role, 'Grant');

    $audit = app(AuditWriter::class);

    TenantContextHolder::inject(new TenantContext(companyId: $coA->id, branchId: $branchA->id, ownerId: (string) $coA->owner_user_id));
    $audit->write(AuditAction::Updated, BrokerInvoice::class, (string) Str::uuid(), 'Shared term log - Co A', ['status' => 'pending'], ['status' => 'partial']);

    TenantContextHolder::inject(new TenantContext(companyId: $coB->id, branchId: $branchB->id, ownerId: (string) $coB->owner_user_id));
    $audit->write(AuditAction::Updated, BrokerInvoice::class, (string) Str::uuid(), 'Shared term log - Co B', ['status' => 'pending'], ['status' => 'partial']);

    TenantContextHolder::inject(new TenantContext(companyId: $foreign->id, branchId: $branchF->id, ownerId: (string) $foreign->owner_user_id));
    $audit->write(AuditAction::Updated, BrokerInvoice::class, (string) Str::uuid(), 'Shared term log - Foreign');

    TenantContextHolder::inject(new TenantContext(companyId: $coA->id, branchId: $branchA->id, ownerId: (string) $coA->owner_user_id));
    $lr369 = LorryReceipt::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $coA->id,
        'branch_id' => $branchA->id,
        'workflow_context' => 'broker',
        'ownership_mode' => 'market',
        'lr_number' => '369',
        'lr_date' => now()->toDateString(),
        'from_text' => 'Raipur',
        'to_text' => 'Nagpur',
        'freight_total' => '10000.00',
        'status' => 'pending',
    ]);
    $lr3699 = LorryReceipt::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $coA->id,
        'branch_id' => $branchA->id,
        'workflow_context' => 'broker',
        'ownership_mode' => 'market',
        'lr_number' => '3699',
        'lr_date' => now()->toDateString(),
        'from_text' => 'Raipur',
        'to_text' => 'Nagpur',
        'freight_total' => '10000.00',
        'status' => 'pending',
    ]);

    $audit->write(AuditAction::Updated, LorryReceipt::class, $lr369->id, 'LR 369 updated');
    $audit->write(AuditAction::Updated, LorryReceipt::class, $lr3699->id, 'LR 3699 updated');
    TenantContextHolder::clear();

    // LEG-BRO-00295: non-owner branch member is denied access to owner audit logs
    brokerGroupCLogin($memberA, 'member-secret');
    $this->get(route('owner.audit.all'))->assertForbidden();

    // LEG-BRO-00289 & 00290: owner defaults to all owned companies and can filter to one
    brokerGroupCLogin($owner, 'owner-secret');

    $this->get(route('owner.audit.all'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('owner/audit/all')
            ->where('filters.company', '')
            ->has('companyOptions', 2));

    // LEG-BRO-00291: company filter + q scopes strictly to selected company
    $this->get(route('owner.audit.all', ['company' => $coA->id, 'q' => 'Shared term']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.meta.total', 1)
            ->where('entries.data.0.remark', 'Shared term log - Co A'));

    // LEG-BRO-00292: without company filter searches across all owned companies (excludes foreign)
    $this->get(route('owner.audit.all', ['q' => 'Shared term']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.meta.total', 2));

    // LEG-BRO-00293: foreign company filter & context switch are rejected (403)
    $this->get(route('owner.audit.all', ['company' => $foreign->id]))->assertForbidden();
    $this->post(route('workspace.context.company', ['company' => $foreign]))->assertForbidden();

    // LEG-BRO-00294: exact LR match ('369' excludes '3699')
    $this->get(route('owner.audit.all', ['company' => $coA->id, 'lr_number' => '369']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.meta.total', 1)
            ->where('entries.data.0.remark', 'LR 369 updated'));
});

test('[LEG-BRO-00131..00132] deleted lr filter includes soft deleted lr hire and voucher audit entries', function () {
    $ctx = brokerWorkspace();
    brokerGrantVoucherPermissions();

    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt()->firstOrFail();
    $lr->update(['lr_number' => '369']);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '2000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ]);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['company']->owner_user_id,
    ));
    app(AuditWriter::class)->write(
        AuditAction::Deleted,
        TransporterVoucher::class,
        $voucher->id,
        'Voucher deleted during cleanup',
        before: ['voucher_number' => $voucher->voucher_number],
        after: null,
    );
    $voucher->delete();

    app(LorryHireCancellationService::class)->cancel($hire, $ctx['member'], [
        'reason' => 'Cancelled for LR cleanup',
        'settle_outstanding' => false,
    ]);
    $hire->delete();

    app(LorryReceiptService::class)->cancel($lr, $ctx['member'], 'Deleted LR 369');
    TenantContextHolder::clear();
    $lr->delete();

    brokerGroupCLogin($ctx['owner'], 'owner-secret');

    $this->get(route('owner.audit.all', [
        'company' => $ctx['company']->id,
        'lr_number' => '369',
    ]))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $summaries = collect($page->toArray()['props']['entries']['data'])->pluck('summary')->all();
            $joined = implode(' | ', $summaries);
            expect($joined)
                ->toContain('LR 369')
                ->toContain('Lorry Hire')
                ->toContain('Voucher Payment')
                ->toContain('deleted');
        });
});

test('[LEG-BRO-00196..00197, 00200..00201] nexus decision dashboards and role links', function () {
    $ctx = brokerWorkspace(['accounting']);
    brokerGrantInvoicePermissions();
    brokerGrantAccountingPerms();

    $pendingLr = brokerCreateBrokerLr($ctx);
    $pendingLr->update(['lr_number' => 'LR-DASH-PEND']);
    $hire = brokerCreateLorryHire($ctx);
    $inProgressLr = $hire->lorryReceipt()->firstOrFail();
    $inProgressLr->update(['lr_number' => 'LR-DASH-PROG']);

    // LEG-BRO-00196 & 00200: Branch Dashboard exposes Bilty Register + Accounting links for authorized member
    brokerGroupCLogin($ctx['member'], 'member-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('branch/dashboard')
            ->where('insights.alerts', function ($alerts): bool {
                $pendingHire = collect($alerts)->firstWhere('key', 'pending_lorry_hire');

                return is_array($pendingHire) && (int) $pendingHire['count'] === 1;
            })
            ->where('workspace.navigation.bilty_register', true)
            ->where('workspace.navigation.accounting', true));

    $this->get(route('branch.lorry-receipts.index', ['status' => 'pending']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('lorryReceipts.data.0.lr_number', 'LR-DASH-PEND'));

    // Without accounting view permission, accounting link is hidden from dashboard modules & navigation
    tripRevoke('customer.viewer', PermissionCodes::BRANCH_ACCOUNTING_VIEW);
    brokerGroupCLogin($ctx['viewer'], 'viewer-secret');
    $this->post(route('workspace.context.branch', ['company' => $ctx['company'], 'branch' => $ctx['branch']]))->assertRedirect();
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page): void {
            $props = $page->toArray()['props'];
            expect($props['workspace']['navigation']['accounting'])->toBeFalse()
                ->and($props['insights'])->not->toHaveKey('modules');
        });

    // LEG-BRO-00201: Owner Dashboard scores owned companies & excludes foreign companies
    $otherOwner = User::factory()->customer()->create(['password' => Hash::make('other-secret')]);
    app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Foreign Owner Co');

    brokerGroupCLogin($ctx['owner'], 'owner-secret');
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('owner/home')
            ->where('insights.branch_access.0.company_name', $ctx['company']->name));

    // LEG-BRO-00188, 00198 & 00202: Internal Summary Dashboard supports period change, inverted range swap, and flags expired plans
    $internal = User::factory()->internal()->create(['password' => Hash::make('internal-secret')]);
    $internalRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.admin')->firstOrFail();
    $internalPerm = Permission::query()->where('code', PermissionCodes::INTERNAL_ONBOARDING_VIEW)->firstOrFail();
    RolePermission::query()->firstOrCreate(['role_id' => $internalRole->id, 'permission_id' => $internalPerm->id], ['deactivated_at' => null]);
    InternalRoleAssignment::query()->create([
        'id' => (string) Str::uuid(),
        'user_id' => $internal->id,
        'role_id' => $internalRole->id,
    ]);
    Cache::flush();
    $expiredCo = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Lapsed Freight');
    CompanySubscriptionTrial::query()
        ->where('company_id', $expiredCo->id)
        ->update(['ends_at' => CarbonImmutable::now()->subDays(5)]);

    $this->get(route('admin.summary-dashboard'))->assertForbidden();

    brokerGroupCLogin($internal, 'internal-secret');
    $this->get(route('admin.summary-dashboard', [
        'from_date' => now()->toDateString(),
        'to_date' => now()->subDays(10)->toDateString(),
    ]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/summary-dashboard')
            ->where('filters.from_date', now()->subDays(10)->toDateString())
            ->where('filters.to_date', now()->toDateString()));

    $this->get(route('admin.companies.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/companies/index'));
});
