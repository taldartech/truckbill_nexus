<?php

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\VoucherPostingService;
use App\Models\GlLedger;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('authorized excel export of trial balance contains the title and balanced totals', function () {
    $ctx = accountingReportExportWorkspace();
    accountingActAs($ctx, $ctx['owner']);

    $response = $this->get(route('branch.accounting.reports.export', [
        'report' => 'trial_balance',
        'format' => 'excel',
    ]));

    $response->assertOk();
    $content = $response->streamedContent();

    expect($response->headers->get('content-type'))->toContain('application/vnd.ms-excel')
        ->and($response->headers->get('content-disposition'))->toContain('trial-balance.xls')
        ->and($content)->toContain('Trial Balance')
        ->and($content)->toContain('Balanced')
        ->and($content)->toContain('<Data ss:Type="Number">15000.00</Data>')
        ->and(substr_count($content, '<Data ss:Type="Number">15000.00</Data>'))->toBeGreaterThanOrEqual(2);
});

test('unauthorized user cannot export accounting reports', function () {
    $ctx = brokerWorkspace(['accounting']);
    accountingActAs($ctx, $ctx['viewer'], 'member-secret');

    $this->get(route('branch.accounting.reports.export', [
        'report' => 'trial_balance',
        'format' => 'excel',
    ]))->assertForbidden();
});

test('pdf export returns print html with the company name', function () {
    $ctx = accountingReportExportWorkspace();
    accountingActAs($ctx, $ctx['owner']);

    $response = $this->get(route('branch.accounting.reports.export', [
        'report' => 'trial_balance',
        'format' => 'pdf',
    ]));

    $response->assertOk();
    $response->assertSee($ctx['company']->name, false);
    $response->assertSee('Trial Balance', false);

    expect($response->headers->get('content-type'))->toContain('text/html')
        ->and($response->headers->get('content-disposition'))->toContain('inline')
        ->and($response->headers->get('content-disposition'))->toContain('trial-balance.html');
});

test('day book export includes every voucher matching the filter, not only the current page', function () {
    $ctx = brokerWorkspace(['accounting']);
    $workspace = app(AccountingWorkspaceService::class);
    $workspace->bootstrap($ctx['company']);

    $cash = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Cash')->firstOrFail();
    $capital = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Capital')->firstOrFail();
    $posting = app(VoucherPostingService::class);

    for ($i = 1; $i <= 26; $i++) {
        $posting->postManual($ctx['company'], $ctx['owner'], [
            'voucher_type' => AccountingVoucherType::Journal,
            'voucher_date' => now()->toDateString(),
            'narration' => sprintf('Export day book %02d', $i),
            'source_type' => 'test.export',
            'source_id' => 'day-book-'.$i,
            'posting_purpose' => 'day-book',
            'branch_id' => $ctx['branch']->id,
        ], [
            ['gl_ledger_id' => $cash->id, 'debit_amount' => '1.00', 'credit_amount' => 0],
            ['gl_ledger_id' => $capital->id, 'debit_amount' => 0, 'credit_amount' => '1.00'],
        ], $ctx['branch']);
    }

    $posting->postManual($ctx['company'], $ctx['owner'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => now()->toDateString(),
        'narration' => 'Export day book excluded',
        'source_type' => 'test.export',
        'source_id' => 'day-book-excluded',
        'posting_purpose' => 'day-book',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '1.00', 'credit_amount' => 0],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => 0, 'credit_amount' => '1.00'],
    ], $ctx['branch']);

    accountingActAs($ctx, $ctx['owner']);
    $this->get(route('branch.accounting.vouchers.index', [
        'voucher_type' => AccountingVoucherType::Journal->value,
        'per_page' => 25,
    ]))->assertOk()->assertInertia(fn ($page) => $page
        ->where('vouchers.meta.per_page', 25)
        ->where('vouchers.meta.total', 26)
        ->has('vouchers.data', 25));

    accountingActAs($ctx, $ctx['owner']);
    $export = $this->get(route('branch.accounting.reports.export', [
        'report' => 'day_book',
        'format' => 'excel',
        'voucher_type' => AccountingVoucherType::Journal->value,
    ]));

    $export->assertOk();
    $content = $export->streamedContent();

    for ($i = 1; $i <= 26; $i++) {
        expect($content)->toContain(sprintf('Export day book %02d', $i));
    }

    expect($content)->not->toContain('Export day book excluded');
});

/**
 * @return array<string, mixed>
 */
function accountingReportExportWorkspace(): array
{
    $ctx = brokerWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);

    $cash = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Cash')->firstOrFail();
    $capital = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Capital')->firstOrFail();
    $freight = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Freight Income')->firstOrFail();
    $diesel = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Diesel Expenses')->firstOrFail();
    $posting = app(VoucherPostingService::class);

    $posting->postManual($ctx['company'], $ctx['owner'], [
        'voucher_type' => AccountingVoucherType::Journal,
        'voucher_date' => now()->toDateString(),
        'narration' => 'Capital introduced',
        'source_type' => 'test.export',
        'source_id' => 'tb-capital',
        'posting_purpose' => 'capital',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '10000.00', 'credit_amount' => 0],
        ['gl_ledger_id' => $capital->id, 'debit_amount' => 0, 'credit_amount' => '10000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['owner'], [
        'voucher_type' => AccountingVoucherType::Sales,
        'voucher_date' => now()->toDateString(),
        'narration' => 'Freight billed',
        'source_type' => 'test.export',
        'source_id' => 'tb-sales',
        'posting_purpose' => 'freight',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '5000.00', 'credit_amount' => 0],
        ['gl_ledger_id' => $freight->id, 'debit_amount' => 0, 'credit_amount' => '5000.00'],
    ], $ctx['branch']);

    $posting->postManual($ctx['company'], $ctx['owner'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => now()->toDateString(),
        'narration' => 'Diesel paid',
        'source_type' => 'test.export',
        'source_id' => 'tb-diesel',
        'posting_purpose' => 'diesel',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $diesel->id, 'debit_amount' => '1200.00', 'credit_amount' => 0],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => 0, 'credit_amount' => '1200.00'],
    ], $ctx['branch']);

    return $ctx;
}
