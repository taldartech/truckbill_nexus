<?php

use App\Domains\Broker\Adjustment\BrokerAdjustmentService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('memo copy report PDF download uses company print configuration memo template', function (string $templateKey): void {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value], ['lorry_hire_voucher']);
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-RPT-CFG-01');

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::MemoPod->value,
        $templateKey,
    );

    rbacHttpAs($ctx['member'], $ctx);

    $this->get(route('branch.broker.reports.memo-copy-print', [
        'memo_number' => 'MEMO-RPT-CFG-01',
    ]))
        ->assertRedirect(route('branch.documents.pdf', [
            'subjectType' => 'memo_pod',
            'subjectId' => $hire->id,
        ]));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.documents.pdf', [
        'subjectType' => 'memo_pod',
        'subjectId' => $hire->id,
    ]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Print-Template-Key', $templateKey);
})->with([
    'broker_classic',
    'standard',
    'pod',
]);

test('broker classic memo PDF payload uses legacy classic memo layout style', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value], ['lorry_hire_voucher']);
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-CLASSIC-LAYOUT-01');

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::MemoPod->value,
        'broker_classic',
    );

    $document = app(DocumentPrintDataProvider::class)->build(
        $ctx['company'],
        $ctx['branch'],
        'memo_pod',
        (string) $hire->id,
        $ctx['member'],
    );

    expect($document['template_key'] ?? null)->toBe('broker_classic');
    expect($document['pages'][0]['layout_style'] ?? null)->toBe('broker_classic_memo');
    expect($document['pages'][0]['classic_memo']['detail_columns'] ?? [])->toContain('S.Tax');
    expect($document['pages'][0]['classic_memo']['declaration'] ?? '')->toContain('GST');
});

test('party bill PDF download uses company customer invoice print configuration', function (string $templateKey): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx);
    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$hire->lorry_receipt_id],
    ]);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::CustomerInvoice->value,
        $templateKey,
    );

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.index', [
        'report' => 'party_bill',
        'party_id' => $customer->id,
        'invoice_id' => $invoice->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.party_bill.meta.print_url', route('branch.documents.pdf', [
                'subjectType' => 'broker_invoice',
                'subjectId' => $invoice->id,
            ], absolute: false)));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.documents.pdf', [
        'subjectType' => 'broker_invoice',
        'subjectId' => $invoice->id,
    ]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Print-Template-Key', $templateKey);

    $document = app(DocumentPrintDataProvider::class)->build(
        $ctx['company'],
        $ctx['branch'],
        'broker_invoice',
        (string) $invoice->id,
        $ctx['member'],
    );

    if ($templateKey === 'broker_classic') {
        expect($document['title'] ?? null)->toBe('TRANSPORTATION BILL');
        expect($document['pages'][0]['layout_style'] ?? null)->toBe('broker_classic_party_bill');
    } else {
        expect($document['title'] ?? null)->toBe('TRANSPORTATION BILL');
        expect($document['pages'][0]['layout_style'] ?? null)->toBe('standard_transportation_bill');
        expect($document['pages'][0]['standard_party_bill']['detail_rows'] ?? null)->not->toBeEmpty();
    }
})->with([
    'standard',
    'broker_classic',
]);

test('party bill copy stays hidden until both party and invoice are selected', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx);
    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$hire->lorry_receipt_id],
    ]);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.index', ['report' => 'party_bill']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.party_bill.meta', null)
            ->where('report.party_bill.invoice_options', []));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.index', [
        'report' => 'party_bill',
        'party_id' => $customer->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.party_bill.meta', null)
            ->where('report.party_bill.invoice_options.0.id', $invoice->id));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.index', [
        'report' => 'party_bill',
        'party_id' => $customer->id,
        'invoice_id' => $invoice->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.party_bill.meta.bill_no', $invoice->invoice_number)
            ->has('report.rows', 1));
});

test('party bill report splits shortage and damage instead of combining into shortage', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    brokerDeliverLr($hire->lorryReceipt, $ctx);

    app(BrokerAdjustmentService::class)->createShortage($hire, $ctx['member'], [
        'quantity' => '1',
        'rate' => '40',
    ]);
    app(BrokerAdjustmentService::class)->createDamage($hire, $ctx['member'], [
        'quantity' => '1',
        'rate' => '30',
    ]);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$hire->lorry_receipt_id],
    ]);

    expect((string) $invoice->lines->first()->shortage_damage_amount)->toBe('70.00');

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.index', [
        'report' => 'party_bill',
        'party_id' => $customer->id,
        'invoice_id' => $invoice->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.report', 'party_bill')
            ->where('report.rows.0.shortage', '40.00')
            ->where('report.rows.0.damage', '30.00'));
});

test('all extended TTC-parity operational reports render and export CSV', function (string $reportKey) {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value], ['lorry_hire_voucher', 'invoice']);
    tripActivate($ctx['company'], $ctx['branch']);

    $selectionOnly = in_array($reportKey, ['memo_copy', 'party_bill'], true);
    $params = ['report' => $reportKey];
    if (! $selectionOnly) {
        $params['from_date'] = now()->subDays(6)->toDateString();
        $params['to_date'] = now()->toDateString();
    }

    rbacHttpAs($ctx['member'], $ctx);

    $this->get(route('branch.broker.reports.index', $params))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.report', $reportKey)
            ->when(
                ! $selectionOnly,
                fn (Assert $page) => $page->where('report.generated', true),
            ));

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.export', $params))
        ->assertOk();
})->with([
    'consignor_consignee',
    'invoice',
    'profitability',
    'party_pending_invoice',
    'party_ledger',
    'eway_bill',
    'pump',
    'transporter_master',
    'bank',
    'cash',
    'lr_copy',
    'memo_copy',
    'party_bill',
]);

test('date-apply extended reports stay empty until both dates are applied', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value], ['lorry_hire_voucher', 'invoice']);
    tripActivate($ctx['company'], $ctx['branch']);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.broker.reports.index', ['report' => 'profitability']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/reports/index')
            ->where('report.report', 'profitability')
            ->where('report.generated', false)
            ->where('report.rows', [])
            ->where('date_defaults.from_date', now()->subDays(6)->toDateString())
            ->where('date_defaults.to_date', now()->toDateString()));
});
