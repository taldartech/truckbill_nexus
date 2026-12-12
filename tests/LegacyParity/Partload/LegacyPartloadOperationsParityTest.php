<?php

declare(strict_types=1);

use App\Domains\Accounting\AccountingActivationLifecycleService;
use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Auth\WebSessionService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\City;
use App\Models\Company;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\PartloadDeliveryReceipt;
use App\Models\Party;
use App\Models\State;
use App\Models\Station;
use App\Models\User;
use App\Support\Files\PrivateFileService;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\GstRateSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/PartloadHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    config(['auth.customer_session_test_claim' => true]);
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    (new GstRateSeeder)->run();
    partloadGrantPermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::PARTLOAD_DR_EDIT,
        PermissionCodes::PARTLOAD_DR_DELETE,
        PermissionCodes::PARTLOAD_CHALLAN_VIEW,
        PermissionCodes::PARTLOAD_CHALLAN_CREATE,
        PermissionCodes::PARTLOAD_INWARD_VIEW,
        PermissionCodes::PARTLOAD_INWARD_CREATE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
    ]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function parOpsActAsBranch(array $ctx, User $actor): void
{
    partloadActAsBranch($ctx, $actor);
}

function parOpsActAsOwner(array $ctx): void
{
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    test()->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($ctx['company']);
}

function parOpsNoPermMember(array $ctx): User
{
    return rbacCustomBranchPersona($ctx, 'customer.restricted.'.Str::lower(Str::random(4)), 'Restricted', []);
}

function parOpsBiltyPayload(array $ctx, array $overrides = []): array
{
    return array_merge([
        'workflow_context' => LrWorkflowContext::Partload->value,
        'number_mode' => 'manual',
        'lr_number' => 'PAR-'.Str::upper(Str::random(6)),
        'lr_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'gst_liability_by' => 'Consignee',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Motorcycle Tyre',
            'package_count' => 10,
            'actual_weight' => 250,
            'charged_weight' => 250,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1500,
            'goods_value' => 15000,
        ]],
    ], $overrides);
}

function parOpsEnableAccounting(array $ctx): BankCashAccount
{
    tripActivatePaidModules($ctx['owner'], $ctx['company'], ['partload'], addonCodes: ['accounting']);
    app(AccountingActivationLifecycleService::class)->activateCutover($ctx['company']->fresh(), $ctx['owner'], null, $ctx['branch']);
    app(AccountingPeriodService::class)->ensureCurrentFinancialYear($ctx['company']);

    return BankCashAccount::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Main Cash Drawer',
        'is_active' => true,
    ]);
}

/**
 * @return array{state: State, city: City}
 */
function parOpsGeo(): array
{
    $state = State::query()->firstOrCreate(
        ['code' => 'MH'],
        [
            'id' => (string) Str::uuid(),
            'name' => 'Maharashtra',
            'gst_code' => '27',
            'country_code' => 'IN',
            'is_active' => true,
        ],
    );

    $city = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name' => 'Mumbai'],
        [
            'id' => (string) Str::uuid(),
            'is_active' => true,
        ],
    );

    return ['state' => $state, 'city' => $city];
}

function parOpsConfigureGstBranch(Company $company, Branch $branch, int $ratePercent, string $exemptionLimit = '0.00'): void
{
    $rate = GstRate::query()->where('rate_percent', number_format($ratePercent, 3, '.', ''))->firstOrFail();

    $company->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '23AGIPD3853A1Z1',
        'gst_rate_id' => $rate->id,
        'gst_rate_snapshot' => $rate->toSnapshot(),
        'gst_exemption_limit' => $exemptionLimit,
    ])->save();

    $branch->forceFill([
        'gst_mode' => 'independent',
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '23AGIPD3853A1Z1',
        'gst_rate_id' => $rate->id,
        'gst_rate_snapshot' => $rate->toSnapshot(),
        'gst_exemption_limit' => $exemptionLimit,
    ])->save();
}

// =========================================================================
// Unit Print Config Behavior (LEG-PAR-01034 .. LEG-PAR-01040)
// =========================================================================

test('LEG-PAR-01034 shouldShowAmount respects basis of booking toggle', function (): void {
    expect(BiltyPrintConfig::shouldShowAmount([
        'show_amount_by_bob' => ['to_pay' => true, 'paid' => false, 'tbb' => false, 'foc' => false],
    ], PartloadFreightPaymentTerm::ToPay))->toBeTrue();

    expect(BiltyPrintConfig::shouldShowAmount([
        'show_amount_by_bob' => ['to_pay' => false, 'paid' => true, 'tbb' => false, 'foc' => false],
    ], PartloadFreightPaymentTerm::ToPay))->toBeFalse();
});

test('LEG-PAR-01035 tbb amount can be shown when enabled in settings', function (): void {
    expect(BiltyPrintConfig::shouldShowAmount([
        'show_amount_by_bob' => ['to_pay' => false, 'paid' => false, 'tbb' => true, 'foc' => false],
    ], PartloadFreightPaymentTerm::ToBeBilled))->toBeTrue();
});

test('LEG-PAR-01036 unknown payment type defaults safely', function (): void {
    expect(BiltyPrintConfig::paymentTypeToBobKey('Unknown'))->toBeNull()
        ->and(BiltyPrintConfig::paymentStampLabel(null, 'Unknown'))->toBe('');
});

test('LEG-PAR-01037 legacy show_amount true migrates to bob toggles', function (): void {
    $resolved = BiltyPrintConfig::normalizeConfig([
        'show_amount' => true,
        'copies' => ['consignor' => true],
    ]);

    expect($resolved['show_amount_by_bob']['to_pay'])->toBeTrue()
        ->and($resolved['show_amount_by_bob']['paid'])->toBeTrue()
        ->and($resolved['show_amount_by_bob']['tbb'])->toBeTrue()
        ->and($resolved['show_amount_by_bob']['foc'])->toBeTrue();
});

test('LEG-PAR-01038 legacy show_amount false migrates to all bob disabled', function (): void {
    $resolved = BiltyPrintConfig::normalizeConfig([
        'show_amount' => false,
        'copies' => ['consignee' => true],
    ]);

    foreach (BiltyPrintConfig::BOB_KEYS as $bob) {
        expect($resolved['show_amount_by_bob'][$bob])->toBeFalse();
    }
});

test('LEG-PAR-01039 payment stamp label matches sample wording', function (): void {
    expect(BiltyPrintConfig::paymentStampLabel(null, PartloadFreightPaymentTerm::ToBeBilled))->toBe('TBB')
        ->and(BiltyPrintConfig::paymentStampLabel(['show_amount_by_bob' => ['to_pay' => true]], PartloadFreightPaymentTerm::ToPay))->toBe('TO PAY')
        ->and(BiltyPrintConfig::paymentStampLabel(null, PartloadFreightPaymentTerm::Paid))->toBe('PAID')
        ->and(BiltyPrintConfig::paymentStampLabel(null, PartloadFreightPaymentTerm::Foc))->toBe('FOC');
});

