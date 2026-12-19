<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Consignment\QuickBilty\BiltyLifecycleProjector;
use App\Domains\Consignment\QuickBilty\QuickBiltyFinancialSummary;
use App\Domains\Consignment\QuickBilty\QuickBiltyOverviewAssembler;
use App\Domains\Consignment\QuickBilty\QuickBiltySearchService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\TransporterVoucher;
use App\Models\TripRouteLeg;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/PartloadHelpers.php';
require_once __DIR__.'/../Support/FtlInvoiceHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
    tripGrantMany('customer.admin', [
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
        PermissionCodes::BROKER_LORRY_HIRE_VIEW,
        PermissionCodes::BROKER_VOUCHER_VIEW,
        PermissionCodes::BROKER_DELIVERY_VIEW,
        PermissionCodes::BROKER_INVOICE_VIEW,
        PermissionCodes::PAYMENT_VIEW,
        PermissionCodes::PARTLOAD_CHALLAN_VIEW,
        PermissionCodes::PARTLOAD_INWARD_VIEW,
        PermissionCodes::PARTLOAD_DR_VIEW,
    ]);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function quickBiltyHttpAs(mixed $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('quick bilty search finds ownfleet broker and partload by lr number', function () {
    $ownCtx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ownCtx['company'], $ownCtx['branch']);
    $own = tripCreateOwnFleetLr($ownCtx);

    quickBiltyHttpAs($ownCtx['member'], $ownCtx);
    $this->getJson(route('branch.quick-bilty-search.results', [
        'q' => (string) $own->lr_number,
    ]))->assertOk()
        ->assertJsonPath('results.0.id', $own->id)
        ->assertJsonPath('results.0.workflow_context', LrWorkflowContext::OwnFleet->value);

    $brokerCtx = brokerWorkspace();
    tripActivate($brokerCtx['company'], $brokerCtx['branch']);
    $brokerLr = brokerCreateBrokerLr($brokerCtx);
    $brokerHits = app(QuickBiltySearchService::class)->search(
        $brokerCtx['member'],
        $brokerCtx['company'],
        $brokerCtx['branch'],
        (string) $brokerLr->lr_number,
    );
    expect(collect($brokerHits)->pluck('id'))->toContain($brokerLr->id)
        ->and($brokerHits[0]['workflow_context'])->toBe(LrWorkflowContext::Broker->value);

    $partCtx = partloadWorkspace();
    tripActivate($partCtx['company'], $partCtx['branch']);
    $partload = partloadCreateBilty($partCtx, PartloadFreightPaymentTerm::ToPay);
    $partHits = app(QuickBiltySearchService::class)->search(
        $partCtx['member'],
        $partCtx['company'],
        $partCtx['branch'],
        (string) $partload->lr_number,
    );
    expect($partHits)->not->toBeEmpty()
        ->and($partHits[0]['workflow_context'])->toBe(LrWorkflowContext::Partload->value)
        ->and($partHits[0]['business_model'])->toBe('Partload');
});

