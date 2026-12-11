<?php

declare(strict_types=1);

use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\LorryHire\LorryHireAmountVerifier;
use App\Domains\Broker\LorryHire\LorryHireNegativeBalanceService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Freight\FreightCalculator;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\OwnFleet\Trip\Exceptions\TripConflictException;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BankCashAccount;
use App\Models\Company;
use App\Models\GstRate;
use App\Models\LorryHire;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';
require_once dirname(__DIR__, 2).'/Support/BrokerLorryHireHelpers.php';
require_once dirname(__DIR__, 2).'/Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
    TenantContextHolder::clear();
});

test('FIN-001: business-date defaults resolve in company timezone across UTC midnight boundary', function (): void {
    // 2026-12-04 20:00:00 UTC == 2026-12-05 01:30:00 IST == 2026-12-04 15:00:00 America/New_York
    $utcBoundary = CarbonImmutable::parse('2026-12-04 20:00:00', 'UTC');
    CarbonImmutable::setTestNow($utcBoundary);
    Carbon::setTestNow($utcBoundary);

    $istCompany = new Company(['timezone' => 'Asia/Kolkata']);
    $nyCompany = new Company(['timezone' => 'America/New_York']);
    $invalidCompany = new Company(['timezone' => 'Invalid/Zone']);

    expect(CompanyBusinessClock::today($istCompany, $utcBoundary))->toBe('2026-12-05')
        ->and(CompanyBusinessClock::today($nyCompany, $utcBoundary))->toBe('2026-12-04')
        ->and(CompanyBusinessClock::today($invalidCompany, $utcBoundary))->toBe('2026-12-05')
        ->and(CompanyBusinessClock::dateString($istCompany, $utcBoundary))->toBe('2026-12-05');

    // Operational LR, Enquiry, Partload DR, Partload Invoice default dates respect company timezone
    $ctx = partloadWorkspace();
    partloadGrantPermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::ENQUIRY_VIEW,
        PermissionCodes::ENQUIRY_CREATE,
        PermissionCodes::INVOICE_CREATE,
    ]);

    $ctx['company']->forceFill(['timezone' => 'Asia/Kolkata'])->save();

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'number_mode' => 'auto',
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        // Unified FTL invoices accept Partload To-Be-Billed only (Paid / To Pay settle at DR).
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Midnight IST Cartons',
            'package_count' => 2,
            'actual_weight' => 50,
            'charged_weight' => 50,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '800.00',
        ]],
    ]);

    expect($lr->lr_date?->toDateString())->toBe('2026-12-05');

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'IST Counter Cash',
        'is_active' => true,
    ]);

    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $ctx['customer']->id,
        'freight' => '0.00',
    ]);

    expect($dr->dr_date?->toDateString())->toBe('2026-12-05');

    $lr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'invoice_date' => '2026-12-05',
    ]);

    expect($invoice->invoice_date->toDateString())->toBe('2026-12-05');

    $payment = app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '400.00',
        'bank_cash_account_id' => $bank->id,
        'payment_mode' => 'cash',
    ]);

    expect($payment->payment_date->toDateString())->toBe('2026-12-05');
});

