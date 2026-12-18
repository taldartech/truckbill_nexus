<?php

use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Accounting\Tally\TallySpreadsheetSanitizer;
use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Broker\Voucher\VoucherPayoutExportService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Company\OwnerBranchAdministrationService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Partload\Reports\PartloadInTransitService;
use App\Domains\Partload\Reports\PartloadPendingLoadingService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\User;
use App\Support\Export\SpreadsheetFormulaSanitizer;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';
require_once dirname(__DIR__, 2).'/Support/BrokerLorryHireHelpers.php';
require_once dirname(__DIR__, 2).'/Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function secNoFreightMemberForPartload(array $ctx): User
{
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $user = User::factory()->customer()->create(['password' => Hash::make('sec-no-freight')]);
    $membership = $workspace->addMembership($ctx['company'], $user, 'No-freight Partload user');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign Partload branch');

    $role = Role::query()
        ->where('slug', 'customer.operator_no_freight')
        ->where('domain', PermissionDomain::Customer->value)
        ->firstOrFail();

    $rbac->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        $role,
        'Assign operator_no_freight role',
    );

    tripGrantMany('customer.operator_no_freight', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::PARTLOAD_CHALLAN_VIEW,
        PermissionCodes::PARTLOAD_CHALLAN_CREATE,
        PermissionCodes::PARTLOAD_DR_VIEW,
        PermissionCodes::PARTLOAD_DR_CREATE,
        PermissionCodes::PARTLOAD_DR_EDIT,
    ]);

    return $user;
}

function secBranchHttpAs(User $user, Company $company, Branch $branch): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($company, $branch);
}