test('quick bilty overview auto identifies business model and projects lifecycle stages', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = tripCreateOwnFleetLr($ctx);

    $overview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());

    expect($overview['identity']['workflow_context'])->toBe(LrWorkflowContext::OwnFleet->value)
        ->and($overview['identity']['lr_number'])->toBe((string) $lr->lr_number)
        ->and($overview['lifecycle']['stages'])->not->toBeEmpty()
        ->and(collect($overview['lifecycle']['stages'])->pluck('key'))->toContain('delivery', 'invoice')
        ->and(collect($overview['lifecycle']['stages'])->pluck('key'))->not->toContain('dispatch', 'trip_complete', 'trip', 'allocation', 'bilty', 'stops');

    quickBiltyHttpAs($ctx['member'], $ctx);

    $this->get(route('branch.quick-bilty-search.show', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/quick-bilty-search/index')
            ->where('overview.identity.id', $lr->id)
            ->where('overview.identity.workflow_context', LrWorkflowContext::OwnFleet->value)
            ->has('overview.lifecycle.stages')
            ->has('overview.financial.metrics')
            ->has('overview.dashboard.sections')
            ->has('overview.dashboard.summary_strip.items')
            ->has('overview.connected'));

    $goodsSection = collect($overview['dashboard']['sections'])->firstWhere('key', 'goods');
    $biltySection = collect($overview['dashboard']['sections'])->firstWhere('key', 'bilty');
    expect(collect($overview['dashboard']['sections'])->pluck('key'))->toContain('bilty', 'goods', 'eway_bills')
        ->and($biltySection['action']['print_href'] ?? null)->toBe(route('branch.lorry-receipts.print', [$lr], absolute: false))
        ->and(collect($overview['dashboard']['sections'])->pluck('key'))->not->toContain('trip', 'invoices')
        ->and(collect($overview['connected'])->pluck('key'))->not->toContain('trip')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->pluck('key'))->toContain('freight', 'expenses', 'profit', 'invoiced')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->pluck('key'))->not->toContain('outstanding')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'freight')['label'] ?? null)->toBe('Freight total')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'profit')['label'] ?? null)->toBe('Profit')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'profit')['hint'] ?? null)->toBeNull()
        ->and($goodsSection['columns'][2]['label'] ?? null)->toBe('Actual wt / Charged wt (MT)')
        ->and($goodsSection['columns'][2]['nowrap'] ?? null)->toBeTrue()
        ->and(collect($goodsSection['rows'] ?? [])->pluck('weight')->implode(' '))->toContain('/');
});

test('quick bilty ownfleet overview renders stop-wise create details', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);

    TripRouteLeg::query()->create([
        'company_id' => $ctx['company']->id,
        'trip_id' => $trip->id,
        'lorry_receipt_id' => $lr->id,
        'sequence_no' => 1,
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'consignor_party_id' => $lr->consignor_party_id,
        'consignee_party_id' => $lr->consignee_party_id,
        'pickup_date' => tripCompanyToday($ctx),
        'is_return_leg' => false,
        'is_empty_leg' => false,
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Outward machinery crates',
        'package_count' => 10,
        'actual_weight' => 5000,
        'charged_weight' => 5000,
        'freight_rate_type' => FreightRateType::FixedAmount,
        'rate_semantics' => FreightRateSemantics::WeightMt,
        'freight_rate' => 15000,
        'freight_amount' => 15000,
        'goods_value' => 250000,
        'ewaybill_no' => 'EWB123456789012',
        'ewaybill_expiry' => now()->addDays(3)->toDateString(),
        'distance_km' => 120,
        'expected_mileage_km_per_liter' => 4.5,
    ]);

    $overview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());

    $sectionKeys = collect($overview['dashboard']['sections'])->pluck('key');
    $stopsSection = collect($overview['dashboard']['sections'])->firstWhere('key', 'route_stops');

    expect($sectionKeys)->toContain('bilty', 'route_stops', 'expenses')
        ->and($sectionKeys)->not->toContain('goods', 'eway_bills')
        ->and($stopsSection['type'] ?? null)->toBe('stop_cards')
        ->and($stopsSection['badge'] ?? null)->toBe('One way')
        ->and($stopsSection['badge_tone'] ?? null)->toBe('amber')
        ->and($stopsSection['stops'] ?? [])->toHaveCount(1)
        ->and(collect($overview['dashboard']['sections'])->firstWhere('key', 'expenses')['action']['href'] ?? null)->not->toBeEmpty();

    $stop = $stopsSection['stops'][0];
    $fieldLabels = collect($stop['fields'] ?? [])->pluck('label');
    $metaLabels = collect($stop['meta'] ?? [])->pluck('label');

    expect($stop['code'] ?? null)->toBe('Stop 1')
        ->and($stop['highlighted'] ?? false)->toBeTrue()
        ->and($fieldLabels)->toContain('Customer', 'Consignor (From)', 'Consignee (To)', 'Goods type', 'Actual wt / Charged wt (MT)', 'Freight')
        ->and(collect($stop['fields'])->firstWhere('label', 'Goods type')['value'] ?? null)->toBe('Outward machinery crates')
        ->and($metaLabels)->toContain('E-Way Bill', 'Expiry', 'Distance')
        ->and(collect($stop['meta'])->firstWhere('label', 'E-Way Bill')['value'] ?? null)->toBe('EWB123456789012');
});