test('FIN-002: DecimalMoney, Delivery Receipt GST, BiltyPrintConfig, LorryHireAmountVerifier, and proportional negative balance allocation eliminate float drift', function (): void {
    // IEEE-754 classic failure cases
    expect(DecimalMoney::sum(['0.10', '0.20'], 2))->toBe('0.30')
        ->and(DecimalMoney::roundHalfUp('1.005', 2))->toBe('1.01')
        ->and(DecimalMoney::roundHalfUp('-1.005', 2))->toBe('-1.01')
        ->and(DecimalMoney::percentage('100.50', '5.0000', 2))->toBe('5.03')
        ->and(DecimalMoney::normalize(19.99 * 100, 0))->toBe('1999')
        ->and(DecimalMoney::normalize('1,234.567', 2))->toBe('1234.57');

    // FreightCalculator half-up precision
    $calculator = new FreightCalculator;
    expect($calculator->compute(FreightRateType::PerKg, '10.05', actualWeight: '10.05'))->toBe('101.00')
        ->and($calculator->compute(FreightRateType::PerKg, '1.005', actualWeight: '1.00'))->toBe('1.01');

    // BiltyPrintConfig half-up exemption & GST
    $exemptAtLimit = BiltyPrintConfig::calculatePrintGstSummary('750.00', '5.0000', '750.00', 'Consignee');
    $taxableAboveLimit = BiltyPrintConfig::calculatePrintGstSummary('750.50', '5.0000', '750.00', 'Consignee');
    expect($exemptAtLimit['exempted'])->toBeTrue()
        ->and($exemptAtLimit['gst_amount'])->toBe(0.0)
        ->and($taxableAboveLimit['exempted'])->toBeFalse()
        ->and($taxableAboveLimit['gst_amount'])->toBe(37.53)
        ->and($taxableAboveLimit['grand_total'])->toBe(788.03);

    // Partload Delivery Receipt exact decimal GST and total
    $ctx = partloadWorkspace();
    partloadGrantPermissions();
    $rate5 = GstRate::query()->create([
        'code' => 'GST5',
        'label' => 'GST 5%',
        'rate_percent' => '5.0000',
        'effective_from' => '2020-01-01',
        'is_active' => true,
    ]);
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '27AGIPD3853A1Z1',
        'gst_rate_id' => $rate5->id,
        'gst_rate_snapshot' => $rate5->toSnapshot(),
        'gst_exemption_limit' => '750.00',
    ])->save();

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'number_mode' => 'auto',
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Precision decimal cargo',
            'package_count' => 1,
            'actual_weight' => '10.100',
            'charged_weight' => '10.100',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '750.30',
        ]],
    ]);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Decimal Cash',
        'is_active' => true,
    ]);

    $inwardLine = partloadDeliveryInwardLine($ctx, $lr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_id' => $lr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Cash->value,
        'bank_cash_account_id' => $bank->id,
        'freight' => '750.30',
        'handling_charge' => '0.20', // grossSum = 750.50 (> 750.00 exemption!) -> 5% = 37.525 -> 37.53
        'less_amount' => '0.10',
        'gst_on' => 'total_charge',
        'gst_pay_by' => 'Consignee',
    ]);

    expect((string) $dr->gst_amount)->toBe('37.53')
        ->and((string) $dr->final_amount)->toBe('750.40');

    // LorryHireAmountVerifier exact decimal check (no float tolerance drift)
    LorryHireAmountVerifier::verify([
        'is_fixed_amount' => false,
        'tr_fr_rate' => '19.9900',
        'loading_weight' => '10.125',
        'unloading_weight' => '10.125',
        'tr_amount' => '202.40', // 19.99 * 10.125 = 202.39875 -> 202.40
        'tds_amount' => '2.02',
        'advance_amount' => '100.00',
        'voucher_payments_total' => '100.00',
        'negative_adjusted_amount' => '0.00',
        'balance_amount' => '100.38',
    ]);

    expect(fn () => LorryHireAmountVerifier::verify([
        'is_fixed_amount' => true,
        'tr_amount' => '100.00',
        'advance_amount' => '50.00',
        'voucher_payments_total' => '50.00',
        'balance_amount' => '49.95',
    ]))->toThrow(InvalidArgumentException::class);

    // LorryHireNegativeBalanceService proportional allocation keeps exact penny sum
    $negSvc = new ReflectionClass(LorryHireNegativeBalanceService::class);
    $allocate = $negSvc->getMethod('allocateDeficitProportionally');
    $allocate->setAccessible(true);
    $instance = app(LorryHireNegativeBalanceService::class);

    $fakeNegatives = [
        ['hire' => new LorryHire, 'outstanding' => '-10.00'],
        ['hire' => new LorryHire, 'outstanding' => '-10.00'],
        ['hire' => new LorryHire, 'outstanding' => '-10.00'],
    ];
    /** @var list<string> $shares */
    $shares = $allocate->invoke($instance, $fakeNegatives, '10.00', '30.00');
    expect($shares)->toBe(['3.34', '3.33', '3.33'])
        ->and(DecimalMoney::sum($shares, 2))->toBe('10.00');

    // PartloadChallanService aggregates weights & amounts without float drift
    $lr2 = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr2->id],
        'truck_freight' => '1000.10',
        'labour_charge' => '0.20',
    ]);
    expect((string) $challan->truck_freight)->toBe('1000.10')
        ->and((string) $challan->labour_charge)->toBe('0.20');
});

