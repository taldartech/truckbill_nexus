<?php

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\GlLedgerService;
use App\Domains\Accounting\VoucherPostingService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Models\AccountGroup;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\GlLedger;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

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

/**
 * @param  array<string, mixed>  $ctx
 * @return array{debit: string, credit: string, net: string, side: string}|null
 */
function customerAdvanceControl(array $ctx, string $ledgerName): ?array
{
    $rows = app(AccountingWorkspaceService::class)->outstandingControlAccounts(
        $ctx['company'],
        null,
        $ctx['branch'],
    );

    foreach ($rows as $row) {
        if ($row['ledger_name'] === $ledgerName) {
            return $row;
        }
    }

    return null;
}

function customerAdvanceCreditLedger(AccountingVoucher $voucher, string $amount): ?GlLedger
{
    $voucher->loadMissing('lines.ledger');

    $line = $voucher->lines->first(function (AccountingVoucherLine $line) use ($amount): bool {
        return bccomp((string) $line->credit_amount, $amount, 2) === 0;
    });

    return $line?->ledger;
}

test('unallocated customer receipts credit advances and allocated receipts credit receivables', function () {
    $ctx = brokerWorkspace(['accounting']);
    brokerGrantInvoicePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);

    $cash = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Cash')->firstOrFail();
    $receivables = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Customer Receivables')->firstOrFail();
    $posting = app(VoucherPostingService::class);
    $date = tripCompanyToday($ctx);

    $onAccount = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'narration' => 'Customer paid on account',
        'source_type' => 'manual',
        'source_id' => (string) Str::uuid(),
        'posting_purpose' => 'manual',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '1500.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $receivables->id, 'debit_amount' => '0.00', 'credit_amount' => '1500.00'],
    ], $ctx['branch']);

    expect(customerAdvanceCreditLedger($onAccount, '1500.00')?->name)->toBe('Customer Advances')
        ->and($onAccount->lines->contains(fn (AccountingVoucherLine $line): bool => $line->gl_ledger_id === $receivables->id))->toBeFalse();

    $hire = brokerCreateLorryHire($ctx);
    $lr = brokerDeliverLr($hire->lorryReceipt()->firstOrFail(), $ctx, 'MEMO-ADV-1');
    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'lorry_receipt_ids' => [$lr->id],
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'invoice_date' => $date,
    ]);
    $invoiceTotal = number_format((float) $invoice->invoice_total, 2, '.', '');

    $advancesAfterIssue = customerAdvanceControl($ctx, 'Customer Advances');
    $receivablesAfterIssue = customerAdvanceControl($ctx, 'Customer Receivables');
    expect($advancesAfterIssue)->not->toBeNull()
        ->and($advancesAfterIssue['credit'])->toBe('1500.00')
        ->and($advancesAfterIssue['debit'])->toBe('0.00')
        ->and($advancesAfterIssue['side'])->toBe('Cr')
        ->and($receivablesAfterIssue)->not->toBeNull()
        ->and($receivablesAfterIssue['debit'])->toBe($invoiceTotal)
        ->and($receivablesAfterIssue['credit'])->toBe('0.00');

    $payment = app(BrokerInvoiceService::class)->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '2000.00',
        'payment_mode' => 'cash',
        'payment_date' => $date,
    ]);
    $paymentLink = AccountingPostingLink::query()
        ->where('source_type', BrokerInvoicePayment::class)
        ->where('source_id', $payment->id)
        ->where('posting_purpose', 'invoice_payment')
        ->firstOrFail();
    $operationalReceipt = AccountingVoucher::query()->findOrFail($paymentLink->accounting_voucher_id);
    expect(customerAdvanceCreditLedger($operationalReceipt, '2000.00')?->name)->toBe('Customer Receivables');

    $allocated = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'narration' => 'Receipt against invoice',
        'source_type' => 'manual',
        'source_id' => (string) Str::uuid(),
        'posting_purpose' => 'manual',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '500.00', 'credit_amount' => '0.00'],
        [
            'gl_ledger_id' => $receivables->id,
            'debit_amount' => '0.00',
            'credit_amount' => '500.00',
            'broker_invoice_id' => $invoice->id,
        ],
    ], $ctx['branch']);

    expect(customerAdvanceCreditLedger($allocated, '500.00')?->name)->toBe('Customer Receivables');

    $expectedReceivable = bcsub($invoiceTotal, '2500.00', 2);
    $freshInvoice = BrokerInvoice::query()->findOrFail($invoice->id);
    $advances = customerAdvanceControl($ctx, 'Customer Advances');
    $receivableBalance = customerAdvanceControl($ctx, 'Customer Receivables');

    expect(number_format((float) $freshInvoice->balance_due, 2, '.', ''))->toBe($expectedReceivable)
        ->and($advances)->not->toBeNull()
        ->and($advances['credit'])->toBe('1500.00')
        ->and($advances['net'])->toBe('1500.00')
        ->and($receivableBalance)->not->toBeNull()
        ->and($receivableBalance['debit'])->toBe($expectedReceivable)
        ->and($receivableBalance['credit'])->toBe('0.00')
        ->and($receivableBalance['net'])->toBe($expectedReceivable);

    $debtors = AccountGroup::query()->where('company_id', $ctx['company']->id)->where('name', 'Sundry Debtors')->firstOrFail();
    $partyLedger = app(GlLedgerService::class)->create($ctx['company'], $ctx['member'], [
        'name' => 'On Account Customer',
        'account_group_id' => $debtors->id,
        'party_id' => $lr->billing_customer_party_id,
    ]);
    $partyReceipt = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => (string) Str::uuid(),
        'posting_purpose' => 'manual',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '300.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $partyLedger->id, 'debit_amount' => '0.00', 'credit_amount' => '300.00'],
    ], $ctx['branch']);

    expect(customerAdvanceCreditLedger($partyReceipt, '300.00')?->name)->toBe('Customer Advances')
        ->and(customerAdvanceControl($ctx, 'Customer Advances')['credit'])->toBe('1800.00')
        ->and(customerAdvanceControl($ctx, 'Customer Receivables')['debit'])->toBe($expectedReceivable);
});

