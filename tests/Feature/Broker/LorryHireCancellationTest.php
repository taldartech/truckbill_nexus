<?php

use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\LorryHire\LorryHireCancellationService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\Exceptions\LorryReceiptDomainException;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\LorryHire;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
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
    brokerGrantLorryHirePermissions();
    brokerGrantVoucherPermissions();
    foreach ([PermissionCodes::LR_CANCEL, PermissionCodes::LR_DELETE] as $code) {
        tripGrant('customer.admin', $code);
    }
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('cancel with settle yes and no paid vouchers does not transfer unpaid freight to book', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $service = app(LorryHireCancellationService::class);

    $outstandingBefore = (string) $hire->fresh()->outstanding_amount;
    expect(bccomp($outstandingBefore, '0', 2))->toBe(1);

    $cancelled = $service->cancel($hire, $ctx['member'], [
        'reason' => 'Transporter unavailable',
        'settle_outstanding' => true,
    ]);

    expect($cancelled->status)->toBe(LorryHireStatus::Cancelled)
        ->and($cancelled->settle_outstanding)->toBeTrue()
        ->and(bccomp((string) $cancelled->outstanding_amount, '0', 2))->toBe(1);

    expect(
        TransporterBookBalanceEntry::query()
            ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL)
            ->where('source_id', $hire->id)
            ->exists(),
    )->toBeFalse();
});

test('cancel with settle yes transfers only paid cash voucher amount to book', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $cashAccount = brokerCashAccount($ctx, 'Cancel Settle Cash');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '2500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);

    $service = app(LorryHireCancellationService::class);
    $preview = $service->preview($hire->fresh());

    expect($preview['eligible_paid_voucher_settlement'])->toBe('2500.00')
        ->and(bccomp($preview['unpaid_balance'], '0', 2))->toBe(1);

    $cancelled = $service->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Load dropped',
        'settle_outstanding' => true,
    ]);

    expect($cancelled->status)->toBe(LorryHireStatus::Cancelled);

    $entry = TransporterBookBalanceEntry::query()
        ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL)
        ->where('source_id', $hire->id)
        ->first();

    expect($entry)->not->toBeNull()
        ->and($entry->entry_type)->toBe(BookBalanceEntryType::LorryHireCancellationSettlement)
        ->and((string) $entry->amount)->toBe('2500.00');
});

test('cancel with settle no retains outstanding and creates no book entry', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $service = app(LorryHireCancellationService::class);

    $outstanding = (string) $hire->fresh()->outstanding_amount;

    $cancelled = $service->cancel($hire, $ctx['member'], [
        'reason' => 'Load cancelled',
        'settle_outstanding' => false,
    ]);

    expect($cancelled->status)->toBe(LorryHireStatus::Cancelled)
        ->and($cancelled->settle_outstanding)->toBeFalse()
        ->and((string) $cancelled->outstanding_amount)->toBe($outstanding);

    expect(
        TransporterBookBalanceEntry::query()
            ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL)
            ->where('source_id', $hire->id)
            ->exists(),
    )->toBeFalse();
});

test('double cancel is rejected', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $service = app(LorryHireCancellationService::class);

    $service->cancel($hire, $ctx['member'], [
        'reason' => 'First cancel',
        'settle_outstanding' => false,
    ]);

    expect(fn () => $service->cancel($hire, $ctx['member'], [
        'reason' => 'Second cancel',
        'settle_outstanding' => false,
    ]))->toThrow(BrokerConflictException::class);
});

test('unauthorized role cannot cancel lorry hire', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $service = app(LorryHireCancellationService::class);

    expect(fn () => $service->cancel($hire, $ctx['viewer'], [
        'reason' => 'Attempt',
        'settle_outstanding' => false,
    ]))->toThrow(BrokerAuthorizationException::class);
});

test('active lorry hire blocks lr cancel', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt;

    expect(fn () => app(LorryReceiptService::class)->cancel($lr, $ctx['member'], 'LR cancel attempt'))
        ->toThrow(LorryReceiptConflictException::class);
});

test('active lorry hire blocks lr soft delete', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt;

    // Hire creation advances the LR to In-Progress; only Pending LRs may soft-delete.
    expect(fn () => app(LorryReceiptService::class)->softDelete($lr, $ctx['member'], 'Blocked delete'))
        ->toThrow(LorryReceiptDomainException::class, 'Only pending Lorry Receipts can be soft-deleted.');
});

test('[LEG-BRO-00147] after hire cancelled lr cancel and new lorry hire creation are allowed when not delivered', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt;

    app(LorryHireCancellationService::class)->cancel($hire, $ctx['member'], [
        'reason' => 'Release LR',
        'settle_outstanding' => false,
    ]);

    expect($lr->fresh()->status)->toBe(LrStatus::Pending);

    // Cancelled hire releases the LR so another hire can be booked or the LR can be cancelled.
    $secondHire = app(LorryHireService::class)->createFromLorryReceipt(
        $lr->fresh(),
        $ctx['member'],
        brokerHirePayloadFromLr($lr->fresh()),
    );
    expect($secondHire->id)->not->toBe($hire->id)
        ->and($secondHire->status)->toBe(LorryHireStatus::Pending);

    app(LorryHireCancellationService::class)->cancel($secondHire, $ctx['member'], [
        'reason' => 'Cancel second hire',
        'settle_outstanding' => false,
    ]);

    $cancelled = app(LorryReceiptService::class)->cancel($lr->fresh(), $ctx['member'], 'LR no longer required');

    expect($cancelled->status)->toBe(LrStatus::Cancelled);
});

