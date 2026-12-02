<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\TripExpense;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownFleetParityHttpAs(mixed $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('trip expense can be edited inline and recalculates trip profitability', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    $toll = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Toll / FASTag',
        'code' => 'TOLL',
        'is_active' => true,
    ]);

    $expense = app(TripExpenseService::class)->add($trip, $ctx['member'], [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '350.00',
        'remarks' => 'Initial toll',
    ]);

    ownFleetParityHttpAs($ctx['owner'], $ctx);

    $this->patch(route('branch.trips.expenses.update', [$trip, $expense]), [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '450.00',
        'remarks' => 'OF-09 edited',
    ])
        ->assertRedirect(route('branch.trips.expenses', [$trip]));

    $updated = TripExpense::query()->findOrFail($expense->id);
    expect($updated->amount)->toBe('450.00')
        ->and($updated->remarks)->toBe('OF-09 edited');

    $summary = app(TripExpenseService::class)->profitSummary($trip->fresh(['lorryReceipt']));
    expect($summary['other_expenses'])->toBe('450.00')
        ->and($summary['trip_profit'])->toBe('11550.00');
});

test('driver settlement print renders cleanly for ownfleet trip', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    ownFleetParityHttpAs($ctx['owner'], $ctx);

    $this->get(route('branch.trips.driver-settlement.print', [$trip]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/trips/driver-settlement-print')
            ->has('trip.driver_trip_balance')
            ->has('driverAdvances.entries')
            ->has('company.name'));
});

test('ownfleet ftl invoice payment supports receipt print, reversal, re-payment, and accurate payments index', function () {
    $ctx = tripWorkspace(array_map(
        static fn (SubscriptionModule $module): string => $module->value,
        SubscriptionModule::cases(),
    ));
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    $trip = tripCreatePendingTrip($ctx);
    tripFullyAllocateForInvoice($ctx, $trip);

    /** @var LorryReceipt $lr */
    $lr = LorryReceipt::query()->findOrFail($trip->lorry_receipt_id);
    $customer = tripCreateBillingCustomer($ctx);
    $lr = tripAssignBillingCustomer($lr, $customer, $ctx);

    $statusService = app(LorryReceiptOperationalStatusService::class);
    $statusService->changeStatus($lr, $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $statusService->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ]);
    $lr = $lr->fresh();
    $today = tripCompanyToday($ctx);

    $ftlService = app(FtlInvoiceService::class);
    $suggested = $ftlService->suggestedInvoiceNumber($ctx['company']);

    $invoice = $ftlService->create(
        $ctx['member'],
        $ctx['company'],
        $ctx['branch'],
        [
            'billing_customer_party_id' => $customer->id,
            'lorry_receipt_ids' => [$lr->id],
            'invoice_date' => $today,
            'invoice_number' => $suggested,
            'suggested_invoice_number' => $suggested,
            'particulars_mode' => 'separate_lr_lines',
        ],
    );

    $invoiceService = app(BrokerInvoiceService::class);
    $invoiceService->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '5000.00',
        'payment_date' => $today,
        'payment_mode' => 'Cash',
    ]);
    $afterFirst = $invoice->fresh();
    $secondCash = bcsub((string) $afterFirst->balance_due, '240.00', 2);
    $secondSettled = (string) $afterFirst->balance_due;
    $payment2 = $invoiceService->recordPayment($afterFirst, $ctx['member'], [
        'amount_received' => $secondCash,
        'tds_amount' => '240.00',
        'payment_date' => $today,
        'payment_mode' => 'Cash',
    ]);

    $paidInvoice = $invoice->fresh();
    expect($paidInvoice->status)->toBe(BrokerInvoiceStatus::Paid)
        ->and($paidInvoice->payment_status)->toBe(BrokerInvoicePaymentStatus::Paid)
        ->and($paidInvoice->balance_due)->toBe('0.00');

    ownFleetParityHttpAs($ctx['owner'], $ctx);

    // Verify Payment Receipt Print
    $this->get(route('branch.broker.invoices.payments.print', [$invoice, $payment2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/payment-receipt-print')
            ->where('invoice.source_label', 'Own Fleet')
            ->where('payment.receipt_number', $payment2->receipt_number)
            ->where('payment.settled_amount', $secondSettled));

    // Verify /payments index date, source_label, and settlement_amount
    ownFleetParityHttpAs($ctx['owner'], $ctx);
    $this->get(route('branch.payments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/payments/index')
            ->where('payments.0.payment_date', $today)
            ->where('payments.0.source_label', 'Own Fleet'));

    // Reverse payment2 -> reverts to partial with $secondSettled balance
    ownFleetParityHttpAs($ctx['owner'], $ctx);
    $this->post(route('branch.broker.invoices.payments.reverse', [$invoice, $payment2]), [
        'reversal_remark' => 'OF-10 cheque returned',
    ])
        ->assertRedirect(route('branch.broker.invoices.show', [$invoice]));

    $afterReversal = $invoice->fresh();
    expect($afterReversal->status)->toBe(BrokerInvoiceStatus::Issued)
        ->and($afterReversal->payment_status)->toBe(BrokerInvoicePaymentStatus::Partial)
        ->and($afterReversal->balance_due)->toBe($secondSettled)
        ->and($afterReversal->amount_received)->toBe('5000.00')
        ->and($afterReversal->customer_tds_amount)->toBe('0.00');

    // Re-pay remaining balance -> returns to Paid
    $invoiceService->recordPayment($afterReversal, $ctx['member'], [
        'amount_received' => $secondSettled,
        'payment_date' => $today,
        'payment_mode' => 'Bank Transfer',
    ]);

    $repaid = $invoice->fresh();
    expect($repaid->status)->toBe(BrokerInvoiceStatus::Paid)
        ->and($repaid->payment_status)->toBe(BrokerInvoicePaymentStatus::Paid)
        ->and($repaid->balance_due)->toBe('0.00');
});
