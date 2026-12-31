<?php

declare(strict_types=1);

use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\GeneralExpense;
use App\Models\OwnerCatalogueItem;
use App\Models\PaymentMode;
use App\Models\TripExpense;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\PaymentModeSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new PaymentModeSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array{
 *     ctx: array<string, mixed>,
 *     payment_mode_id: string,
 *     bank_cash_account_id: string
 * }
 */
function generalExpenseFixtures(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['accounting']);
    tripGrantMany('customer.admin', [
        PermissionCodes::GENERAL_EXPENSE_VIEW,
        PermissionCodes::GENERAL_EXPENSE_CREATE,
        PermissionCodes::GENERAL_EXPENSE_EDIT,
        PermissionCodes::GENERAL_EXPENSE_DELETE,
    ]);
    tripActivate($ctx['company'], $ctx['branch']);

    $paymentMode = PaymentMode::query()->where('code', 'cash')->firstOrFail();

    $cashAccount = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'General Expense Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);

    return [
        'ctx' => $ctx,
        'payment_mode_id' => $paymentMode->id,
        'bank_cash_account_id' => $cashAccount->id,
    ];
}

function generalExpensePayload(array $fixtures, array $overrides = []): array
{
    return array_merge([
        'expense_date' => tripCompanyToday($fixtures['ctx']),
        'amount' => '1500.00',
        'payment_mode_id' => $fixtures['payment_mode_id'],
        'paid_from_bank_cash_account_id' => $fixtures['bank_cash_account_id'],
        'paid_to' => 'Landlord',
        'remarks' => 'Monthly rent',
    ], $overrides);
}

test('general expenses support create update delete via http with page totals', function (): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    $create = test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures));
    $create->assertCreated();
    $expenseId = $create->json('data.id');
    expect($expenseId)->not->toBeEmpty()
        ->and($create->json('data.paid_to'))->toBe('Landlord');

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
        'amount' => '500.00',
        'paid_to' => null,
        'remarks' => 'Bill',
    ]))->assertCreated();

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $index = test()->getJson(route('branch.general-expenses.index'));
    $index->assertOk()
        ->assertJsonPath('page_total_amount', '2000.00')
        ->assertJsonPath('page_count', 2)
        ->assertJsonPath('meta.total', 2);

    expect($index->json('data.0.expense_date'))->toBe(tripCompanyToday($ctx));

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->patchJson(route('branch.general-expenses.update', [$expenseId]), generalExpensePayload($fixtures, [
        'amount' => '1600.00',
        'paid_to' => 'Office Payee',
    ]))->assertOk()
        ->assertJsonPath('data.amount', '1600.00')
        ->assertJsonPath('data.paid_to', 'Office Payee');

    expect(
        AccountingPostingLink::query()
            ->where('source_type', GeneralExpense::class)
            ->where('source_id', $expenseId)
            ->where('posting_purpose', 'general_expense')
            ->count()
    )->toBe(1);

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->deleteJson(route('branch.general-expenses.destroy', [$expenseId]))->assertOk();

    expect(GeneralExpense::withTrashed()->findOrFail($expenseId)->deleted_at)->not->toBeNull();
});

test('general expense report filters by paid to bank and payment mode', function (): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
        'amount' => '800.00',
        'paid_to' => 'Landlord',
        'remarks' => 'Rent',
    ]))->assertCreated();

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
        'amount' => '200.00',
        'paid_to' => 'Stationery',
        'remarks' => 'Paper',
    ]))->assertCreated();

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $report = test()->getJson(route('branch.general-expenses.report', [
        'paid_to' => 'Land',
        'payment_mode_id' => $fixtures['payment_mode_id'],
        'paid_from_bank_cash_account_id' => $fixtures['bank_cash_account_id'],
    ]));

    $report->assertOk()
        ->assertJsonPath('summary.entries', 1)
        ->assertJsonPath('summary.total_amount', '800.00')
        ->assertJsonPath('data.0.paid_to', 'Landlord')
        ->assertJsonPath('data.0.remarks', 'Rent');

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $export = test()->get(route('branch.general-expenses.report.export', [
        'paid_to' => 'Land',
        'payment_mode_id' => $fixtures['payment_mode_id'],
        'paid_from_bank_cash_account_id' => $fixtures['bank_cash_account_id'],
        'format' => 'excel',
    ]));
    $export->assertOk();
    $exportBody = $export->streamedContent();
    expect($exportBody)->toContain('Landlord')
        ->and($exportBody)->not->toContain('Stationery');
});

test('general expense lists report the page size used by the server', function (string $routeName): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    foreach (['100.00', '200.00', '300.00'] as $amount) {
        accountingActAs($ctx, $ctx['member'], 'member-secret');
        test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
            'amount' => $amount,
        ]))->assertCreated();
    }

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->get(route($routeName))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('expenses.meta.per_page', 25));

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->getJson(route($routeName, ['per_page' => 2, 'page' => 2]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.current_page', 2)
        ->assertJsonPath('meta.last_page', 2);
})->with(['branch.general-expenses.index', 'branch.general-expenses.report']);