test('LEG-PAR-01040 copiesToPrint uses branch settings and payment type', function (): void {
    $copies = BiltyPrintConfig::copiesToPrint([
        'copies' => ['consignor' => true, 'consignee' => false, 'driver' => false, 'office' => false],
        'show_amount_by_bob' => ['to_pay' => true, 'paid' => false, 'tbb' => false, 'foc' => false],
    ], PartloadFreightPaymentTerm::ToPay);

    expect($copies)->toHaveCount(1)
        ->and($copies[0]['key'])->toBe('consignor')
        ->and($copies[0]['label'])->toBe('Consignor Copy')
        ->and($copies[0]['show_amount'])->toBeTrue()
        ->and($copies[0]['payment_stamp'])->toBe('TO PAY');
});

// =========================================================================
// Bilty Print View & Multi-Copy / Logo / EWB (LEG-PAR-01120 .. LEG-PAR-01125)
// =========================================================================

test('LEG-PAR-01120 bilty print renders company logo and branch tax payload', function (): void {
    Storage::fake('private_files');
    $ctx = partloadWorkspace();
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 18, '0.00');

    $stored = app(PrivateFileService::class)->storeCompanyImage(
        UploadedFile::fake()->image('logo.png', 160, 60),
        $ctx['company']->id,
    );
    $ctx['company']->forceFill(['logo_file_id' => $stored->id])->save();
    $ctx['branch']->forceFill([
        'bilty_print_config' => [
            'copies' => ['consignor' => true, 'consignee' => false, 'driver' => false, 'office' => false],
            'show_amount_by_bob' => ['to_pay' => true, 'paid' => true, 'tbb' => true, 'foc' => true],
        ],
    ])->save();

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/print')
            ->where('company.name', $ctx['company']->name)
            ->where('company.logo_url', route('branch.company.logo', absolute: false))
            ->where('lorryReceipt.lr_number', $lr->lr_number)
            ->where('copies.0.show_amount', true)
            ->where('copies.0.payment_stamp', 'TO PAY')
        );

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.company.logo'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('LEG-PAR-01121 hidden amount copies show TBB instead of TO PAY stamp', function (): void {
    $ctx = partloadWorkspace();
    $ctx['branch']->forceFill([
        'bilty_print_config' => [
            'copies' => ['consignor' => false, 'consignee' => false, 'driver' => true, 'office' => false],
            'show_amount_by_bob' => ['to_pay' => false, 'paid' => false, 'tbb' => false, 'foc' => false],
        ],
    ])->save();

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('copies.0.key', 'driver')
            ->where('copies.0.show_amount', false)
            ->where('copies.0.payment_stamp', 'TBB')
        );
});

test('LEG-PAR-01122 tbb print with amounts hidden shows TBB label', function (): void {
    $ctx = partloadWorkspace();
    $ctx['branch']->forceFill([
        'bilty_print_config' => [
            'copies' => ['consignor' => false, 'consignee' => false, 'driver' => true, 'office' => false],
            'show_amount_by_bob' => ['to_pay' => false, 'paid' => false, 'tbb' => false, 'foc' => false],
        ],
    ])->save();

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('copies.0.show_amount', false)
            ->where('copies.0.payment_stamp', 'TBB')
        );
});

test('LEG-PAR-01123 shown amount copies keep actual TO PAY stamp', function (): void {
    $ctx = partloadWorkspace();
    $ctx['branch']->forceFill([
        'bilty_print_config' => [
            'copies' => ['consignor' => true, 'consignee' => false, 'driver' => false, 'office' => false],
            'show_amount_by_bob' => ['to_pay' => true, 'paid' => true, 'tbb' => false, 'foc' => false],
        ],
    ])->save();

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('copies.0.show_amount', true)
            ->where('copies.0.payment_stamp', 'TO PAY')
        );
});

test('LEG-PAR-01124 tbb print with amounts enabled shows amounts and TBB stamp', function (): void {
    $ctx = partloadWorkspace();
    $ctx['branch']->forceFill([
        'bilty_print_config' => [
            'copies' => ['consignor' => true, 'consignee' => false, 'driver' => false, 'office' => false],
            'show_amount_by_bob' => ['to_pay' => true, 'paid' => true, 'tbb' => true, 'foc' => false],
        ],
    ])->save();

    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('copies.0.show_amount', true)
            ->where('copies.0.payment_stamp', 'TBB')
        );
});

test('LEG-PAR-01125 bilty print includes multiple eway bills with formatted expiry dates', function (): void {
    $ctx = partloadWorkspace();
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'eway_bills' => [
            ['ewb_number' => '111122223333', 'valid_until' => '2026-07-01'],
            ['ewb_number' => '444455556666', 'valid_until' => '2026-07-05'],
        ],
    ]));

    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('lorryReceipt.eway_bills', 2)
            ->where('lorryReceipt.eway_bills.0.ewb_number', '111122223333')
            ->where('lorryReceipt.eway_bills.0.valid_until_formatted', '01-Jul-2026')
            ->where('lorryReceipt.eway_bills.1.ewb_number', '444455556666')
            ->where('lorryReceipt.eway_bills.1.valid_until_formatted', '05-Jul-2026')
        );
});

// =========================================================================
// Bilty Charge Minimum Flexibility (LEG-PAR-01126 .. LEG-PAR-01129)
// =========================================================================