test('transporter and driver advance ledgers are not retargeted to customer advances', function () {
    $ctx = brokerWorkspace(['accounting']);
    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);

    $cash = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Cash')->firstOrFail();
    $transporter = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Transporter Advances')->firstOrFail();
    $driver = GlLedger::query()->where('company_id', $ctx['company']->id)->where('name', 'Driver Advances')->firstOrFail();
    $posting = app(VoucherPostingService::class);
    $date = tripCompanyToday($ctx);

    $paid = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Payment,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => (string) Str::uuid(),
        'posting_purpose' => 'manual',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $transporter->id, 'debit_amount' => '800.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '0.00', 'credit_amount' => '800.00'],
    ], $ctx['branch']);

    $recovered = $posting->postManual($ctx['company'], $ctx['member'], [
        'voucher_type' => AccountingVoucherType::Receipt,
        'voucher_date' => $date,
        'source_type' => 'manual',
        'source_id' => (string) Str::uuid(),
        'posting_purpose' => 'manual',
        'branch_id' => $ctx['branch']->id,
    ], [
        ['gl_ledger_id' => $cash->id, 'debit_amount' => '200.00', 'credit_amount' => '0.00'],
        ['gl_ledger_id' => $driver->id, 'debit_amount' => '0.00', 'credit_amount' => '200.00'],
    ], $ctx['branch']);

    $paid->load('lines');
    $recovered->load('lines.ledger');

    expect($paid->lines->contains(fn (AccountingVoucherLine $line): bool => $line->gl_ledger_id === $transporter->id && bccomp((string) $line->debit_amount, '800.00', 2) === 0))->toBeTrue()
        ->and(customerAdvanceCreditLedger($recovered, '200.00')?->name)->toBe('Driver Advances')
        ->and(customerAdvanceControl($ctx, 'Customer Advances'))->toBeNull()
        ->and(customerAdvanceControl($ctx, 'Transporter Advances')['debit'])->toBe('800.00')
        ->and(customerAdvanceControl($ctx, 'Driver Advances')['credit'])->toBe('200.00');
});