test('quick bilty broker overview includes hire lifecycle and transporter financial metrics', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt()->with('lorryHire')->first();

    expect($lr)->not->toBeNull();

    TransporterVoucher::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'lorry_hire_id' => $hire->id,
        'voucher_number' => 'TV-QB-REGRESS-1',
        'voucher_date' => now()->toDateString(),
        'transporter_party_id' => $hire->transporter_party_id,
        'vehicle_id' => $hire->vehicle_id,
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance,
        'payment_mode' => VoucherPaymentMode::Cash,
        'status' => VoucherStatus::Pending,
        'created_by_user_id' => $ctx['member']->id,
    ]);

    $lifecycle = app(BiltyLifecycleProjector::class)->project($lr->fresh()->load([
        'lorryHire.vouchers',
        'lorryHire.adjustments',
        'delivery',
        'linkedBiltyMembership.group',
        'brokerInvoiceLines.brokerInvoice',
    ]));

    $stageKeys = collect($lifecycle['stages'])->pluck('key')->values();
    expect($stageKeys)->toContain('hire', 'vouchers', 'delivery')
        ->and($stageKeys)->not->toContain('adjustments'); // hidden until delivery/POD

    $lr->billingCustomer?->forceFill([
        'contact_number' => '9818190758',
        'gstin' => '08AACCB6672L1ZA',
        'address' => 'Demo address for customer, near the long warehouse road',
        'city' => 'Mumbai City',
        'state' => 'Maharashtra',
    ])->save();

    $overview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());

    expect(collect($overview['connected'])->pluck('key'))->not->toContain('hire', 'vouchers');

    $summaryKeys = collect($overview['dashboard']['summary_strip']['items'])->pluck('key');
    $transporterCard = collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'transporter');
    expect($summaryKeys)->toContain('freight', 'charges', 'transporter', 'invoiced')
        ->and($summaryKeys)->not->toContain('transporter_payable', 'transporter_paid')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'freight')['label'] ?? null)->toBe('Customer freight')
        ->and(collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'charges')['label'] ?? null)->toBe('Additional charges')
        ->and($transporterCard['label'] ?? null)->toBe('Transporter')
        ->and($transporterCard['pending'] ?? null)->toBeNull()
        ->and(collect($transporterCard['subs'] ?? [])->pluck('label')->all())->toBe(['Payable', 'Paid']);

    $invoicedCard = collect($overview['dashboard']['summary_strip']['items'])->firstWhere('key', 'invoiced');
    expect($invoicedCard['pending'] ?? null)->toBe('Pending customer invoice');

    $voucherSection = collect($overview['dashboard']['sections'])->firstWhere('key', 'vouchers');
    $voucherRow = collect($voucherSection['rows'] ?? [])->first();
    expect($voucherSection)->not->toBeNull()
        ->and(collect($voucherSection['rows'] ?? [])->pluck('number')->implode(' '))->toContain('TV-QB-REGRESS-1')
        ->and($voucherRow['status'] ?? null)->not->toBeEmpty()
        ->and($voucherRow['show_url'] ?? null)->not->toBeEmpty();

    $biltySection = collect($overview['dashboard']['sections'])->firstWhere('key', 'bilty');
    expect($biltySection['action']['label'] ?? null)->toBe('View')
        ->and($biltySection['action']['href'] ?? null)->not->toBeEmpty()
        ->and($biltySection['action']['print_href'] ?? null)->toBe(route('branch.lorry-receipts.print', [$lr], absolute: false));

    $hireSection = collect($overview['dashboard']['sections'])->firstWhere('key', 'hire');
    expect($hireSection['action']['label'] ?? null)->toBe('View')
        ->and($hireSection['action']['href'] ?? null)->not->toBeEmpty()
        ->and($hireSection['action']['print_href'] ?? null)->toBe(route('branch.broker.lorry-hires.print', [$hire], absolute: false));

    $sectionKeys = collect($overview['dashboard']['sections'])->pluck('key');
    $memoSection = collect($overview['dashboard']['sections'])->firstWhere('key', 'memo');
    $deliverySection = collect($overview['dashboard']['sections'])->firstWhere('key', 'delivery');
    $biltyFields = collect($biltySection['fields'] ?? []);
    $customerField = $biltyFields->firstWhere('label', 'Billing customer');
    $consignorField = $biltyFields->firstWhere('label', 'Consignor');
    $consigneeField = $biltyFields->firstWhere('label', 'Consignee');
    $hireFields = collect($hireSection['fields'] ?? []);
    $transporterField = $hireFields->firstWhere('label', 'Transporter');
    $hireVehicleField = $hireFields->firstWhere('label', 'Vehicle');
    expect($sectionKeys)->toContain('bilty', 'memo', 'delivery')
        ->and($sectionKeys)->not->toContain('parties', 'truck')
        ->and($biltyFields->pluck('label'))->toContain('Billing customer', 'Consignor', 'Consignee', 'Vehicle', 'Driver')
        ->and($biltyFields->firstWhere('label', 'Vehicle')['href'] ?? null)->toBeNull()
        ->and($customerField['value'] ?? null)->not->toBeEmpty()
        ->and($customerField['href'] ?? null)->toBe(route('branch.parties.show', [$lr->billingCustomer], absolute: false))
        ->and($customerField['lines'] ?? [])->toBe(['9818190758', 'GSTIN 08AACCB6672L1ZA'])
        ->and($customerField['address'] ?? null)->toBe('Demo address for customer, near the long warehouse road')
        ->and($customerField['city'] ?? null)->toBe('Mumbai City')
        ->and($customerField['state'] ?? null)->toBe('Maharashtra')
        ->and($consignorField['href'] ?? null)->toBe(route('branch.parties.show', [$lr->consignor], absolute: false))
        ->and($consigneeField['href'] ?? null)->toBe(route('branch.parties.show', [$lr->consignee], absolute: false))
        ->and($transporterField['value'] ?? null)->toBe($hire->transporter?->name)
        ->and($hireVehicleField['href'] ?? null)->toBeNull()
        ->and($transporterField['href'] ?? null)->toBe(route('branch.parties.show', [$hire->transporter], absolute: false))
        ->and($memoSection['action']['href'] ?? null)->toBe(route('branch.broker.lorry-hires.show', [$hire], absolute: false))
        ->and($deliverySection['title'] ?? null)->toBe('Delivery & POD details')
        ->and($deliverySection['action']['href'] ?? null)->toBe(route('branch.broker.lorry-hires.show', [$hire], absolute: false))
        ->and($summaryKeys)->not->toContain('outstanding');

    // Invoiced bilty auto-completes Shortage & other and places it after delivery.
    $lr->forceFill(['status' => LrStatus::Invoiced->value])->save();
    $invoicedLifecycle = app(BiltyLifecycleProjector::class)->project($lr->fresh()->load([
        'lorryHire.vouchers',
        'lorryHire.adjustments',
        'delivery',
        'brokerInvoiceLines.brokerInvoice',
    ]));
    $invoicedKeys = collect($invoicedLifecycle['stages'])->pluck('key')->values();
    $deliveryIndex = $invoicedKeys->search('delivery');
    $adjustmentsIndex = $invoicedKeys->search('adjustments');
    $shortageStage = collect($invoicedLifecycle['stages'])->firstWhere('key', 'adjustments');
    expect($invoicedKeys)->toContain('delivery', 'adjustments')
        ->and($deliveryIndex)->toBeLessThan($adjustmentsIndex)
        ->and($shortageStage['label'] ?? null)->toBe('Shortage & other')
        ->and($shortageStage['status'] ?? null)->toBe('completed');

    $loaded = $lr->fresh()->load([
        'lorryHire.vouchers',
        'brokerInvoiceLines.brokerInvoice.lines',
        'brokerInvoiceLines.brokerInvoice.payments',
    ]);

    $finance = app(QuickBiltyFinancialSummary::class)
        ->summarize($ctx['member'], $ctx['company'], $ctx['branch'], $loaded);

    $keys = collect($finance['metrics'])->pluck('key');
    expect($keys)->toContain('customer_freight', 'transporter_freight', 'transporter_payable');

    $line = app(FtlInvoiceCalculator::class)->lineAmounts([$loaded]);
    $freightMetric = collect($finance['metrics'])->firstWhere('key', 'customer_freight');
    expect($freightMetric['amount'])->toBe($line[(string) $lr->id]['freight_amount']);
});