test('LEG-PAR-01126 bilty charge below party default is allowed on creation', function (): void {
    $ctx = partloadWorkspace();
    $ctx['customer']->forceFill(['default_bilty_charge' => '50.00'])->save();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'additional_charges' => [['description' => 'Bilty Charge', 'amount' => 25]],
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

test('LEG-PAR-01127 bilty charge equal to party default is allowed on creation', function (): void {
    $ctx = partloadWorkspace();
    $ctx['customer']->forceFill(['default_bilty_charge' => '50.00'])->save();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'additional_charges' => [['description' => 'Bilty Charge', 'amount' => 50]],
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

test('LEG-PAR-01128 bilty charge above party default is allowed on creation', function (): void {
    $ctx = partloadWorkspace();
    $ctx['customer']->forceFill(['default_bilty_charge' => '50.00'])->save();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'additional_charges' => [['description' => 'Bilty Charge', 'amount' => 75]],
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

test('LEG-PAR-01129 zero bilty charge is allowed when party default is set', function (): void {
    $ctx = partloadWorkspace();
    $ctx['customer']->forceFill(['default_bilty_charge' => '50.00'])->save();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'additional_charges' => [],
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

// =========================================================================
// Operational Show Pages & RBAC (LEG-PAR-01132, 01133, 01229, 01230, 01109, 01110, 01118, 01119, 01152, 01153, 01249, 01250)
// =========================================================================

test('LEG-PAR-01132 and LEG-PAR-01133 bilty show enforces view permission and renders payload', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.bilties.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/show')
            ->where('bilty.id', $lr->id)
            ->where('bilty.lr_number', $lr->lr_number)
            ->where('bilty.consignor_name', $ctx['customer']->name)
            ->where('bilty.from_station_name', $ctx['fromStation']->name)
            ->where('bilty.to_station_name', $ctx['toStation']->name)
            ->has('bilty.goods', 1)
        );

    $noPerm = parOpsNoPermMember($ctx);
    parOpsActAsBranch($ctx, $noPerm);
    $this->get(route('branch.partload.bilties.show', $lr))->assertForbidden();
});

test('LEG-PAR-01229 and LEG-PAR-01230 challan show enforces view permission and renders payload', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.challans.show', $challan))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/show')
            ->where('challan.id', $challan->id)
            ->where('challan.challan_number', $challan->challan_number)
            ->where('challan.from_station_name', $ctx['fromStation']->name)
            ->where('challan.to_station_name', $ctx['toStation']->name)
            ->where('challan.vehicle_registration', $ctx['vehicle']->registration_number)
            ->has('challan.lines', 1)
            ->where('challan.lines.0.lr_number', $lr->lr_number)
            ->where('challan.lines.0.consignee_name', $ctx['customer']->name)
        );

    parOpsActAsBranch($ctx, $ctx['viewer']);
    $this->get(route('branch.partload.challans.show', $challan))->assertForbidden();
});

test('LEG-PAR-01109 and LEG-PAR-01110 main challan show enforces view permission and renders payload', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'dispatch' => false,
    ]);
    $mainChallan = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 5000,
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.main-challans.show', $mainChallan))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/show')
            ->where('mainChallan.id', $mainChallan->id)
            ->where('mainChallan.main_challan_number', $mainChallan->main_challan_number)
            ->where('mainChallan.from_station_name', $ctx['fromStation']->name)
            ->where('mainChallan.to_station_name', $ctx['toStation']->name)
            ->where('mainChallan.vehicle_registration', $ctx['vehicle']->registration_number)
            ->has('mainChallan.lines', 1)
            ->where('mainChallan.lines.0.challan_number', $challan->challan_number)
        );

    parOpsActAsBranch($ctx, $ctx['viewer']);
    $this->get(route('branch.partload.main-challans.show', $mainChallan))->assertForbidden();
});

test('LEG-PAR-01118 and LEG-PAR-01119 inward register show enforces view permission and renders payload', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);
    $challan = partloadMoveChallanInProgress($ctx, $challan);
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [['lorry_receipt_id' => $lr->id, 'disposition' => PartloadInwardDisposition::Delivery->value]],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.inwards.show', $inward))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/show')
            ->where('inward.id', $inward->id)
            ->where('inward.inward_number', $inward->inward_number)
            ->where('inward.from_station_name', $ctx['fromStation']->name)
            ->where('inward.to_station_name', $ctx['toStation']->name)
            ->where('inward.vehicle_registration', $ctx['vehicle']->registration_number)
            ->has('inward.lines', 1)
            ->where('inward.lines.0.consignor_name', $ctx['customer']->name)
            ->where('inward.lines.0.consignee_name', $ctx['customer']->name)
            ->where('inward.lines.0.goods_type_name', $ctx['goodsType']->name)
        );

    parOpsActAsBranch($ctx, $ctx['viewer']);
    $this->get(route('branch.partload.inwards.show', $inward))->assertForbidden();
});

test('LEG-PAR-01152 and LEG-PAR-01153 delivery receipt show enforces view permission and renders payload', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'haste' => 'Handle with care',
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.delivery-receipts.show', $dr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/delivery-receipts/show')
            ->where('deliveryReceipt.id', $dr->id)
            ->where('deliveryReceipt.dr_number', $dr->dr_number)
            ->where('deliveryReceipt.consignee_name', $ctx['customer']->name)
            ->where('deliveryReceipt.due_from_name', $ctx['customer']->name)
            ->where('deliveryReceipt.haste', 'Handle with care')
            ->where('deliveryReceipt.lr.consignor_name', $ctx['customer']->name)
            ->where('deliveryReceipt.lr.from_station_name', $ctx['fromStation']->name)
            ->where('deliveryReceipt.lr.to_station_name', $ctx['toStation']->name)
            ->where('deliveryReceipt.lr.packages', 5)
        );

    parOpsActAsBranch($ctx, $ctx['viewer']);
    $this->get(route('branch.partload.delivery-receipts.show', $dr))->assertForbidden();
});

test('LEG-PAR-01249 and LEG-PAR-01250 partload invoice show enforces view permission and renders payload', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $lr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/show')
            ->where('invoice.id', $invoice->id)
            ->where('invoice.invoice_number', $invoice->invoice_number)
            ->where('invoice.billing_customer_name', $ctx['customer']->name)
            ->has('invoice.lines', 1)
            ->where('invoice.lines.0.lr_number', $lr->lr_number)
            ->where('invoice.lines.0.from_station_name', $ctx['fromStation']->name)
            ->where('invoice.lines.0.to_station_name', $ctx['toStation']->name)
        );

    $noPerm = parOpsNoPermMember($ctx);
    parOpsActAsBranch($ctx, $noPerm);
    $this->get(route('branch.broker.invoices.show', [$invoice]))->assertForbidden();
});

// =========================================================================
// Index Filters & Monthly Defaults (LEG-PAR-01154, 01155, 01158..01161, 01205)
// =========================================================================

test('LEG-PAR-01154 bilty index filters by search date range and parties', function (): void {
    $ctx = partloadWorkspace();
    $otherParty = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Other Consignor '.Str::random(4),
        'contact_number' => '9800077001',
        'state' => 'MH',
        'city' => 'Mumbai',
    ], [
        ['role' => PartyRoleType::Consignor->value],
        ['role' => PartyRoleType::Consignee->value],
    ], 'Other party');

    $match = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'lr_number' => 'BLT-100',
        'lr_date' => now()->toDateString(),
    ]));
    app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'lr_number' => 'BLT-200',
        'lr_date' => now()->subMonths(2)->toDateString(),
        'consignor_party_id' => $otherParty->id,
        'consignee_party_id' => $otherParty->id,
    ]));

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.bilties.index', [
        'q' => 'BLT-100',
        'from_date' => now()->startOfMonth()->toDateString(),
        'to_date' => now()->endOfMonth()->toDateString(),
        'consignor_party_id' => $match->consignor_party_id,
        'consignee_party_id' => $match->consignee_party_id,
    ]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/index')
            ->where('filters.q', 'BLT-100')
            ->where('filters.consignor_party_id', $match->consignor_party_id)
            ->where('filters.consignee_party_id', $match->consignee_party_id)
            ->has('bilties.data', 1)
            ->where('bilties.data.0.id', $match->id)
        );
});

test('LEG-PAR-01155 partload bilty index defaults to current month range', function (): void {
    $ctx = partloadWorkspace();
    $match = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'lr_number' => 'BLT-CUR-1',
        'lr_date' => now()->toDateString(),
    ]));
    app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'lr_number' => 'BLT-OLD-2',
        'lr_date' => now()->subMonths(2)->toDateString(),
    ]));

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.bilties.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/index')
            ->where('filters.from_date', now()->startOfMonth()->toDateString())
            ->where('filters.to_date', now()->endOfMonth()->toDateString())
            ->has('bilties.data', 1)
            ->where('bilties.data.0.id', $match->id)
        );
});