test('SEC-001: partload challan, main challan, delivery receipt, pending loading, and in-transit redact freight amounts for no-freight roles', function (): void {
    $ctx = partloadWorkspace();
    partloadGrantPermissions();

    $pendingBilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challanBilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $dispatchedBilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $drBilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $drInwardLine = partloadDeliveryInwardLine($ctx, $drBilty);
    $extraBilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    $challans = app(PartloadChallanService::class);

    $draftChallan = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$challanBilty->id],
        'truck_freight' => '1800.00',
        'labour_charge' => '120.00',
        'dispatch' => false,
    ]);

    $dispatchedChallan = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$dispatchedBilty->id],
        'truck_freight' => '2100.00',
        'dispatch' => true,
    ]);

    $mainChallan = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$dispatchedChallan->id],
        'truck_freight' => '2500.00',
        'dispatch' => false,
    ]);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Counter Cash',
        'is_active' => true,
    ]);

    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $drBilty->id,
        'partload_inward_line_id' => $drInwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $bank->id,
        'freight' => '1500.00',
        'handling_charge' => '100.00',
        'delivery_charge' => '50.00',
        'gst_on' => 'total_charge',
        'gst_pay_by' => 'Consignee',
    ]);

    $noFreight = secNoFreightMemberForPartload($ctx);
    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);

    // Pending Loading Service & Controller
    $pendingSnapshot = app(PartloadPendingLoadingService::class)->snapshot($ctx['company'], $ctx['branch'], $noFreight);
    expect($pendingSnapshot['totals']['count'])->toBe(2)
        ->and($pendingSnapshot['totals']['freight_total'])->toBeNull()
        ->and($pendingSnapshot['rows'][0]['freight_total'])->toBeNull();

    $this->get(route('branch.partload.pending-loading.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('totals.freight_total', null)
            ->where('rows.0.freight_total', null));

    // In-Transit Service & Controller
    $inTransitSnapshot = app(PartloadInTransitService::class)->snapshot($ctx['company'], $ctx['branch'], $noFreight);
    expect($inTransitSnapshot['totals']['count'])->toBe(1)
        ->and($inTransitSnapshot['totals']['amount'])->toBeNull()
        ->and($inTransitSnapshot['rows'][0]['id'])->toBe($dispatchedChallan->id)
        ->and($inTransitSnapshot['rows'][0]['total_amount'])->toBeNull();

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.in-transit.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('totals.amount', null)
            ->where('rows.0.total_amount', null));

    // Challan index, create, show, print
    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.challans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('challans.data.0.total_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.challans.create'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('eligibleBilties.0.freight_total', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.challans.show', $dispatchedChallan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('challan.truck_freight', null)
            ->where('challan.to_pay_amount', null)
            ->where('challan.total_amount', null)
            ->where('challan.lines.0.freight_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.challans.print', $dispatchedChallan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('challan.truck_freight', null)
            ->where('challan.total_amount', null)
            ->where('challan.lines.0.freight_amount', null));

    // Main Challan index, create, edit, show, print
    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.main-challans.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('mainChallans.data.0.total_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.main-challans.edit', $mainChallan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('mainChallan.truck_freight', null)
            ->where('eligibleChallans.0.to_pay_amount', null)
            ->where('eligibleChallans.0.total_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.main-challans.show', $mainChallan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('mainChallan.truck_freight', null)
            ->where('mainChallan.total_amount', null)
            ->where('mainChallan.lines.0.to_pay_amount', null)
            ->where('mainChallan.lines.0.paid_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.main-challans.print', $mainChallan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('mainChallan.truck_freight', null)
            ->where('mainChallan.total_amount', null)
            ->missing('mainChallan.net_settlement_amount')
            ->missing('mainChallan.dr_cr_label'));

    // Delivery Receipt index, create, grLookup, show, edit, print
    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.delivery-receipts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('deliveryReceipts.data.0.final_amount', null));

    $extraInwardLine = partloadDeliveryInwardLine($ctx, $extraBilty);
    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.delivery-receipts.create', ['lorry_receipt_id' => $extraBilty->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('lorryReceipt.freight_total', null)
            ->where('gr_sources.0.freight', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->getJson(route('branch.partload.delivery-receipts.gr-lookup', ['key' => 'inward:'.$extraInwardLine->id]))
        ->assertOk()
        ->assertJsonPath('data.freight', null)
        ->assertJsonPath('data.handling_charge', null);

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.delivery-receipts.show', $dr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('deliveryReceipt.freight', null)
            ->where('deliveryReceipt.final_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.delivery-receipts.edit', $dr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('deliveryReceipt.freight', null)
            ->where('deliveryReceipt.final_amount', null));

    secBranchHttpAs($noFreight, $ctx['company'], $ctx['branch']);
    $this->get(route('branch.partload.delivery-receipts.print', $dr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('deliveryReceipt.freight', null)
            ->where('deliveryReceipt.final_amount', null));
});

test('SEC-002: spreadsheet formula sanitizer neutralizes CWE-1236 payloads and blocks no-freight payout export', function (): void {
    expect(SpreadsheetFormulaSanitizer::neutralize('=cmd|"/C calc"!A0'))->toBe("'=cmd|\"/C calc\"!A0")
        ->and(SpreadsheetFormulaSanitizer::neutralize('   +SUM(A1:A5)'))->toBe("'   +SUM(A1:A5)")
        ->and(SpreadsheetFormulaSanitizer::neutralize('@HYPERLINK("https://evil.test")'))->toBe("'@HYPERLINK(\"https://evil.test\")")
        ->and(SpreadsheetFormulaSanitizer::neutralize("\t=1+1"))->toBe("'\t=1+1")
        ->and(SpreadsheetFormulaSanitizer::neutralize('-1500.25'))->toBe('-1500.25')
        ->and(SpreadsheetFormulaSanitizer::neutralize('-1+1'))->toBe("'-1+1")
        ->and(TallySpreadsheetSanitizer::cellString('=2+2'))->toBe("'=2+2");

    $exporter = new AccountingReportExporter;
    $streamed = $exporter->download([
        'title' => '=TitleFormula',
        'company' => 'Demo Co',
        'period' => '2026-04-01 to 2026-04-30',
        'columns' => [
            ['key' => 'party', 'label' => '=Header', 'numeric' => false],
            ['key' => 'amount', 'label' => 'Amount', 'numeric' => true],
        ],
        'rows' => [
            ['party' => '@PartyName', 'amount' => '-500.00'],
            ['party' => '+Formula()', 'amount' => '100.00'],
        ],
        'totals' => [
            ['label' => 'Total', 'values' => ['amount' => '-400.00']],
        ],
    ], 'csv', 'ledger_summary');

    ob_start();
    $streamed->sendContent();
    $csv = (string) ob_get_clean();

    expect($csv)->toContain("'=TitleFormula")
        ->and($csv)->toContain("'=Header")
        ->and($csv)->toContain("'@PartyName")
        ->and($csv)->toContain("'+Formula()")
        ->and($csv)->toContain('-500.00');

    // Broker payout export: sanitize formula cells + reject No-Freight actors
    brokerGrantVoucherPermissions();
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'bank',
        'name' => '=BankFormula()',
        'bank_name' => 'HDFC',
        'account_number' => '123456789012',
        'ifsc' => 'HDFC0001234',
        'is_active' => true,
    ]);

    app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $bank->id,
        'remark' => '+cmd|"/C calc"!A0',
    ]);

    $payoutResponse = app(VoucherPayoutExportService::class)->streamCsv($ctx['company'], $ctx['branch'], $ctx['member']);
    ob_start();
    $payoutResponse->sendContent();
    $payoutCsv = (string) ob_get_clean();

    expect($payoutCsv)->toContain("'+cmd|")
        ->and($payoutCsv)->not->toContain(',+cmd|');

    // No-Freight role must be rejected by payout export
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);
    $noFreight = User::factory()->customer()->create(['password' => Hash::make('sec-payout')]);
    $membership = $workspace->addMembership($ctx['company'], $noFreight, 'Join no freight');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign branch');
    $role = Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail();
    $rbac->assignCustomerBranchRole($ctx['owner'], $membership, $ctx['branch'], $assignment, $role, 'No-freight viewer');
    tripGrant('customer.viewer_no_freight', PermissionCodes::BROKER_VOUCHER_VIEW);

    expect(fn () => app(VoucherPayoutExportService::class)->streamCsv($ctx['company'], $ctx['branch'], $noFreight))
        ->toThrow(BrokerAuthorizationException::class);
});