test('FIN-003: duplicate DR, LorryHire, Trip, Vehicle allocation, and Invoice overpayment locks protect financial state', function (): void {
    // 1. Duplicate Partload Delivery Receipt & Invoice overpayment guard
    $pl = partloadWorkspace();
    partloadGrantPermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_EDIT,
    ]);

    // Duplicate-DR guard uses To Pay (settled at delivery). Invoice overpayment uses TBB.
    $lrPlDr = partloadCreateBilty($pl, PartloadFreightPaymentTerm::ToPay);
    $inwardLine = partloadDeliveryInwardLine($pl, $lrPlDr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($pl['company'], $pl['branch'], $pl['member'], [
        'lorry_receipt_id' => $lrPlDr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $pl['customer']->id,
        'freight' => '1500.00',
    ]);

    expect(fn () => app(PartloadDeliveryReceiptService::class)->create($pl['company'], $pl['branch'], $pl['member'], [
        'lorry_receipt_id' => $lrPlDr->id,
        'partload_inward_line_id' => $inwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $pl['customer']->id,
        'freight' => '1500.00',
    ]))->toThrow(PartloadConflictException::class);

    $bank = BankCashAccount::query()->create([
        'company_id' => $pl['company']->id,
        'branch_id' => $pl['branch']->id,
        'account_kind' => 'bank',
        'name' => 'Settlement Bank',
        'is_active' => true,
    ]);

    $lrPl = partloadCreateBilty($pl, PartloadFreightPaymentTerm::ToBeBilled);
    $lrPl->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($pl['company']);
    $inv = $ftl->create($pl['member'], $pl['company'], $pl['branch'], [
        'billing_customer_party_id' => $pl['customer']->id,
        'lorry_receipt_ids' => [$lrPl->fresh()->id],
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'invoice_date' => tripCompanyToday($pl),
    ]);

    expect(fn () => app(BrokerInvoiceService::class)->recordPayment($inv, $pl['member'], [
        'amount_received' => bcadd((string) $inv->balance_due, '0.01', 2),
        'bank_cash_account_id' => $bank->id,
    ]))->toThrow(BrokerConflictException::class);

    app(BrokerInvoiceService::class)->recordPayment($inv, $pl['member'], [
        'amount_received' => (string) $inv->balance_due,
        'bank_cash_account_id' => $bank->id,
    ]);
    expect((string) $inv->fresh()->payment_status->value)->toBe('paid');

    // 2. Duplicate Broker LorryHire guard
    $br = brokerWorkspace();
    tripActivate($br['company'], $br['branch']);
    $hire = brokerCreateLorryHire($br);
    $lrBr = $hire->lorryReceipt()->firstOrFail();

    expect(fn () => app(LorryHireService::class)->createFromLorryReceipt(
        $lrBr,
        $br['member'],
        brokerHirePayloadFromLr($lrBr),
    ))->toThrow(BrokerConflictException::class);

    // 3. Duplicate OwnFleet Trip & Double Own-Vehicle allocation guard
    $of = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($of['company'], $of['branch']);
    $trip1 = tripCreatePendingTrip($of);
    $lr1 = $trip1->lorryReceipt()->firstOrFail();

    expect(fn () => app(TripService::class)->createFromLorryReceipt($lr1, $of['member'], [
        'vehicle_id' => $of['vehicle']->id,
    ]))->toThrow(TripConflictException::class);

    $lr2 = tripCreateOwnFleetLr($of);
    expect(fn () => app(TripService::class)->createFromLorryReceipt($lr2, $of['member'], [
        'vehicle_id' => $of['vehicle']->id,
    ]))->toThrow(ValidationException::class);
});