test('LEG-PAR-01158 challans index filters by search vehicle and status', function (): void {
    $ctx = partloadWorkspace();
    $lr1 = partloadCreateBilty($ctx);
    $lr2 = partloadCreateBilty($ctx);
    $svc = app(PartloadChallanService::class);
    $match = $svc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr1->id],
        'dispatch' => false,
    ]);
    $other = $svc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => now()->subMonths(2)->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr2->id],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.challans.index', [
        'search' => $match->challan_number,
        'from_date' => now()->startOfMonth()->toDateString(),
        'to_date' => now()->endOfMonth()->toDateString(),
        'vehicle_id' => $ctx['vehicle']->id,
        'status' => 'created',
    ]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/index')
            ->where('filters.search', $match->challan_number)
            ->where('filters.vehicle_id', $ctx['vehicle']->id)
            ->where('filters.status', 'created')
            ->has('challans.data', 1)
            ->where('challans.data.0.id', $match->id)
        );
});

test('LEG-PAR-01159 challans index defaults to current month range', function (): void {
    $ctx = partloadWorkspace();
    $lr1 = partloadCreateBilty($ctx);
    $lr2 = partloadCreateBilty($ctx);
    $svc = app(PartloadChallanService::class);
    $match = $svc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr1->id],
    ]);
    $svc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_date' => now()->subMonths(2)->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr2->id],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.challans.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/index')
            ->where('filters.from_date', now()->startOfMonth()->toDateString())
            ->where('filters.to_date', now()->endOfMonth()->toDateString())
            ->has('challans.data', 1)
            ->where('challans.data.0.id', $match->id)
        );
});

test('LEG-PAR-01160 main challans index filters by search vehicle and station', function (): void {
    $ctx = partloadWorkspace();
    $lr1 = partloadCreateBilty($ctx);
    $lr2 = partloadCreateBilty($ctx);
    $chSvc = app(PartloadChallanService::class);
    $ch1 = $chSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr1->id],
    ]);
    $ch2 = $chSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr2->id],
    ]);
    $mcSvc = app(PartloadMainChallanService::class);
    $match = $mcSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$ch1->id],
    ]);
    $mcSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => now()->subMonths(2)->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$ch2->id],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.main-challans.index', [
        'search' => $match->main_challan_number,
        'from_date' => now()->startOfMonth()->toDateString(),
        'to_date' => now()->endOfMonth()->toDateString(),
        'vehicle_id' => $ctx['vehicle']->id,
        'from_station_id' => $ctx['fromStation']->id,
    ]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/index')
            ->where('filters.search', $match->main_challan_number)
            ->where('filters.vehicle_id', $ctx['vehicle']->id)
            ->where('filters.from_station_id', $ctx['fromStation']->id)
            ->has('mainChallans.data', 1)
            ->where('mainChallans.data.0.id', $match->id)
        );
});

test('LEG-PAR-01161 main challans index defaults to current month range', function (): void {
    $ctx = partloadWorkspace();
    $lr1 = partloadCreateBilty($ctx);
    $lr2 = partloadCreateBilty($ctx);
    $chSvc = app(PartloadChallanService::class);
    $ch1 = $chSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr1->id],
    ]);
    $ch2 = $chSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr2->id],
    ]);
    $mcSvc = app(PartloadMainChallanService::class);
    $match = $mcSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$ch1->id],
    ]);
    $mcSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'main_challan_date' => now()->subMonths(2)->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$ch2->id],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.main-challans.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/index')
            ->where('filters.from_date', now()->startOfMonth()->toDateString())
            ->where('filters.to_date', now()->endOfMonth()->toDateString())
            ->has('mainChallans.data', 1)
            ->where('mainChallans.data.0.id', $match->id)
        );
});

test('LEG-PAR-01205 main challan print renders challan breakdown and net settlement', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);
    $main = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 5000,
        'labour_charge' => 100,
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.main-challans.print', $main))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/print')
            ->where('mainChallan.main_challan_number', $main->main_challan_number)
            ->where('mainChallan.lines.0.challan_number', $challan->challan_number)
            ->where('mainChallan.truck_freight', '5000.00')
            ->where('mainChallan.labour_charge', '100.00')
        );
});

// =========================================================================
// GST Exemption Limit (LEG-PAR-01224 .. LEG-PAR-01228)
// =========================================================================

test('LEG-PAR-01224 company and branch persist gst exemption limit', function (): void {
    $ctx = partloadWorkspace();
    $rate18 = GstRate::query()->where('rate_percent', '18.000')->firstOrFail();
    parOpsActAsOwner($ctx);

    $this->post(ownerParityCompanySettingsUpdate($ctx['company']), [
        'name' => $ctx['company']->name,
        'remark' => 'Set company GST exemption limit',
        'gst_exemption_limit' => 1500,
    ])->assertRedirect(ownerParityCompanySettings($ctx['company']));

    expect((string) $ctx['company']->fresh()->gst_exemption_limit)->toBe('1500.00');

    parOpsActAsOwner($ctx);
    $this->post(ownerParityCompanyBranchUpdate($ctx['company'], $ctx['branch']), [
        'name' => $ctx['branch']->name,
        'remark' => 'Set branch GST exemption limit',
        'is_head_office' => (bool) $ctx['branch']->is_head_office,
        'gst_mode' => 'independent',
        'gst_registration_type' => GstRegistrationType::Regular->value,
        'tax_liability' => TaxLiability::Fcm->value,
        'gstin' => '23AGIPD3853A1Z1',
        'gst_rate_id' => $rate18->id,
        'gst_exemption_limit' => 2000,
    ])->assertRedirect(ownerParityCompanyBranchShow($ctx['company'], $ctx['branch']));

    expect((string) $ctx['branch']->fresh()->gst_exemption_limit)->toBe('2000.00');
});

test('LEG-PAR-01225 delivery receipt create receives branch gst exemption limit', function (): void {
    $ctx = partloadWorkspace();
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 18, '1800.00');
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.delivery-receipts.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/delivery-receipts/create')
            ->where('gst_exemption_limit', 1800)
            ->where('gst_rate', 18)
        );
});

test('LEG-PAR-01226 bilty print omits gst when charge base does not exceed limit', function (): void {
    $ctx = partloadWorkspace();
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 18, '2000.00');
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'gst_liability_by' => 'Transporter',
        'additional_charges' => [['description' => 'Handling', 'amount' => 70]],
    ]));

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('gstSummary.exempted', true)
            ->where('gstSummary.gst_amount', 0)
        );
});

test('LEG-PAR-01227 bilty print includes gst when charge base exceeds limit', function (): void {
    $ctx = partloadWorkspace();
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 18, '1000.00');
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'gst_liability_by' => 'Transporter',
        'additional_charges' => [['description' => 'Handling & Bilty', 'amount' => 70]],
    ]));

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('gstSummary.exempted', false)
            ->where('gstSummary.gst_rate_percent', 18)
            ->where('gstSummary.gst_amount', 282.6)
            ->where('gstSummary.grand_total', 1852.6)
        );
});

