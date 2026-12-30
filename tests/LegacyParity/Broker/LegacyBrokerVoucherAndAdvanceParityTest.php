<?php

/**
 * Legacy reference:
 * - legacy/truckbill_broker/tests/Feature/Voucher/VoucherPaymentTest.php (LEG-BRO-00236 .. LEG-BRO-00244)
 * - legacy/truckbill_broker/tests/Feature/Payments/AdvancePaymentTest.php (LEG-BRO-00075 .. LEG-BRO-00076)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\CustomerWebSession;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    foreach ([
        PermissionCodes::BROKER_VOUCHER_VIEW,
        PermissionCodes::BROKER_VOUCHER_CREATE,
        PermissionCodes::BROKER_VOUCHER_EDIT,
        PermissionCodes::BROKER_VOUCHER_STATUS,
        PermissionCodes::BROKER_VOUCHER_BULK,
        PermissionCodes::BROKER_BOOK_BALANCE_VIEW,
        PermissionCodes::BROKER_BOOK_BALANCE_MANAGE,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }
    tripGrant('customer.viewer', PermissionCodes::BROKER_VOUCHER_VIEW);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function vpParityActAs(array $ctx, string|User $user = 'member'): User
{
    $actor = is_string($user) ? $ctx[$user] : $user;
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return $actor;
}

test('[LEG-BRO-00236] admin can create voucher payment and updates lorry hire remaining balance', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $outstandingBefore = (float) $hire->fresh()->outstanding_amount;

    vpParityActAs($ctx, 'member');

    $response = $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [
            ['lorry_hire_id' => $hire->id, 'amount' => '2000.00'],
        ],
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ]);

    $response->assertRedirect();

    $voucher = TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->firstOrFail();
    expect((float) $voucher->amount)->toBe(2000.0)
        ->and($voucher->company_id)->toBe($ctx['company']->id)
        ->and($voucher->status)->toBe(VoucherStatus::InProgress);

    $freshHire = $hire->fresh();
    expect((float) $freshHire->outstanding_amount)->toBe(round($outstandingBefore - 2000.0, 2));

    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $voucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    $freshHire = $hire->fresh();
    expect((float) $freshHire->paid_amount)->toBe(2000.0)
        ->and((float) $freshHire->outstanding_amount)->toBe(round($outstandingBefore - 2000.0, 2));
});

test('[LEG-BRO-00237] admin voucher store rejects when amount exceeds remaining payable', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $outstandingBefore = (string) $hire->fresh()->outstanding_amount;
    $excess = bcadd($outstandingBefore, '500.00', 2);

    vpParityActAs($ctx, 'member');

    $response = $this->from(route('branch.broker.lorry-hires.show', [$hire]))
        ->post(route('branch.broker.vouchers.store'), [
            'lines' => [
                ['lorry_hire_id' => $hire->id, 'amount' => $excess],
            ],
            'payment_type' => VoucherPaymentType::Advance->value,
            'payment_mode' => VoucherPaymentMode::Cash->value,
            'voucher_date' => now()->toDateString(),
        ]);

    $response->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]))
        ->assertSessionHasErrors();

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0)
        ->and((string) $hire->fresh()->paid_amount)->toBe('0.00')
        ->and((string) $hire->fresh()->outstanding_amount)->toBe($outstandingBefore);
});

test('[LEG-BRO-00238] viewer without create permission is forbidden to store voucher payment', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    vpParityActAs($ctx, 'viewer', 'viewer-secret');

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [
            ['lorry_hire_id' => $hire->id, 'amount' => '500.00'],
        ],
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ])->assertForbidden();

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);
});

test('[LEG-BRO-00239] admin can view voucher payment show page', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    vpParityActAs($ctx, 'member');

    $this->get(route('branch.broker.vouchers.show', [$voucher]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/show')
            ->where('voucher.voucher_number', $voucher->voucher_number));
});

test('[LEG-BRO-00240] viewer can view readonly voucher screens scoped only to own company', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $ownVoucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ]);

    $otherCtx = brokerWorkspace();
    tripActivate($otherCtx['company'], $otherCtx['branch']);
    $otherHire = brokerCreateLorryHire($otherCtx);
    $otherVoucher = app(TransporterVoucherService::class)->createForLorryHire($otherHire, $otherCtx['member'], [
        'amount' => '700.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ]);

    vpParityActAs($ctx, 'viewer');

    $this->get(route('branch.broker.vouchers.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/index')
            ->has('vouchers.data', 1)
            ->where('vouchers.data.0.voucher_number', $ownVoucher->voucher_number));

    vpParityActAs($ctx, 'viewer');
    $this->get(route('branch.broker.vouchers.show', [$ownVoucher]))->assertOk();
    vpParityActAs($ctx, 'viewer');
    $this->get(route('branch.broker.vouchers.show', [$otherVoucher]))->assertNotFound();
    vpParityActAs($ctx, 'viewer');
    $this->get(route('branch.broker.daily-payments.index'))->assertOk();
});

test('[LEG-BRO-00241] voucher index links retain filter query string', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
    ]);

    $date = now()->toDateString();
    vpParityActAs($ctx, 'member');

    $this->get(route('branch.broker.vouchers.index', ['start_date' => $date, 'status' => 'in_progress']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/index')
            ->where('vouchers.data.0.voucher_number', $voucher->voucher_number)
            ->where(
                'vouchers.data.0.urls.show',
                route('branch.broker.vouchers.show', [$voucher, 'start_date' => $date, 'status' => 'in_progress'], absolute: false),
            ));
});

test('[LEG-BRO-00242] voucher show page renders back and back to list navigation', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    vpParityActAs($ctx, 'member');

    $this->get(route('branch.broker.vouchers.show', [$voucher]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/show')
            ->where('urls.index', route('branch.broker.vouchers.index', absolute: false)));

    $showComponent = file_get_contents(resource_path('js/pages/broker/vouchers/show.tsx'));
    expect($showComponent)->toContain('backLabel="Back to list"')
        ->and($showComponent)->toContain('Back to list');
});

test('[LEG-BRO-00243] voucher show back button preserves query string', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    $date = now()->toDateString();
    vpParityActAs($ctx, 'member');

    $this->get(route('branch.broker.vouchers.show', [
        $voucher,
        'start_date' => $date,
        'transporter_party_id' => $hire->transporter_party_id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/show')
            ->where(
                'urls.index',
                route('branch.broker.vouchers.index', [
                    'transporter_party_id' => $hire->transporter_party_id,
                    'start_date' => $date,
                ], absolute: false),
            ));
});

test('[LEG-BRO-00244] admin voucher update recalculates lorry hire balances and blocks paid voucher edit', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    $netPayable = (float) $hire->fresh()->outstanding_amount;

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '1000.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);

    vpParityActAs($ctx, 'member');

    $this->get(route('branch.broker.vouchers.edit', [$voucher]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/vouchers/edit')
            ->where('voucher.amount', '1000.00'));

    vpParityActAs($ctx, 'member');
    $this->put(route('branch.broker.vouchers.update', [$voucher]), [
        'amount' => '2500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
        'remark' => 'Updated advance amount',
    ])->assertRedirect(route('branch.broker.vouchers.show', [$voucher]));

    expect((float) $voucher->fresh()->amount)->toBe(2500.0)
        ->and((float) app(TransporterVoucherService::class)->allocatableAmount($hire->fresh()))->toBe(round($netPayable - 2500.0, 2));

    $payable = $voucher->fresh();
    app(TransporterVoucherService::class)->transitionStatus($payable, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $payable->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);
    expect((float) $hire->fresh()->paid_amount)->toBe(2500.0)
        ->and((float) $hire->fresh()->outstanding_amount)->toBe(round($netPayable - 2500.0, 2));

    vpParityActAs($ctx, 'member');
    $this->get(route('branch.broker.vouchers.edit', [$voucher]))->assertConflict();
});

test('[LEG-BRO-00075] store creates advance payment and updates transporter book balance', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Advance Bank',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);

    vpParityActAs($ctx, 'member');

    $response = $this->post(route('branch.broker.transporter-balances.store'), [
        'transporter_party_id' => $hire->transporter_party_id,
        'transaction_type' => 'advance',
        'amount' => '1500.00',
        'entry_date' => now()->toDateString(),
        'payment_mode' => 'bank',
        'bank_cash_account_id' => $bank->id,
        'remark' => 'Advance deposit to transporter',
    ]);

    $response->assertRedirect()->assertSessionHas('success');

    expect(TransporterBookBalanceEntry::query()
        ->where('company_id', $ctx['company']->id)
        ->where('transporter_party_id', $hire->transporter_party_id)
        ->count())->toBe(1)
        ->and(app(TransporterBookBalanceService::class)->availableBalance(
            $ctx['company'],
            $ctx['branch'],
            (string) $hire->transporter_party_id,
        ))->toBe('1500.00');
});

test('[LEG-BRO-00076] store returns json when ajax request is sent', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    vpParityActAs($ctx, 'member');

    $this->postJson(route('branch.broker.transporter-balances.store'), [
        'transporter_party_id' => $hire->transporter_party_id,
        'transaction_type' => 'advance',
        'amount' => '750.00',
        'entry_date' => now()->toDateString(),
        'payment_mode' => 'cash',
        'remark' => 'AJAX advance deposit',
    ])
        ->assertCreated()
        ->assertJsonPath('data.available_balance', '750.00');
});
