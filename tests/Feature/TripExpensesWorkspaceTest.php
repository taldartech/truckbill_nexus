<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Document\DocumentTypeCatalog;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Models\BankCashAccount;
use App\Models\CustomerWebSession;
use App\Models\DocumentAttachment;
use App\Models\TripExpense;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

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

function tripExpenseHttpAs(mixed $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('dedicated trip expenses workspace renders context diesel and profitability props', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    $this->flushSession();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.trips.expenses', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/trips/expenses')
            ->where('trip.id', $trip->id)
            ->where('trip.lr_number', $trip->lorryReceipt?->lr_number)
            ->has('expenses')
            ->has('profit.diesel_expected_vs_actual_available')
            ->has('profit.total_revenue')
            ->has('formOptions.expense_categories')
            ->has('urls.add_expense')
            ->has('urls.remove_expense'));
});

test('expense store redirects to dedicated expenses workspace and persists diesel variance inputs', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    $fuel = tripOwnerExpenseCategory($ctx, 'Fuel');

    $this->flushSession();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->post(route('branch.trips.expenses.store', [$trip]), [
        'expense_category_id' => $fuel->id,
        'expense_date' => now('Asia/Kolkata')->toDateString(),
        'is_diesel' => true,
        'diesel_litres' => '40.000',
        'diesel_rate_per_litre' => '95.5000',
        'diesel_odometer' => '12000.0',
        'planned_diesel_quantity' => '38.000',
        'planned_diesel_rate' => '95.5000',
        'remarks' => 'Pump fill',
    ])->assertRedirect(route('branch.trips.expenses', [$trip]));

    $expense = TripExpense::query()
        ->where('trip_id', $trip->id)
        ->whereNull('deleted_at')
        ->firstOrFail();

    expect((bool) $expense->is_diesel)->toBeTrue()
        ->and((string) $expense->diesel_litres)->toStartWith('40')
        ->and((string) $expense->planned_diesel_quantity)->toStartWith('38');

    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.trips.expenses', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('profit.diesel_expected_vs_actual_available', true)
            ->where('expenses.0.is_diesel', true));
});

test('bilty register manage expenses points at dedicated expenses route', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    $this->flushSession();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $expected = route('branch.trips.expenses', [$trip], absolute: false);

    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipts.data.0.primary_operation.kind', 'manage_expenses')
            ->where('lorryReceipts.data.0.primary_operation.expenses_url', $expected));
});

test('trip-level bilty planning fuel budget and driver advance reconcile in manage expenses', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $trip = tripCreatePendingTrip($ctx);

    $trip->forceFill([
        'planned_starting_odometer' => '1000.0',
        'expected_distance' => '400.0',
        'planned_diesel_liters' => '80.000',
        'diesel_rate_per_liter' => '95.00',
        'diesel_budget' => '7600.00',
        'planned_mileage_km_per_liter' => '5.00',
        'planned_driver_advance' => '5000.00',
    ])->save();

    $cash = BankCashAccount::factory()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'account_kind' => 'cash',
        'name' => 'Branch Petty Cash',
    ]);

    $advances = app(DriverAdvanceService::class);
    $advances->record($ctx['company'], $ctx['branch'], $ctx['member'], [
        'driver_party_id' => $ctx['primaryDriver']->id,
        'trip_id' => $trip->id,
        'entry_type' => 'advance',
        'amount' => '3500.00',
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cash->id,
    ]);
    $advances->record($ctx['company'], $ctx['branch'], $ctx['member'], [
        'driver_party_id' => $ctx['primaryDriver']->id,
        'trip_id' => $trip->id,
        'entry_type' => 'settlement',
        'amount' => '1200.00',
        'payment_mode' => 'adjustment',
    ]);

    $this->flushSession();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.trips.expenses', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('profit.diesel_expected_vs_actual_available', true)
            ->where('profit.planned_diesel_litres', '80.000')
            ->where('profit.planned_diesel_amount', '7600.00')
            ->where('profit.planned_mileage_km_per_liter', '5.00')
            ->where('trip.driver_trip_balance.planned_advance', '5000.00')
            ->where('trip.driver_trip_balance.advances', '3500.00')
            ->where('trip.driver_trip_balance.settlements', '1200.00')
            ->where('trip.driver_trip_balance.net_balance', '2300.00'));
});