test('LEG-PAR-01228 bilty print zeroes gst when liability is exempted', function (): void {
    $ctx = partloadWorkspace();
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 18, '100.00');
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'gst_liability_by' => 'Exempted',
        'additional_charges' => [['description' => 'Handling & Bilty', 'amount' => 70]],
    ]));

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.bilties.print', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('gstSummary.exempted', true)
            ->where('gstSummary.gst_amount', 0)
        );
});

// =========================================================================
// Party Charge Defaults (LEG-PAR-01231 .. LEG-PAR-01238)
// =========================================================================

test('LEG-PAR-01231 admin can set fixed and percentage charges via quick add json', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Charged Party',
        'contact_number' => '9876543210',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_bilty_charge' => 50,
        'default_bilty_charge_type' => 'fixed',
        'default_surcharge' => 2.5,
        'default_surcharge_type' => 'percentage',
        'default_handling_charge' => 10,
        'default_handling_charge_type' => 'percentage',
    ])->assertCreated()
        ->assertJsonPath('data.default_bilty_charge_type', 'fixed')
        ->assertJsonPath('data.default_surcharge_type', 'percentage')
        ->assertJsonPath('data.default_handling_charge_type', 'percentage');

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Charged Party')->firstOrFail();
    expect((string) $party->default_bilty_charge)->toBe('50.00')
        ->and($party->default_bilty_charge_type)->toBe('fixed')
        ->and((string) $party->default_surcharge)->toBe('2.50')
        ->and($party->default_surcharge_type)->toBe('percentage')
        ->and((string) $party->default_handling_charge)->toBe('10.00')
        ->and($party->default_handling_charge_type)->toBe('percentage');
});

test('LEG-PAR-01232 owner can set charges via full party form', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    parOpsActAsBranch($ctx, $ctx['owner']);

    $this->post(route('branch.parties.store'), [
        'name' => 'Owner Party',
        'contact_number' => '9876543211',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_handling_charge' => 15,
        'default_handling_charge_type' => 'percentage',
        'remark' => 'Owner party create',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Owner Party')->firstOrFail();
    expect((string) $party->default_handling_charge)->toBe('15.00')
        ->and($party->default_handling_charge_type)->toBe('percentage');
});

test('LEG-PAR-01233 charge type defaults to fixed when omitted', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Default Type Party',
        'contact_number' => '9876543212',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_surcharge' => 30,
    ])->assertCreated();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Default Type Party')->firstOrFail();
    expect((string) $party->default_surcharge)->toBe('30.00')
        ->and($party->default_surcharge_type)->toBe('fixed');
});

test('LEG-PAR-01234 non admin charges are ignored on party create', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    $operator = rbacCustomBranchPersona($ctx, 'customer.operator.'.Str::lower(Str::random(4)), 'Operator', [
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::PLATFORM_CREATE,
    ]);
    parOpsActAsBranch($ctx, $operator);

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Operator Party',
        'contact_number' => '9876543213',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_bilty_charge' => 99,
        'default_surcharge' => 5,
        'default_surcharge_type' => 'percentage',
    ])->assertCreated();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Operator Party')->firstOrFail();
    expect($party->default_bilty_charge)->toBeNull()
        ->and($party->default_surcharge)->toBeNull()
        ->and($party->default_surcharge_type)->toBe('fixed');
});

test('LEG-PAR-01235 non admin update keeps existing party default charges', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    $party = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Existing Charged Party',
        'contact_number' => '9876543214',
        'state' => 'MH',
        'city' => 'Mumbai',
        'default_bilty_charge' => 40,
        'default_bilty_charge_type' => 'fixed',
        'default_surcharge' => 3,
        'default_surcharge_type' => 'percentage',
    ], [['role' => PartyRoleType::Customer->value]], 'Seed charged party');

    $operator = rbacCustomBranchPersona($ctx, 'customer.operator.'.Str::lower(Str::random(4)), 'Operator', [
        PermissionCodes::PLATFORM_VIEW,
        PermissionCodes::PLATFORM_EDIT,
    ]);
    parOpsActAsBranch($ctx, $operator);

    $this->patch(route('branch.parties.update', $party), [
        'name' => 'Existing Party Renamed',
        'contact_number' => '9876543214',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_bilty_charge' => 0,
        'default_surcharge' => '',
        'default_surcharge_type' => 'fixed',
        'remark' => 'Rename only',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $party->refresh();
    expect($party->name)->toBe('Existing Party Renamed')
        ->and((string) $party->default_bilty_charge)->toBe('40.00')
        ->and((string) $party->default_surcharge)->toBe('3.00')
        ->and($party->default_surcharge_type)->toBe('percentage');
});

test('LEG-PAR-01236 percentage charge cannot exceed one hundred', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Too High Pct',
        'contact_number' => '9876543215',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_handling_charge' => 150,
        'default_handling_charge_type' => 'percentage',
    ])->assertStatus(422)->assertJsonValidationErrors(['default_handling_charge']);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->postJson(route('branch.parties.store'), [
        'name' => 'Valid Fixed High',
        'contact_number' => '9876543216',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_handling_charge' => 150,
        'default_handling_charge_type' => 'fixed',
    ])->assertCreated();
});

test('LEG-PAR-01237 invalid charge type is rejected', function (): void {
    $ctx = partloadWorkspace();
    $geo = parOpsGeo();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->postJson(route('branch.parties.store'), [
        'name' => 'Bad Charge Type',
        'contact_number' => '9876543217',
        'state_id' => $geo['state']->id,
        'city_id' => $geo['city']->id,
        'roles' => [['role' => PartyRoleType::Customer->value]],
        'default_surcharge' => 5,
        'default_surcharge_type' => 'per_kg',
    ])->assertStatus(422)->assertJsonValidationErrors(['default_surcharge_type']);
});

test('LEG-PAR-01238 bilty edit form exposes party charge defaults', function (): void {
    $ctx = partloadWorkspace();
    $ctx['customer']->forceFill([
        'default_surcharge' => '4.00',
        'default_surcharge_type' => 'percentage',
        'default_handling_charge_type' => 'fixed',
    ])->save();
    $lr = partloadCreateBilty($ctx);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.bilties.edit', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/edit')
            ->where('formOptions.consignors.0.id', $ctx['customer']->id)
            ->where('formOptions.consignors.0.default_surcharge', '4.00')
            ->where('formOptions.consignors.0.default_surcharge_type', 'percentage')
            ->where('formOptions.consignors.0.default_handling_charge_type', 'fixed')
        );
});

// =========================================================================
// Ephemeral Loading Report (LEG-PAR-01241 .. LEG-PAR-01246)
// =========================================================================

test('LEG-PAR-01241 legacy loading report tables remain absent', function (): void {
    expect(Schema::hasTable('loading_reports'))->toBeFalse()
        ->and(Schema::hasTable('loading_report_details'))->toBeFalse();
});