test('general expense routes deny without ownfleet module', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value], []);
    tripGrantMany('customer.admin', [
        PermissionCodes::GENERAL_EXPENSE_VIEW,
        PermissionCodes::GENERAL_EXPENSE_CREATE,
    ]);
    CompanyCapabilityResolver::invalidate($ctx['company']);

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->get(route('branch.general-expenses.index'))->assertForbidden();
    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $report = test()->get(route('branch.general-expenses.report'));
    $report->assertForbidden();
    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->get(route('branch.general-expenses.report.export'))->assertForbidden();
});

test('ownfleet module entitles general expenses and keeps trip expenses independent', function (): void {
    $ownFleet = tripWorkspace([SubscriptionModule::OwnFleet->value], []);
    $brokerOnly = tripWorkspace([SubscriptionModule::Broker->value], []);
    CompanyCapabilityResolver::invalidate($ownFleet['company']);
    CompanyCapabilityResolver::invalidate($brokerOnly['company']);

    $resolver = app(CompanyCapabilityResolver::class);
    expect($resolver->allowsMutate($ownFleet['company'], CompanyCapabilities::OWNFLEET_GENERAL_EXPENSES))->toBeTrue()
        ->and($resolver->allowsMutate($brokerOnly['company'], CompanyCapabilities::OWNFLEET_GENERAL_EXPENSES))->toBeFalse()
        ->and($resolver->allowsMutate($ownFleet['company'], CompanyCapabilities::OWNFLEET_TRIP_EXPENSES))->toBeTrue();

    tripActivate($ownFleet['company'], $ownFleet['branch']);
    $toll = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ownFleet['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Toll',
        'is_active' => true,
    ]);
    $trip = tripCreatePendingTrip($ownFleet);
    $tripExpense = app(TripExpenseService::class)->add($trip, $ownFleet['member'], [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ownFleet),
        'amount' => '250.00',
    ]);

    expect($tripExpense)->toBeInstanceOf(TripExpense::class)
        ->and(GeneralExpense::query()->count())->toBe(0);
});

test('general expense posting reverses on update and delete', function (): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    $create = test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures));
    $create->assertCreated();
    $expenseId = $create->json('data.id');

    $link = AccountingPostingLink::query()
        ->where('source_type', GeneralExpense::class)
        ->where('source_id', $expenseId)
        ->where('posting_purpose', 'general_expense')
        ->firstOrFail();
    $original = AccountingVoucher::query()->findOrFail($link->accounting_voucher_id);
    expect($original->status)->toBe(AccountingVoucherStatus::Posted)
        ->and((string) $original->total_debit)->toBe('1500.00');

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->patchJson(route('branch.general-expenses.update', [$expenseId]), generalExpensePayload($fixtures, [
        'amount' => '1750.50',
    ]))->assertOk();

    expect($original->fresh()?->status)->toBe(AccountingVoucherStatus::Reversed);
    $updatedLink = AccountingPostingLink::query()
        ->where('source_type', GeneralExpense::class)
        ->where('source_id', $expenseId)
        ->where('posting_purpose', 'general_expense')
        ->firstOrFail();
    $updatedVoucher = AccountingVoucher::query()->findOrFail($updatedLink->accounting_voucher_id);
    expect($updatedVoucher->status)->toBe(AccountingVoucherStatus::Posted)
        ->and((string) $updatedVoucher->total_debit)->toBe('1750.50')
        ->and(TripExpense::query()->count())->toBe(0);

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->deleteJson(route('branch.general-expenses.destroy', [$expenseId]))->assertOk();

    expect($updatedVoucher->fresh()?->status)->toBe(AccountingVoucherStatus::Reversed)
        ->and(GeneralExpense::withTrashed()->findOrFail($expenseId)->deleted_at)->not->toBeNull();
});

test('general expenses isolate tenants and deny create without permission', function (): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    accountingActAs($ctx, $ctx['member'], 'member-secret');
    $create = test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures));
    $create->assertCreated();
    $expenseId = $create->json('data.id');

    $other = generalExpenseFixtures();
    accountingActAs($other['ctx'], $other['ctx']['member'], 'member-secret');
    test()->get(route('branch.general-expenses.edit', [$expenseId]))->assertNotFound();
    accountingActAs($other['ctx'], $other['ctx']['member'], 'member-secret');
    test()->patchJson(route('branch.general-expenses.update', [$expenseId]), generalExpensePayload($other))->assertNotFound();

    accountingActAs($ctx, $ctx['viewer'], 'viewer-secret');
    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures))->assertForbidden();
});

test('general expense cash mode requires a cash account', function (): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    $bankAccount = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'General Expense Bank',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
        'paid_from_bank_cash_account_id' => $bankAccount->id,
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['paid_from_bank_cash_account_id']);
});

test('paid to is optional and limited to 20 characters', function (): void {
    $fixtures = generalExpenseFixtures();
    $ctx = $fixtures['ctx'];
    accountingActAs($ctx, $ctx['member'], 'member-secret');

    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
        'paid_to' => '',
    ]))->assertCreated()
        ->assertJsonPath('data.paid_to', null);

    accountingActAs($ctx, $ctx['member'], 'member-secret');
    test()->postJson(route('branch.general-expenses.store'), generalExpensePayload($fixtures, [
        'paid_to' => 'This payee name is too long',
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['paid_to']);
});