test('ownfleet bilty status lifecycle flows pending to in progress to delivered to invoiced from manage expenses and register', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);

    $movements = app(TripMovementService::class);
    $p = $movements->addPickup($trip, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '100',
        'pickup_date' => now('Asia/Kolkata')->toDateString(),
    ]);
    $d = $movements->addDrop($trip, $ctx['member'], [
        'station_id' => $ctx['toStation']->id,
    ]);
    $movements->upsertAllocation($trip, $ctx['member'], [
        'trip_pickup_id' => $p->id,
        'trip_drop_id' => $d->id,
        'allocation_weight' => '100',
        'freight' => '15000',
    ]);

    tripExpenseHttpAs($ctx['member'], $ctx);

    // Cannot manually set OwnFleet LR directly to invoiced.
    $this->post(route('branch.lorry-receipts.change-status', [$lr]), [
        'status' => LrStatus::Invoiced->value,
    ])->assertSessionHasErrors('status');

    // Pending -> In Progress
    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.change-status', [$lr]), [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ])->assertRedirect(route('branch.lorry-receipts.index'))->assertSessionHasNoErrors();

    expect($lr->fresh()?->status)->toBe(LrStatus::InProgress);

    // In Progress -> Delivered (completes Trip too)
    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.change-status', [$lr]), [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1350',
    ])->assertRedirect(route('branch.lorry-receipts.index'))->assertSessionHasNoErrors();

    expect($lr->fresh()?->status)->toBe(LrStatus::Delivered);

    // Manage Expenses + Bilty Register + Bilty Show expose unified FTL Create Invoice.
    $lr->refresh();
    $expectedInvoiceCreate = route(
        'branch.ftl-invoices.create',
        ['customer_id' => $lr->billing_customer_party_id],
        false,
    );
    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.trips.expenses', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('trip.can_create_invoice', true)
            ->where('urls.invoice_create', $expectedInvoiceCreate));

    $expectedExpenses = route('branch.trips.expenses', [$trip], false);
    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipts.data.0.primary_operation.invoice_create_url', $expectedInvoiceCreate)
            ->where('lorryReceipts.data.0.primary_operation.expenses_url', $expectedExpenses));

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('primaryOperation.invoice_create_url', $expectedInvoiceCreate)
            ->where('primaryOperation.expenses_url', $expectedExpenses));

    // Creating unified FTL customer invoice transitions LR to Invoiced and surfaces View Invoice.
    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();
    $ftl = app(FtlInvoiceService::class);
    $invoiceNumber = $ftl->suggestedInvoiceNumber($ctx['company']);
    $invoice = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $lr->billing_customer_party_id,
        'lorry_receipt_ids' => [$lr->fresh()->id],
        'invoice_number' => $invoiceNumber,
        'suggested_invoice_number' => $invoiceNumber,
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ]);
    expect($lr->fresh()?->status)->toBe(LrStatus::Invoiced);

    $expectedInvoiceShow = route('branch.broker.invoices.show', [$invoice], false);
    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.trips.expenses', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('trip.can_create_invoice', false)
            ->where('urls.invoice_show', $expectedInvoiceShow));

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('primaryOperation.invoice_show_url', $expectedInvoiceShow)
            ->where('primaryOperation.expenses_url', $expectedExpenses));

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipts.data.0.primary_operation.expenses_url', $expectedExpenses));
});

test('unified ftl invoice create preselects customer and lists eligible ownfleet receipts', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx);

    $trip1 = tripCreatePendingTrip($ctx);
    $lr1 = $trip1->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr1, $customer, $ctx);
    tripCompleteTrip($ctx, $trip1->fresh());
    $lr1->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $trip1->forceFill(['status' => TripStatus::Completed])->save();

    $trip2 = tripCreatePendingTrip($ctx);
    $lr2 = $trip2->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr2, $customer, $ctx);
    tripCompleteTrip($ctx, $trip2->fresh());
    $lr2->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $trip2->forceFill(['status' => TripStatus::Completed])->save();

    $this->flushSession();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $customer->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('customer.id', $customer->id)
            ->has('groups'));
});

test('ownfleet delivery marking attaches POD document to bilty and exposes POD status across expenses and bilty screens', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx);
    $trip = tripCreatePendingTrip($ctx);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ctx);

    $movements = app(TripMovementService::class);
    $p = $movements->addPickup($trip, $ctx['member'], [
        'station_id' => $ctx['fromStation']->id,
        'weight' => '100',
        'pickup_date' => now('Asia/Kolkata')->toDateString(),
    ]);
    $d = $movements->addDrop($trip, $ctx['member'], [
        'station_id' => $ctx['toStation']->id,
    ]);
    $movements->upsertAllocation($trip, $ctx['member'], [
        'trip_pickup_id' => $p->id,
        'trip_drop_id' => $d->id,
        'allocation_weight' => '100',
        'freight' => '12000',
    ]);

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.change-status', [$lr]), [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
        'return_to' => 'expenses',
    ])->assertRedirect(route('branch.trips.expenses', [$trip]))->assertSessionHasNoErrors();

    $podFile = UploadedFile::fake()->create('signed-pod.pdf', 32, 'application/pdf');

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.change-status', [$lr]), [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1420',
        'actual_arrival_at' => now('Asia/Kolkata')->addHour()->format('Y-m-d\TH:i'),
        'expected_end_at' => now('Asia/Kolkata')->addHours(4)->format('Y-m-d\TH:i'),
        'pod_number' => 'POD-OWN-991',
        'pod_document' => $podFile,
        'remark' => 'Delivered with signed POD',
        'return_to' => 'expenses',
    ])->assertRedirect(route('branch.trips.expenses', [$trip]))->assertSessionHasNoErrors();

    $podAttachment = DocumentAttachment::query()
        ->where('company_id', $ctx['company']->id)
        ->where('parent_type', DocumentParentTypes::LORRY_RECEIPT)
        ->where('parent_id', $lr->id)
        ->where('document_type', DocumentTypeCatalog::POD)
        ->where('is_current', true)
        ->whereNull('deleted_at')
        ->first();

    expect($lr->fresh()?->status)->toBe(LrStatus::Delivered)
        ->and($podAttachment)->not->toBeNull()
        ->and($podAttachment?->document_type)->toBe(DocumentTypeCatalog::POD)
        ->and($podAttachment?->label)->toBe('POD — POD-OWN-991');

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.trips.expenses', [$trip]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('trip.has_pod', true)
            ->where('trip.pod_count', 1)
            ->has('podAttachments', 1));

    tripExpenseHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('primaryOperation.has_pod', true)
            ->where('primaryOperation.pod_count', 1));

    expect(Schema::hasTable('vehicle_driver_attendances'))->toBeFalse()
        ->and(Route::has('branch.vehicle-drivers.attendance.mark'))->toBeFalse()
        ->and(Route::has('branch.vehicle-drivers.attendance.clear'))->toBeFalse();
});