test('LEG-PAR-01242 loading report create page includes pending bilties and forward inward lines', function (): void {
    $ctx = partloadWorkspace();
    $pendingLr = partloadCreateBilty($ctx);

    $transshipLr = partloadCreateBilty($ctx);
    $ch = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$transshipLr->id],
    ]);
    $ch = partloadMoveChallanInProgress($ctx, $ch);
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $ch->id,
        'lines' => [['lorry_receipt_id' => $transshipLr->id, 'disposition' => PartloadInwardDisposition::Forward->value]],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.loading-reports.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/loading-reports/create')
            ->has('bilties', 1)
            ->where('bilties.0.id', $pendingLr->id)
            ->where('bilties.0.to_station_name', $ctx['toStation']->name)
            ->has('inwardDetails', 1)
            ->where('inwardDetails.0.id', $inward->lines->first()->id)
            ->where('inwardDetails.0.to_station_name', $ctx['toStation']->name)
        );
});

test('LEG-PAR-01243 loading report create requires challan view permission', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['viewer']);

    $this->get(route('branch.partload.loading-reports.create'))->assertForbidden();
});

test('LEG-PAR-01244 loading report print renders station wise groups without mutating bilty status', function (): void {
    $ctx = partloadWorkspace();
    $pendingLr = partloadCreateBilty($ctx);

    $otherStation = Station::query()->create([
        'id' => (string) Str::uuid(),
        'owner_user_id' => $ctx['owner']->id,
        'name' => 'Another Stop',
        'code' => 'AST',
        'is_active' => true,
    ]);
    $otherLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], parOpsBiltyPayload($ctx, [
        'to_station_id' => $otherStation->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Valves',
            'package_count' => 2,
            'actual_weight' => 20,
            'charged_weight' => 20,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 200,
        ]],
    ]));

    $forwardLr = partloadCreateBilty($ctx);
    $ch = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$forwardLr->id],
    ]);
    $ch = partloadMoveChallanInProgress($ctx, $ch);
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $ch->id,
        'lines' => [['lorry_receipt_id' => $forwardLr->id, 'disposition' => PartloadInwardDisposition::Forward->value]],
    ]);
    $inwardLine = $inward->lines->firstOrFail();

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->post(route('branch.partload.loading-reports.print'), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_name' => 'Form Driver',
        'date' => now()->toDateString(),
        'remark' => 'Mixed lines',
        'details' => [
            ['lorry_receipt_id' => $pendingLr->id, 'partload_inward_line_id' => null],
            ['lorry_receipt_id' => null, 'partload_inward_line_id' => $inwardLine->id],
            ['lorry_receipt_id' => $otherLr->id, 'partload_inward_line_id' => null],
        ],
    ])->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/loading-reports/print')
            ->where('printData.vehicle_registration', $ctx['vehicle']->registration_number)
            ->where('printData.driver_name', 'Form Driver')
            ->where('printData.remark', 'Mixed lines')
            ->has('printData.groups', 2)
            ->where('printData.grand_total.nugs', 12)
        );

    expect($pendingLr->fresh()->status)->toBe(LrStatus::Pending);
});

test('LEG-PAR-01245 loading report print rejects when no line references a bilty or inward', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->from(route('branch.partload.loading-reports.create'))
        ->post(route('branch.partload.loading-reports.print'), [
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_name' => 'Form Driver',
            'date' => now()->toDateString(),
            'details' => [['lorry_receipt_id' => null, 'partload_inward_line_id' => null]],
        ])
        ->assertRedirect(route('branch.partload.loading-reports.create'))
        ->assertSessionHasErrors('details');
});

test('LEG-PAR-01246 loading report print requires header fields', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->from(route('branch.partload.loading-reports.create'))
        ->post(route('branch.partload.loading-reports.print'), [
            'details' => [['lorry_receipt_id' => $lr->id]],
        ])
        ->assertSessionHasErrors(['from_station_id', 'to_station_id', 'vehicle_id', 'driver_name', 'date']);
});

// =========================================================================
// Bilty Advance Payment Mode (LEG-PAR-01251 .. LEG-PAR-01254)
// =========================================================================

test('LEG-PAR-01251 advance payment mode is required when advance is received', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'less_advance_received' => 500,
        'advance_payment_mode' => '',
    ]))->assertSessionHasErrors(['advance_payment_mode']);
});

test('LEG-PAR-01252 advance payment mode cash is allowed', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'less_advance_received' => 500,
        'advance_payment_mode' => 'cash',
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

test('LEG-PAR-01253 advance payment mode bank is allowed', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'less_advance_received' => 500,
        'advance_payment_mode' => 'bank',
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

test('LEG-PAR-01254 advance payment mode is optional when advance is zero', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'less_advance_received' => 0,
        'advance_payment_mode' => '',
    ]))->assertSessionHasNoErrors()->assertRedirect();
});

// =========================================================================
// Delivery Receipt Form, Accounting & Closed Period (LEG-PAR-01255 .. LEG-PAR-01261)
// =========================================================================

test('LEG-PAR-01255 gr lookup returns consignee and charge defaults without prefilling payment mode', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $ch = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);
    $ch = partloadMoveChallanInProgress($ctx, $ch);
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $ch->id,
        'lines' => [['lorry_receipt_id' => $lr->id, 'disposition' => PartloadInwardDisposition::Delivery->value]],
    ]);
    $inwardLine = $inward->lines->firstOrFail();

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->getJson(route('branch.partload.delivery-receipts.gr-lookup', ['key' => 'inward:'.$inwardLine->id]))
        ->assertOk()
        ->assertJsonPath('data.lr_number', $lr->lr_number)
        ->assertJsonPath('data.consignee_party_id', $lr->consignee_party_id)
        ->assertJsonPath('data.consignee_name', $ctx['customer']->name)
        ->assertJsonMissingPath('data.payment_mode')
        ->assertJsonMissingPath('data.payment_due_from_party_id')
        ->assertJsonPath('data.stationery_charge', '0.00')
        ->assertJsonPath('data.cartage_charge', '0.00')
        ->assertJsonPath('data.gst_on', 'total_charge')
        ->assertJsonPath('data.gst_pay_by', 'Consignee');
});

test('LEG-PAR-01256 delivery receipt store requires lorry receipt and payment mode', function (): void {
    $ctx = partloadWorkspace();
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->from(route('branch.partload.delivery-receipts.create'))
        ->post(route('branch.partload.delivery-receipts.store'), [
            'dr_date' => now()->toDateString(),
        ])
        ->assertRedirect(route('branch.partload.delivery-receipts.create'))
        ->assertSessionHasErrors(['lorry_receipt_id', 'payment_mode']);
});