test('quick bilty partload overview hides ftl trip stages and respects payment term notes', function () {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);

    $overview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());

    $stageKeys = collect($overview['lifecycle']['stages'])->pluck('key');
    // Default origin path (no inward): bilty → challan dispatch → payment (Paid term skips invoice).
    expect($overview['lifecycle']['path'])->toBe('direct_challan')
        ->and($stageKeys->all())->toBe(['bilty', 'challan', 'settlement'])
        ->and($stageKeys)->not->toContain('trip', 'hire', 'inward', 'pending_delivery')
        ->and(collect($overview['dashboard']['sections'])->pluck('key'))->toContain('partload_challans')
        ->and(collect($overview['dashboard']['sections'])->pluck('key'))->not->toContain('partload_inwards', 'partload_dr', 'partload_main_challans')
        ->and(collect($overview['dashboard']['sections'])->firstWhere('key', 'partload_challans')['title'] ?? null)->toBe('Challan')
        ->and(collect($overview['dashboard']['sections'])->firstWhere('key', 'bilty')['action']['print_href'] ?? null)->toBe(route('branch.partload.bilties.print', [$lr], absolute: false))
        ->and(collect($overview['connected'])->pluck('key')->all())->toBe([])
        ->and(collect($overview['dashboard']['summary_strip']['items'])->pluck('key'))->not->toContain('invoiced')
        ->and($overview['financial']['notes'])->toContain('Partload payment term: Paid');
});