test('SEC-003: EnforceWebSessionPolicy never allows test-claim bypass outside testing environment', function (): void {
    $ctx = partloadWorkspace();
    $user = $ctx['owner'];

    CustomerWebSession::query()->where('user_id', $user->id)->delete();

    config(['auth.customer_session_test_claim' => true]);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $middleware = app(EnforceWebSessionPolicy::class);
        $request = Request::create('/owner/companies', 'GET');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn (): User => $user);

        $response = $middleware->handle($request, fn () => response('OK'));

        expect($response->getStatusCode())->toBe(302)
            ->and(CustomerWebSession::query()->where('user_id', $user->id)->exists())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('SEC-004: cross-branch document attachments, unsubscribed modules, loading report lookup, and consent endpoint enforce strict isolation', function (): void {
    $ctx = partloadWorkspace();
    partloadGrantPermissions();

    $branchB = app(OwnerBranchAdministrationService::class)->createBranch(
        actor: $ctx['owner'],
        company: $ctx['company'],
        name: 'Branch B Isolated',
        attributes: [
            'code' => 'BRB1',
            'city' => 'Pune',
            'state' => 'MH',
            'address' => 'Plot 2',
            'contact_number' => '9898989898',
            'gst_mode' => BranchGstMode::InheritCompany->value,
        ],
    );

    $memberMembership = $ctx['company']->memberships()->where('user_id', $ctx['member']->id)->firstOrFail();
    $branchBAssignment = app(CompanyWorkspaceService::class)->assignBranch(
        $memberMembership,
        $branchB,
        'Allow member in Branch B too',
    );
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $memberMembership,
        $branchB,
        $branchBAssignment,
        Role::query()->where('slug', 'customer.admin')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant admin in Branch B too',
    );

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    TenantContextHolder::inject(new TenantContext(
        companyId: $ctx['company']->id,
        branchId: $ctx['branch']->id,
        ownerId: (string) $ctx['owner']->id,
        isInternal: false,
        isOwnerScope: false,
    ));

    tripGrantMany('customer.admin', [
        PermissionCodes::LR_EDIT,
    ]);

    $attachment = app(DocumentAttachmentService::class)->uploadAndAttach(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: $ctx['branch'],
        parentType: 'lorry_receipt',
        parentId: $lr->id,
        upload: UploadedFile::fake()->create('pod.pdf', 10, 'application/pdf'),
        documentType: DocumentTypeCatalog::POD,
    );

    TenantContextHolder::clear();

    // Acting from Branch B must NOT download or delete Branch A attachment
    secBranchHttpAs($ctx['member'], $ctx['company'], $branchB);
    $this->get(route('branch.documents.download', $attachment))->assertNotFound();

    secBranchHttpAs($ctx['member'], $ctx['company'], $branchB);
    $this->delete(route('branch.documents.destroy', $attachment))->assertNotFound();

    // Loading report print must reject LR from another branch (Branch A LR requested in Branch B)
    secBranchHttpAs($ctx['member'], $ctx['company'], $branchB);
    $this->post(route('branch.partload.loading-reports.print'), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_name' => 'Test Driver',
        'date' => tripCompanyToday($ctx),
        'details' => [['lorry_receipt_id' => $lr->id]],
    ])->assertSessionHasErrors('details');

    // Consent endpoint must reject unsupported subject_type, confidential subjects, and cross-company/branch IDs
    secBranchHttpAs($ctx['member'], $ctx['company'], $ctx['branch']);
    $this->post(route('branch.communications.consent'), [
        'subject_type' => 'arbitrary_unknown_type',
        'subject_id' => $lr->id,
        'channel' => 'whatsapp',
    ])->assertForbidden();

    secBranchHttpAs($ctx['member'], $ctx['company'], $ctx['branch']);
    $this->post(route('branch.communications.consent'), [
        'subject_type' => 'accounting_voucher',
        'subject_id' => $lr->id,
        'channel' => 'whatsapp',
    ])->assertSessionHasErrors('subject_type');

    $otherParty = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: ['name' => 'Consent Target Party', 'contact_number' => '9811112233', 'state' => 'MH', 'city' => 'Mumbai'],
        roles: [['role' => PartyRoleType::Customer->value]],
    );

    // Valid party consent succeeds
    secBranchHttpAs($ctx['member'], $ctx['company'], $ctx['branch']);
    $this->post(route('branch.communications.consent'), [
        'subject_type' => 'party',
        'subject_id' => $otherParty->id,
        'channel' => 'whatsapp',
    ])->assertRedirect();

    // Cross-company party consent returns 404
    $otherCtx = tripWorkspace([SubscriptionModule::Partload->value]);
    $foreignParty = app(PartyService::class)->create(
        actor: $otherCtx['owner'],
        company: $otherCtx['company'],
        branch: null,
        attributes: ['name' => 'Foreign Party', 'contact_number' => '9811112244', 'state' => 'MH', 'city' => 'Pune'],
        roles: [['role' => PartyRoleType::Customer->value]],
    );

    secBranchHttpAs($ctx['member'], $ctx['company'], $ctx['branch']);
    $this->post(route('branch.communications.consent'), [
        'subject_type' => 'party',
        'subject_id' => $foreignParty->id,
        'channel' => 'whatsapp',
    ])->assertNotFound();

    // Shared /documents route rejects parent types belonging to unsubscribed modules
    secBranchHttpAs($ctx['member'], $ctx['company'], $ctx['branch']);
    $this->get(route('branch.documents.index', ['parentType' => 'trip', 'parentId' => $lr->id]))
        ->assertForbidden();
});

test('SEC-005: OwnerGlobalPanelService search works cleanly across PostgreSQL and MySQL without ilike syntax failures', function (): void {
    $ctx = partloadWorkspace();
    $panel = app(OwnerGlobalPanelService::class);

    $companies = $panel->paginateOwnedCompanies($ctx['owner'], search: $ctx['company']->name);
    expect($companies->total())->toBe(1);

    $users = $panel->paginateOwnedMemberships($ctx['owner'], search: $ctx['member']->name);
    expect($users->total())->toBeGreaterThanOrEqual(1);

    $branches = $panel->paginateOwnedBranches($ctx['owner'], search: $ctx['branch']->name);
    expect($branches->total())->toBe(1);

    // Wildcard characters must be safely escaped rather than matching unrelated records
    $escapedCheck = $panel->paginateOwnedCompanies($ctx['owner'], search: '%%%_nonexistent_%%%');
    expect($escapedCheck->total())->toBe(0);
});