test('LEG-PAR-01257 delivery receipt store requires due from party when mode is due', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->from(route('branch.partload.delivery-receipts.create'))
        ->post(route('branch.partload.delivery-receipts.store'), [
            'lorry_receipt_id' => $lr->id,
            'partload_inward_line_id' => $inwardLine->id,
            'dr_date' => now()->toDateString(),
            'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        ])
        ->assertRedirect(route('branch.partload.delivery-receipts.create'))
        ->assertSessionHasErrors(['payment_due_from_party_id']);
});

test('LEG-PAR-01258 delivery receipt store persists gst config rate and clears due party for cash', function (): void {
    $ctx = partloadWorkspace();
    $cash = parOpsEnableAccounting($ctx);
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 12, '0.00');
    $lr = partloadCreateBilty($ctx);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    parOpsActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.delivery-receipts.store'), [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'dr_date' => now()->toDateString(),
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => 1000,
        'handling_charge' => 50,
        'delivery_charge' => 100,
        'stationery_charge' => 20,
        'demurrage' => 0,
        'cartage_charge' => 30,
        'other_charge' => 0,
        'gst_on' => 'total_charge',
        'gst_pay_by' => 'Consignee',
        'less_amount' => 0,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $dr = PartloadDeliveryReceipt::query()->where('lorry_receipt_id', $lr->id)->firstOrFail();
    expect((string) $dr->stationery_charge)->toBe('20.00')
        ->and((string) $dr->cartage_charge)->toBe('30.00')
        ->and($dr->gst_on)->toBe('total_charge')
        ->and((float) $dr->gst_rate)->toBe(12.0)
        ->and((string) $dr->gst_amount)->toBe('144.00')
        ->and((string) $dr->final_amount)->toBe('1344.00')
        ->and($dr->payment_due_from_party_id)->toBeNull();
});

test('LEG-PAR-01259 delivery receipt accounting voucher follows store update and delete', function (): void {
    $ctx = partloadWorkspace();
    $cash = parOpsEnableAccounting($ctx);
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 12, '0.00');
    $lr = partloadCreateBilty($ctx);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    parOpsActAsBranch($ctx, $ctx['member']);

    $payload = [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'dr_date' => now()->toDateString(),
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'freight' => 1000,
        'handling_charge' => 50,
        'delivery_charge' => 100,
        'demurrage' => 25,
        'gst_on' => 'total_charge',
        'gst_pay_by' => 'Transporter',
        'less_amount' => 10,
    ];

    $this->post(route('branch.partload.delivery-receipts.store'), $payload)->assertRedirect();
    $dr = PartloadDeliveryReceipt::query()->where('lorry_receipt_id', $lr->id)->firstOrFail();

    $link = AccountingPostingLink::query()
        ->where('source_type', PartloadDeliveryReceipt::class)
        ->where('source_id', $dr->id)
        ->where('status', 'posted')
        ->firstOrFail();
    $initialVoucherId = $link->accounting_voucher_id;

    // Non-financial edit preserves original posted voucher
    parOpsActAsBranch($ctx, $ctx['member']);
    $this->put(route('branch.partload.delivery-receipts.update', $dr), [
        ...$payload,
        'haste' => 'Same totals',
        'edit_remark' => 'Note update only',
    ])->assertRedirect(route('branch.partload.delivery-receipts.show', $dr));

    expect($link->fresh()->accounting_voucher_id)->toBe($initialVoucherId);

    // Financial edit reverses original voucher and posts replacement
    parOpsActAsBranch($ctx, $ctx['member']);
    $this->put(route('branch.partload.delivery-receipts.update', $dr), [
        ...$payload,
        'demurrage' => 75,
        'edit_remark' => 'Add demurrage',
    ])->assertRedirect(route('branch.partload.delivery-receipts.show', $dr));

    $replacementId = $link->fresh()->accounting_voucher_id;
    expect($replacementId)->not->toBe($initialVoucherId)
        ->and(AccountingVoucher::query()->where('reversal_of_voucher_id', $initialVoucherId)->exists())->toBeTrue();

    // Soft-delete reverses replacement voucher and rolls LR status back
    parOpsActAsBranch($ctx, $ctx['member']);
    $this->delete(route('branch.partload.delivery-receipts.destroy', $dr), [
        'delete_remark' => 'Wrong GR',
    ])->assertRedirect(route('branch.partload.delivery-receipts.index'));

    expect(AccountingVoucher::query()->where('reversal_of_voucher_id', $replacementId)->exists())->toBeTrue()
        ->and(AccountingPostingLink::query()
            ->where('source_type', PartloadDeliveryReceipt::class)
            ->where('source_id', $dr->id)
            ->where('status', 'posted')
            ->count())->toBe(0)
        ->and($lr->fresh()->status)->toBe(LrStatus::InProgress);
});

test('LEG-PAR-01260 delivery receipt update in closed financial year is rejected with validation error', function (): void {
    $ctx = partloadWorkspace();
    $cash = parOpsEnableAccounting($ctx);
    $lr = partloadCreateBilty($ctx);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    parOpsActAsBranch($ctx, $ctx['member']);

    $payload = [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'dr_date' => now()->toDateString(),
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'freight' => 500,
    ];
    $this->post(route('branch.partload.delivery-receipts.store'), $payload)->assertRedirect();
    $dr = PartloadDeliveryReceipt::query()->where('lorry_receipt_id', $lr->id)->firstOrFail();

    $periods = app(AccountingPeriodService::class);
    $period = $periods->periodForDate($ctx['company'], now()->toDateString());
    $periods->close($period, $ctx['owner'], 'Close year');

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->put(route('branch.partload.delivery-receipts.update', $dr), [
        ...$payload,
        'freight' => 900,
        'edit_remark' => 'Attempt closed period edit',
    ])->assertSessionHasErrors('financial_year_id');

    expect((float) $dr->fresh()->freight)->toBe(500.0);
});

test('LEG-PAR-01262 delivery receipt register exposes workflow register columns', function (): void {
    $ctx = partloadWorkspace();
    $cash = parOpsEnableAccounting($ctx);
    $lr = partloadCreateBilty($ctx);
    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'dr_date' => now()->toDateString(),
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'freight' => 1500,
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.delivery-receipts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/delivery-receipts/index')
            ->has('deliveryReceipts.data', 1)
            ->where('deliveryReceipts.data.0.id', $dr->id)
            ->where('deliveryReceipts.data.0.lr_number', $lr->lr_number)
            ->where('deliveryReceipts.data.0.destination_name', $ctx['toStation']->name)
            ->where('deliveryReceipts.data.0.packages', '5.000')
            ->where('deliveryReceipts.data.0.freight_payment_term_label', 'To Pay')
            ->where('deliveryReceipts.data.0.payment_mode_label', 'Cash')
            ->where('deliveryReceipts.data.0.collection_counterparty', $cash->name)
            ->where('deliveryReceipts.data.0.status_label', 'Posted')
        );
});

test('LEG-PAR-01261 delivery receipt create page lists gr sources with consignee in label and gst rate', function (): void {
    $ctx = partloadWorkspace();
    parOpsConfigureGstBranch($ctx['company'], $ctx['branch'], 12, '0.00');
    $lr = partloadCreateBilty($ctx);
    $ch = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);
    $ch = partloadMoveChallanInProgress($ctx, $ch);
    app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $ch->id,
        'lines' => [['lorry_receipt_id' => $lr->id, 'disposition' => PartloadInwardDisposition::Delivery->value]],
    ]);

    parOpsActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.delivery-receipts.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/delivery-receipts/create')
            ->has('gr_sources', 1)
            ->where('gr_sources.0.lr_number', $lr->lr_number)
            ->where('gr_sources.0.consignee_name', $ctx['customer']->name)
            ->where('gst_rate', 12)
        );
});

// =========================================================================
// Stage 6 Independent Partload Reconstruction (Bilty isolation, Draft edits,
// Inward Register/Create, Invoice Print, Operational Reports + CSV export)
// =========================================================================

