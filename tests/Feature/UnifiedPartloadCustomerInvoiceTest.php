<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceEligibility;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartloadMainChallan;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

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

function actAsPartloadBranch(array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('delivered partload bilty can be invoiced via unified create invoice into broker_invoices and listed on customer invoices', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Partload->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_EDIT,
        PermissionCodes::INVOICE_PRINT,
    ]);

    actAsPartloadBranch($ctx);

    $customer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Partload Billing Customer',
            'contact_number' => '9800088011',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignor->value],
            ['role' => PartyRoleType::Consignee->value],
        ],
        remark: 'Partload unified invoice customer',
    );

    $deliveredLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 4,
            'actual_weight' => '200.00',
            'charged_weight' => '200.00',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '2500.00',
        ]],
    ]);

    $deliveredLr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    $pendingLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Pending Cartons',
            'package_count' => 2,
            'actual_weight' => '100.00',
            'charged_weight' => '100.00',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '1200.00',
        ]],
    ]);

    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('urls.create', route('branch.ftl-invoices.create', absolute: false))
            ->where('urls.create_partload', null));

    actAsPartloadBranch($ctx);
    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $customer->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('groups', 1)
            ->where('groups.0.bilties.0.id', $deliveredLr->id));

    actAsPartloadBranch($ctx);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$pendingLr->id],
        'invoice_number' => 'PL-INV-FAIL',
        'suggested_invoice_number' => 'PL-INV-FAIL',
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ])->assertSessionHasErrors('lorry_receipt_ids');

    actAsPartloadBranch($ctx);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_number' => '1',
        'suggested_invoice_number' => '1',
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $invoice = BrokerInvoice::query()
        ->where('company_id', $ctx['company']->id)
        ->first();

    expect($invoice)->not->toBeNull();
    expect($deliveredLr->fresh()?->status)->toBe(LrStatus::Invoiced);

    actAsPartloadBranch($ctx);
    $this->get(route('branch.invoices.index', ['source' => 'partload']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 1)
            ->where('invoices.data.0.id', $invoice->id)
            ->where('invoices.data.0.source_label', 'Partload'));

    actAsPartloadBranch($ctx);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk();
});