test('quick bilty partload challan section shows draft until dispatch then created', function () {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'additional_charges' => [['description' => 'Bilty Charge', 'amount' => '25.00']],
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Partload cartons',
            'package_count' => 5,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1500,
            'freight_amount' => 1500,
        ]],
    ]);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'truck_freight' => 200,
    ]);

    $savedOverview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());
    $savedRow = collect($savedOverview['dashboard']['sections'])->firstWhere('key', 'partload_challans')['rows'][0] ?? [];
    expect($savedRow['status'] ?? null)->toBe('Created');

    $challan->forceFill(['dispatched_at' => null])->save();
    $draftOverview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());
    $draftSection = collect($draftOverview['dashboard']['sections'])->firstWhere('key', 'partload_challans');
    $draftRow = $draftSection['rows'][0] ?? [];
    $chargeSection = collect($draftOverview['dashboard']['sections'])->firstWhere('key', 'partload_bilty_charges');

    expect($draftOverview['lifecycle']['path'])->toBe('direct_challan')
        ->and(collect($draftOverview['lifecycle']['stages'])->pluck('key')->all())->toBe(['bilty', 'challan', 'invoice', 'settlement'])
        ->and(collect($draftOverview['lifecycle']['stages'])->firstWhere('key', 'challan')['status'] ?? null)->toBe('in_progress')
        ->and(collect($draftOverview['dashboard']['sections'])->pluck('key'))->not->toContain('partload_main_challans')
        ->and($draftSection['title'] ?? null)->toBe('Challan')
        ->and($draftRow['status'] ?? null)->toBe('Draft')
        ->and($draftRow['date'] ?? null)->toBe($challan->challan_date?->toDateString())
        ->and($draftRow['truck'] ?? null)->toBe($ctx['vehicle']->registration_number)
        ->and($draftRow['driver'] ?? null)->toBe($ctx['primaryDriver']->name)
        ->and($draftRow['total_charges'] ?? null)->toBe((string) $challan->total_amount)
        ->and($draftRow['show_url'] ?? null)->toBe(route('branch.partload.challans.show', [$challan], absolute: false))
        ->and($draftRow['print_url'] ?? null)->toBe(route('branch.partload.challans.print', [$challan], absolute: false))
        ->and($chargeSection['rows'][0]['description'] ?? null)->toBe('Bilty Charge')
        ->and($chargeSection['rows'][0]['amount'] ?? null)->toBe('25.00')
        ->and(collect($draftOverview['connected'])->pluck('key')->all())->toBe(['invoices'])
        ->and(collect($draftOverview['dashboard']['summary_strip']['items'])->pluck('key'))->toContain('invoiced');

    app(PartloadChallanService::class)->dispatch($challan->fresh(), $ctx['member']);

    $createdOverview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());
    $createdRow = collect($createdOverview['dashboard']['sections'])->firstWhere('key', 'partload_challans')['rows'][0] ?? [];

    expect($createdRow['status'] ?? null)->toBe('Created')
        ->and(collect($createdOverview['lifecycle']['stages'])->firstWhere('key', 'challan')['status'] ?? null)->toBe('completed')
        ->and(collect($createdOverview['lifecycle']['stages'])->pluck('key'))->not->toContain('main_challan');
});