function parOpsRealBranchSession(array $ctx): void
{
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();

    $response = test()->post(route('login.store'), [
        'email' => $ctx['member']->email,
        'password' => 'member-secret',
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
    enterBranchWorkspace($ctx['company'], $ctx['branch'])->assertRedirect();
}

test('STAGE6-PARTLOAD-001 ftl lorry-receipts strictly isolate partload bilties', function (): void {
    $ctx = partloadWorkspace();
    tripGrant('customer.admin', PermissionCodes::LR_CANCEL);
    tripGrant('customer.admin', PermissionCodes::LR_DELETE);
    $lr = partloadCreateBilty($ctx);

    parOpsRealBranchSession($ctx);

    // Partload-only subscriber cannot open FTL unified LR routes at all (403).
    $this->get(route('branch.lorry-receipts.index'))->assertForbidden();
    $this->get(route('branch.lorry-receipts.show', $lr))->assertForbidden();

    // Even when Broker is also subscribed, FTL routes redirect GETs and reject mutations on Partload records.
    tripActivatePaidModules($ctx['owner'], $ctx['company'], ['partload', 'broker']);
    CompanyCapabilityResolver::invalidate($ctx['company']);
    parOpsRealBranchSession($ctx);

    $this->get(route('branch.lorry-receipts.show', $lr))
        ->assertRedirect(route('branch.partload.bilties.show', $lr));

    $this->get(route('branch.lorry-receipts.edit', $lr))
        ->assertRedirect(route('branch.partload.bilties.edit', $lr));

    $this->get(route('branch.lorry-receipts.print', $lr))
        ->assertRedirect(route('branch.partload.bilties.print', $lr));

    $this->patch(route('branch.lorry-receipts.update', $lr), [])->assertNotFound();
    $this->post(route('branch.lorry-receipts.cancel', $lr), ['remark' => 'no'])->assertNotFound();
    $this->delete(route('branch.lorry-receipts.destroy', $lr), ['remark' => 'no'])->assertNotFound();
});

test('STAGE6-PARTLOAD-002 dedicated partload bilty supports create, update, cancel and delete', function (): void {
    $ctx = partloadWorkspace();
    tripGrant('customer.admin', PermissionCodes::LR_CANCEL);
    tripGrant('customer.admin', PermissionCodes::LR_DELETE);
    parOpsRealBranchSession($ctx);

    $this->get(route('branch.partload.bilties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('partload/bilties/create'));

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'lr_number' => 'PL-STAGE6-01',
    ]))->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->where('lr_number', 'PL-STAGE6-01')->firstOrFail();
    expect($lr->workflow_context)->toBe(LrWorkflowContext::Partload)
        ->and($lr->vehicle_id)->toBeNull();

    $this->patch(route('branch.partload.bilties.update', $lr), parOpsBiltyPayload($ctx, [
        'client_invoice_number' => 'INV-9988',
    ]))->assertSessionHasNoErrors()->assertRedirect(route('branch.partload.bilties.show', $lr));
    expect($lr->fresh()->client_invoice_number)->toBe('INV-9988');

    $this->post(route('branch.partload.bilties.cancel', $lr), [
        'remark' => 'Customer cancelled booking',
    ])->assertRedirect(route('branch.partload.bilties.show', $lr));
    expect($lr->fresh()->status)->toBe(LrStatus::Cancelled);

    $this->post(route('branch.partload.bilties.store'), parOpsBiltyPayload($ctx, [
        'lr_number' => 'PL-STAGE6-DEL',
    ]))->assertSessionHasNoErrors()->assertRedirect();
    $deletable = LorryReceipt::query()->where('lr_number', 'PL-STAGE6-DEL')->firstOrFail();
    $this->delete(route('branch.partload.bilties.destroy', $deletable), [
        'remark' => 'Duplicate entry',
    ])->assertRedirect(route('branch.partload.bilties.index'));
    expect($deletable->fresh()?->deleted_at)->not->toBeNull();
});

test('STAGE6-PARTLOAD-003 created challan and main challan support editing with line re-assignment', function (): void {
    $ctx = partloadWorkspace();
    $lr1 = partloadCreateBilty($ctx);
    $lr2 = partloadCreateBilty($ctx);
    $lr3 = partloadCreateBilty($ctx);

    $challanSvc = app(PartloadChallanService::class);
    $challan = $challanSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr1->id],
        'truck_freight' => 1000,
        'dispatch' => false,
    ]);
    $challanB = $challanSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr3->id],
        'dispatch' => false,
    ]);

    $mainSvc = app(PartloadMainChallanService::class);
    $main = $mainSvc->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
    ]);

    parOpsRealBranchSession($ctx);
    $this->get(route('branch.partload.challans.edit', $challan))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/edit')
            ->where('challan.id', $challan->id)
        );

    $this->patch(route('branch.partload.challans.update', $challan), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr1->id, $lr2->id],
        'truck_freight' => 1500,
        'crossing_freight' => 200,
    ])->assertSessionHasNoErrors()->assertRedirect(route('branch.partload.challans.show', $challan));

    $challan->refresh();
    expect($challan->lines()->whereNull('deleted_at')->count())->toBe(2)
        ->and((float) $challan->truck_freight)->toBe(1500.0);

    $this->get(route('branch.partload.main-challans.edit', $main))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('partload/main-challans/edit'));

    $this->patch(route('branch.partload.main-challans.update', $main), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challanB->id],
        'other_charge' => 100,
    ])->assertSessionHasNoErrors()->assertRedirect(route('branch.partload.main-challans.show', $main));

    expect($challan->fresh()->partload_main_challan_id)->toBeNull()
        ->and($challanB->fresh()->partload_main_challan_id)->toBe($main->id);
});

test('STAGE6-PARTLOAD-004 inward index/create, invoice print, and operational reports with csv export work', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);
    $challan = partloadMoveChallanInProgress($ctx, $challan);

    parOpsRealBranchSession($ctx);

    $this->get(route('branch.partload.inwards.create', ['challan_id' => $challan->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/create')
            ->where('preselectedChallanId', $challan->id)
        );

    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [['lorry_receipt_id' => $lr->id, 'disposition' => PartloadInwardDisposition::Delivery->value]],
    ]);

    $this->get(route('branch.partload.inwards.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/index')
            ->has('inwards.data', 1)
            ->where('inwards.data.0.id', $inward->id)
        );

    $lr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'invoice_date' => now()->toDateString(),
    ]);

    $this->get(route('branch.broker.invoices.print', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/print')
            ->where('invoice.invoice_number', $invoice->invoice_number)
        );

    foreach (['bilty_register', 'challan_register', 'customer_billing'] as $tab) {
        $this->get(route('branch.partload.reports.index', ['report' => $tab]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('partload/reports/index')
                ->where('report.report', $tab)
            );
    }

    $csvResponse = $this->get(route('branch.partload.reports.export', ['report' => 'bilty_register']))
        ->assertOk();
    expect($csvResponse->headers->get('Content-Type'))->toContain('text/csv');
});