test('partload invoice eligibility follows challan dispatch, draft-to-main-challan, and to-be-billed rules', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Partload->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_CREATE,
        PermissionCodes::LR_VIEW,
        PermissionCodes::PARTLOAD_CHALLAN_CREATE,
        PermissionCodes::PARTLOAD_CHALLAN_VIEW,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
    ]);

    $customer = tripCreateBillingCustomer($ctx);

    $createBilty = function (PartloadFreightPaymentTerm $term) use ($ctx, $customer) {
        return app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
            'workflow_context' => LrWorkflowContext::Partload->value,
            'billing_customer_party_id' => $customer->id,
            'consignor_party_id' => $customer->id,
            'consignee_party_id' => $customer->id,
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'freight_payment_term' => $term->value,
            'goods' => [[
                'goods_description' => 'Cartons',
                'actual_weight' => '1000.000',
                'charged_weight' => '1000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '1500.00',
            ]],
        ]);
    };

    $dispatchedToPayLr = $createBilty(PartloadFreightPaymentTerm::ToPay);
    $draftPaidLr = $createBilty(PartloadFreightPaymentTerm::Paid);
    $draftTbbLr = $createBilty(PartloadFreightPaymentTerm::ToBeBilled);
    $dispatchedTbbLr = $createBilty(PartloadFreightPaymentTerm::ToBeBilled);

    $makeChallan = function (string $number, PartloadChallanStatus $status, $lr) use ($ctx, $customer): PartloadChallan {
        $challan = PartloadChallan::query()->create([
            'company_id' => $ctx['company']->id,
            'branch_id' => $ctx['branch']->id,
            'challan_number' => $number,
            'challan_date' => now()->toDateString(),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $customer->id,
            'ownership_mode' => $ctx['vehicle']->ownership,
            'status' => $status,
            'dispatched_at' => $status === PartloadChallanStatus::InProgress ? now() : null,
        ]);
        PartloadChallanLine::query()->create([
            'company_id' => $ctx['company']->id,
            'partload_challan_id' => $challan->id,
            'lorry_receipt_id' => $lr->id,
            'to_station_id' => $ctx['toStation']->id,
            'position' => 1,
            'loaded_packages' => 0,
            'loaded_weight' => '1000.000',
        ]);

        return $challan;
    };

    // 1. Dispatched challan with To Pay -> must NOT show on invoice
    $makeChallan('CH-DISP-TOPAY', PartloadChallanStatus::InProgress, $dispatchedToPayLr);
    $dispatchedToPayLr->forceFill(['status' => LrStatus::InProgress])->save();

    // 2. Created challan with Paid bilty -> shows on Main Challan, must NOT show on invoice even after Main Challan
    $draftPaidChallan = $makeChallan('CH-DRAFT-PAID', PartloadChallanStatus::Created, $draftPaidLr);

    // 3. Created challan with To Be Billed bilty -> NOT on invoice yet; shows on Main Challan first
    $draftTbbChallan = $makeChallan('CH-DRAFT-TBB', PartloadChallanStatus::Created, $draftTbbLr);

    // 4. Dispatched challan with To Be Billed bilty -> shows on invoice immediately
    $makeChallan('CH-DISP-TBB', PartloadChallanStatus::InProgress, $dispatchedTbbLr);
    $dispatchedTbbLr->forceFill(['status' => LrStatus::InProgress])->save();

    $eligibility = app(FtlInvoiceEligibility::class);
    $eligibleIdsBeforeMain = $eligibility
        ->eligibleReceipts($ctx['company'], $ctx['branch'], $customer->id, [LrWorkflowContext::Partload])
        ->pluck('id')
        ->all();

    expect($eligibleIdsBeforeMain)->toContain($dispatchedTbbLr->id)
        ->toContain($draftTbbLr->id)
        ->not->toContain($dispatchedToPayLr->id)
        ->not->toContain($draftPaidLr->id);

    // Both Created challans appear in Main Challan eligible list
    $mainEligibleIds = app(PartloadMainChallanService::class)
        ->eligibleChallans($ctx['company'], $ctx['branch'])
        ->pluck('id')
        ->all();
    expect($mainEligibleIds)->toContain($draftPaidChallan->id)
        ->toContain($draftTbbChallan->id);

    // Attach both Created challans to a Main Challan -> only To Be Billed shows on invoice (Paid still excluded)
    $mainChallan = PartloadMainChallan::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'main_challan_number' => 'MC-1',
        'main_challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $customer->id,
        'ownership_mode' => $ctx['vehicle']->ownership,
        'status' => PartloadMainChallanStatus::Created,
    ]);
    $draftPaidChallan->forceFill(['partload_main_challan_id' => $mainChallan->id])->save();
    $draftTbbChallan->forceFill(['partload_main_challan_id' => $mainChallan->id])->save();

    $eligibleIdsAfterMain = $eligibility
        ->eligibleReceipts($ctx['company'], $ctx['branch'], $customer->id, [LrWorkflowContext::Partload])
        ->pluck('id')
        ->all();
    expect($eligibleIdsAfterMain)->toContain($draftTbbLr->id)
        ->toContain($dispatchedTbbLr->id)
        ->not->toContain($draftPaidLr->id)
        ->not->toContain($dispatchedToPayLr->id);

    // Can create an invoice directly for the Created and Dispatched To-Be-Billed Bilties
    actAsPartloadBranch($ctx);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$dispatchedTbbLr->id, $draftTbbLr->id],
        'invoice_number' => '1',
        'suggested_invoice_number' => '1',
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($dispatchedTbbLr->fresh()?->status)->toBe(LrStatus::Invoiced);
    expect($draftTbbLr->fresh()?->status)->toBe(LrStatus::Invoiced);
});