test('quick bilty partload main challan path keeps challan in progress until main dispatch', function () {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToBeBilled);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'truck_freight' => 300,
    ]);

    $main = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 800,
    ]);

    $createdOverview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());
    $challanSection = collect($createdOverview['dashboard']['sections'])->firstWhere('key', 'partload_challans');
    $mainSection = collect($createdOverview['dashboard']['sections'])->firstWhere('key', 'partload_main_challans');
    $mainRow = $mainSection['rows'][0] ?? [];

    expect($createdOverview['lifecycle']['path'])->toBe('direct_main')
        ->and(collect($createdOverview['lifecycle']['stages'])->pluck('key')->all())->toBe(['bilty', 'challan', 'main_challan', 'invoice', 'settlement'])
        ->and(collect($createdOverview['lifecycle']['stages'])->firstWhere('key', 'challan')['status'] ?? null)->toBe('completed')
        ->and(collect($createdOverview['lifecycle']['stages'])->firstWhere('key', 'main_challan')['status'] ?? null)->toBe('completed')
        ->and($challanSection['title'] ?? null)->toBe('Challan')
        ->and($mainSection['title'] ?? null)->toBe('Main challan')
        ->and($mainRow['status'] ?? null)->toBe('Created')
        ->and($mainRow['status'] ?? null)->not->toBe('Draft')
        ->and($mainRow['date'] ?? null)->toBe($main->main_challan_date?->toDateString())
        ->and($mainRow['truck'] ?? null)->toBe($ctx['vehicle']->registration_number)
        ->and($mainRow['driver'] ?? null)->toBe($ctx['primaryDriver']->name)
        ->and($mainRow['total_charges'] ?? null)->toBe((string) $main->fresh()->total_amount)
        ->and($mainRow['show_url'] ?? null)->toBe(route('branch.partload.main-challans.show', [$main], absolute: false))
        ->and($mainRow['print_url'] ?? null)->toBe(route('branch.partload.main-challans.print', [$main], absolute: false))
        ->and(collect($createdOverview['connected'])->pluck('key')->all())->toBe(['invoices']);

    app(PartloadMainChallanService::class)->dispatch($main->fresh(), $ctx['member']);

    $dispatchedOverview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());
    $dispatchedMain = collect($dispatchedOverview['dashboard']['sections'])->firstWhere('key', 'partload_main_challans')['rows'][0] ?? [];
    $dispatchedChallan = collect($dispatchedOverview['dashboard']['sections'])->firstWhere('key', 'partload_challans')['rows'][0] ?? [];

    expect(collect($dispatchedOverview['lifecycle']['stages'])->firstWhere('key', 'challan')['status'] ?? null)->toBe('completed')
        ->and(collect($dispatchedOverview['lifecycle']['stages'])->firstWhere('key', 'main_challan')['status'] ?? null)->toBe('completed')
        ->and($dispatchedMain['status'] ?? null)->toBe('Created')
        ->and($dispatchedMain['status'] ?? null)->not->toBe('Draft')
        ->and($dispatchedChallan['status'] ?? null)->toBe('Created');
});