test('delivered lr cancel remains blocked after hire cancelled', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt;

    app(LorryHireCancellationService::class)->cancel($hire, $ctx['member'], [
        'reason' => 'Hire ended',
        'settle_outstanding' => false,
    ]);

    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    expect(fn () => app(LorryReceiptService::class)->cancel($lr->fresh(), $ctx['member'], 'Too late'))
        ->toThrow(LorryReceiptDomainException::class);
});

test('cancel settle yes transfers only paid bank voucher amount to book', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $account = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Cancel Test Bank',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1800.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
        'bank_cash_account_id' => $account->id,
    ]);
    $voucher = app(TransporterVoucherService::class)->transitionStatus(
        $voucher->fresh(),
        $ctx['member'],
        VoucherStatus::InProgress,
    );
    app(TransporterVoucherService::class)->transitionStatus(
        $voucher->fresh(),
        $ctx['member'],
        VoucherStatus::Paid,
    );

    app(LorryHireCancellationService::class)->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Bank settlement',
        'settle_outstanding' => true,
    ]);

    $entry = TransporterBookBalanceEntry::query()
        ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL)
        ->where('source_id', $hire->id)
        ->first();

    expect($entry)->not->toBeNull()
        ->and((string) $entry->amount)->toBe('1800.00');
});

test('cancel settle yes restores consumed adjust in advance to book', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    app(TransporterBookBalanceService::class)->createSignedEntry($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $hire->transporter_party_id,
        'amount' => '2000.00',
        'entry_type' => BookBalanceEntryType::AdvanceAdjustment->value,
        'source_type' => 'test_seed',
        'source_id' => (string) Str::uuid(),
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '600.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
    ]);
    app(TransporterVoucherService::class)->transitionStatus(
        $voucher->fresh(),
        $ctx['member'],
        VoucherStatus::Paid,
    );

    app(LorryHireCancellationService::class)->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Restore advance',
        'settle_outstanding' => true,
    ]);

    $restore = TransporterBookBalanceEntry::query()
        ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL_ADVANCE)
        ->where('source_id', $hire->id)
        ->first();

    expect($restore)->not->toBeNull()
        ->and((string) $restore->amount)->toBe('600.00');
});

test('cancel settle yes transfers only paid pump voucher amount to book', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $pumpParty = brokerCreatePumpVendorParty($ctx, 'Shell Nadiad');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '900.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::PaidToPump->value,
        'pump_vendor_party_id' => $pumpParty->id,
    ]);
    $voucher = app(TransporterVoucherService::class)->transitionStatus(
        $voucher->fresh(),
        $ctx['member'],
        VoucherStatus::InProgress,
    );
    app(TransporterVoucherService::class)->transitionStatus(
        $voucher->fresh(),
        $ctx['member'],
        VoucherStatus::Paid,
    );

    app(LorryHireCancellationService::class)->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Pump settlement',
        'settle_outstanding' => true,
    ]);

    $entry = TransporterBookBalanceEntry::query()
        ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL)
        ->where('source_id', $hire->id)
        ->first();

    expect($entry)->not->toBeNull()
        ->and((string) $entry->amount)->toBe('900.00');
});

test('cancel soft-deletes in progress voucher reservations', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $inProgress = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '750.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    expect($inProgress->status)->toBe(VoucherStatus::InProgress);

    app(LorryHireCancellationService::class)->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Release in progress',
        'settle_outstanding' => false,
    ]);

    expect(TransporterVoucher::withTrashed()->find($inProgress->id)?->trashed())->toBeTrue();
});

test('cancel soft-deletes pending voucher but keeps paid voucher history', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $pending = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Bank->value,
    ]);

    $cashAccount = brokerCashAccount($ctx, 'Cancel History Cash');
    $paid = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    app(TransporterVoucherService::class)->transitionStatus($paid, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);

    app(LorryHireCancellationService::class)->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Release reservations',
        'settle_outstanding' => false,
    ]);

    expect(TransporterVoucher::withTrashed()->find($pending->id)?->trashed())->toBeTrue();
    expect(TransporterVoucher::query()->find($paid->id))->not->toBeNull()
        ->and(TransporterVoucher::query()->find($paid->id)?->status)->toBe(VoucherStatus::Paid);
});

test('cancel settle yes does not create duplicate book entries on repeat preview attempt', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $service = app(LorryHireCancellationService::class);

    $cashAccount = brokerCashAccount($ctx, 'Cancel Idempotent Cash');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $cashAccount->id,
    ]);

    $service->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Once',
        'settle_outstanding' => true,
    ]);

    expect(
        TransporterBookBalanceEntry::query()
            ->where('source_type', TransporterBookBalanceService::SOURCE_LORRY_HIRE_CANCEL)
            ->where('source_id', $hire->id)
            ->count(),
    )->toBe(1);

    expect(fn () => $service->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Again',
        'settle_outstanding' => true,
    ]))->toThrow(BrokerConflictException::class);
});

test('cancelled lorry hire soft-deletes when lr soft-deleted', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $lr = $hire->lorryReceipt;

    app(LorryHireCancellationService::class)->cancel($hire, $ctx['member'], [
        'reason' => 'Cleanup',
        'settle_outstanding' => false,
    ]);

    // Soft-delete requires Pending; hire creation advances LR to In-Progress.
    $lr->forceFill(['status' => LrStatus::Pending])->save();

    app(LorryReceiptService::class)->softDelete($lr->fresh(), $ctx['member'], 'Cleanup after hire cancel');

    $trashed = LorryHire::withTrashed()->findOrFail($hire->id);

    expect($trashed->trashed())->toBeTrue()
        ->and($lr->fresh()->trashed())->toBeTrue();
});