test('quick bilty search auto opens an exact match and lists likely matches', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    $exact = tripCreateOwnFleetLr($ctx);
    $likely = tripCreateOwnFleetLr($ctx);
    $exact->forceFill(['lr_number' => 'QB-10'])->save();
    $likely->forceFill(['lr_number' => 'QB-100'])->save();

    $search = app(QuickBiltySearchService::class);
    $uniqueHits = $search->search($ctx['member'], $ctx['company'], $ctx['branch'], 'QB-100');
    $exactHits = $search->search($ctx['member'], $ctx['company'], $ctx['branch'], 'QB-10');
    $partialHits = $search->search($ctx['member'], $ctx['company'], $ctx['branch'], 'QB-1');

    expect($search->autoOpenHit($uniqueHits, 'QB-100')['id'] ?? null)->toBe($likely->id)
        ->and($search->autoOpenHit($exactHits, 'QB-10')['id'] ?? null)->toBe($exact->id)
        ->and($search->autoOpenHit($partialHits, 'QB-1'))->toBeNull()
        ->and(collect($exactHits)->pluck('id')->all())->toContain($exact->id, $likely->id)
        ->and(collect($partialHits)->pluck('id')->all())->toContain($exact->id, $likely->id);

    quickBiltyHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.quick-bilty-search.index', ['q' => 'QB-100']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/quick-bilty-search/index')
            ->where('overview.identity.id', $likely->id)
            ->has('results', 1));

    quickBiltyHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.quick-bilty-search.index', ['q' => 'QB-10']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/quick-bilty-search/index')
            ->where('overview.identity.id', $exact->id)
            ->has('results', 2));

    quickBiltyHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.quick-bilty-search.index', ['q' => 'QB-1']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/quick-bilty-search/index')
            ->where('overview', null)
            ->has('results', 2));
});

test('quick bilty search denies users without lr.view', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    $user = rbacCustomBranchPersona(
        $ctx,
        'quick-bilty-no-lr-'.Str::lower(Str::random(6)),
        'Quick Bilty No LR',
        [PermissionCodes::PLATFORM_VIEW],
    );

    // Domain gate (no HTTP session claim dependency).
    expect(app(QuickBiltySearchService::class)->canAccess(
        $user,
        $ctx['company'],
        $ctx['branch'],
    ))->toBeFalse();
});

test('quick bilty invoice card includes print url when viewer may print', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = brokerDeliverLr($hire->lorryReceipt, $ctx);
    $invoice = ftlTestCreate($ctx, [$lr->id], [
        'billing_customer_party_id' => $lr->billing_customer_party_id,
    ]);

    $overview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());
    $invoiceRecord = collect(collect($overview['connected'])->firstWhere('key', 'invoices')['records'] ?? [])->first();

    expect($invoiceRecord['show_url'] ?? null)->toBe(route('branch.broker.invoices.show', [$invoice], absolute: false))
        ->and($invoiceRecord['print_url'] ?? null)->toBe(route('branch.broker.invoices.print', [$invoice], absolute: false));
});

test('quick bilty omits separate trip card and connected trip section', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = tripCreateOwnFleetLr($ctx);

    $overview = app(QuickBiltyOverviewAssembler::class)
        ->assemble($ctx['member'], $ctx['company'], $ctx['branch'], $lr->fresh());

    expect(collect($overview['dashboard']['sections'])->pluck('key'))->not->toContain('trip', 'invoices')
        ->and(collect($overview['connected'])->pluck('key'))->not->toContain('trip', 'expenses', 'parties');
});

test('quick bilty search finds records by vehicle party and excludes deleted bilties', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = tripCreateOwnFleetLr($ctx);
    $vehicleNumber = (string) $ctx['vehicle']->registration_number;
    $partyName = (string) $lr->fresh(['billingCustomer'])?->billingCustomer?->name;

    $search = app(QuickBiltySearchService::class);
    $vehicleHits = $search->search($ctx['member'], $ctx['company'], $ctx['branch'], $vehicleNumber);
    $partyHits = $search->search($ctx['member'], $ctx['company'], $ctx['branch'], $partyName);

    expect(collect($vehicleHits)->pluck('id'))->toContain($lr->id)
        ->and(collect($partyHits)->pluck('id'))->toContain($lr->id);

    $lr->delete();

    expect($search->search($ctx['member'], $ctx['company'], $ctx['branch'], (string) $lr->lr_number))->toBe([])
        ->and($search->search($ctx['member'], $ctx['company'], $ctx['branch'], $vehicleNumber))->toBe([]);
});

test('quick bilty search isolates tenant branch data', function () {
    $ctxA = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctxA['company'], $ctxA['branch']);
    $lrA = tripCreateOwnFleetLr($ctxA);

    $ctxB = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctxB['company'], $ctxB['branch']);

    $hits = app(QuickBiltySearchService::class)
        ->search($ctxB['member'], $ctxB['company'], $ctxB['branch'], (string) $lrA->lr_number);

    expect(collect($hits)->pluck('id'))->not->toContain($lrA->id);
});

test('quick bilty search finds invoice and challan numbers only with matching permissions', function () {
    $invoiceCtx = ftlTestWorkspace();
    $invoiceLr = ftlTestDeliveredOwnFleetLr($invoiceCtx);
    $invoice = ftlTestCreate($invoiceCtx, [$invoiceLr->id], [
        'invoice_number' => 'INV-QB-SEARCH-9',
    ]);
    $search = app(QuickBiltySearchService::class);

    expect(collect($search->search(
        $invoiceCtx['member'],
        $invoiceCtx['company'],
        $invoiceCtx['branch'],
        (string) $invoice->invoice_number,
    ))->pluck('id'))->toContain($invoiceLr->id);

    $invoiceDenied = rbacCustomBranchPersona(
        $invoiceCtx,
        'quick-bilty-no-invoice-'.Str::lower(Str::random(6)),
        'Quick Bilty No Invoice',
        [PermissionCodes::LR_VIEW, PermissionCodes::PLATFORM_VIEW],
    );
    expect($search->search(
        $invoiceDenied,
        $invoiceCtx['company'],
        $invoiceCtx['branch'],
        (string) $invoice->invoice_number,
    ))->toBe([]);

    $partloadCtx = partloadWorkspace();
    tripActivate($partloadCtx['company'], $partloadCtx['branch']);
    $partloadLr = partloadCreateBilty($partloadCtx);
    $challan = app(PartloadChallanService::class)->create(
        $partloadCtx['company'],
        $partloadCtx['branch'],
        $partloadCtx['member'],
        [
            'from_station_id' => $partloadCtx['fromStation']->id,
            'to_station_id' => $partloadCtx['toStation']->id,
            'vehicle_id' => $partloadCtx['vehicle']->id,
            'driver_party_id' => $partloadCtx['primaryDriver']->id,
            'lorry_receipt_ids' => [$partloadLr->id],
            'truck_freight' => 300,
        ],
    );
    $challan->forceFill(['challan_number' => 'CH-QB-SEARCH-9'])->save();

    expect(collect($search->search(
        $partloadCtx['member'],
        $partloadCtx['company'],
        $partloadCtx['branch'],
        (string) $challan->fresh()->challan_number,
    ))->pluck('id'))->toContain($partloadLr->id)
        ->and(collect($search->search(
            $partloadCtx['member'],
            $partloadCtx['company'],
            $partloadCtx['branch'],
            (string) $partloadCtx['vehicle']->registration_number,
        ))->pluck('id'))->toContain($partloadLr->id);

    $challanDenied = rbacCustomBranchPersona(
        $partloadCtx,
        'quick-bilty-no-challan-'.Str::lower(Str::random(6)),
        'Quick Bilty No Challan',
        [PermissionCodes::LR_VIEW, PermissionCodes::PLATFORM_VIEW],
    );
    expect($search->search(
        $challanDenied,
        $partloadCtx['company'],
        $partloadCtx['branch'],
        'CH-QB-SEARCH-9',
    ))->toBe([]);
});

test('quick bilty search rejects oversized queries', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    quickBiltyHttpAs($ctx['member'], $ctx);

    $this->getJson(route('branch.quick-bilty-search.results', ['q' => str_repeat('A', 101)]))
        ->assertUnprocessable();
});
