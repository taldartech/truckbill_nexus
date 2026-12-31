<?php

declare(strict_types=1);

use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\ExpenseImportBatch;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PaymentMode;
use App\Models\TripExpense;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\PaymentModeSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/AccountingHttpHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    Storage::fake();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new PaymentModeSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return array<string, mixed>
 */
function bulkExpenseFixtures(): array
{
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);

    $trip = tripCreatePendingTrip($ctx);
    app(TripService::class)->dispatch($trip, $ctx['member'], [
        'starting_odometer' => '1000',
    ]);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Import Bank',
        'account_kind' => 'bank',
        'is_active' => true,
    ]);

    return [
        'ctx' => $ctx,
        'trip' => $trip->fresh(),
        'account_id' => $bank->id,
        'today' => tripCompanyToday($ctx),
    ];
}

function bulkCsv(string $contents, string $name = 'statement.csv'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'exp-csv-');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, 'text/csv', null, true);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function bulkAs(array $ctx): void
{
    accountingActAs($ctx, $ctx['member'], 'member-secret');
}

/**
 * @param  array<string, mixed>  $ctx
 */
function bulkUpload(array $ctx, string $kind, string $csv): TestResponse
{
    bulkAs($ctx);

    $upload = test()->post(route('branch.expense-imports.upload'), [
        'kind' => $kind,
        'file' => bulkCsv($csv),
    ], ['Accept' => 'application/json']);

    if ($upload->status() !== 200 || $upload->json('batch.mapping_error') !== null) {
        return $upload;
    }

    $upload->assertJsonPath('batch.status', 'uploaded')->assertJsonCount(0, 'rows');
    bulkAs($ctx);

    $today = tripCompanyToday($ctx);

    return test()->postJson(route('branch.expense-imports.preview', $upload->json('batch.id')), [
        'header_row' => $upload->json('batch.header_row'),
        'column_map' => $upload->json('batch.column_map'),
        'date_format' => $upload->json('batch.date_format'),
        'vehicle_id' => $upload->json('batch.vehicle_id'),
        'statement_date' => $today,
        'statement_date_to' => $today,
    ]);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function bulkVendor(array $ctx, string $name, string $phone, PartyRoleType $role = PartyRoleType::PumpVendor): Party
{
    tripActivate($ctx['company'], $ctx['branch']);

    return app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => $name,
            'contact_person' => 'Vendor Manager',
            'contact_number' => $phone,
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => $role->value, 'attributes' => []]],
        remark: 'Bulk expense vendor',
    );
}

/**
 * @param  array<string, mixed>  $ctx
 */
function bulkDefaultVendor(array $ctx, TestResponse $preview, ?string $vendorId): TestResponse
{
    bulkAs($ctx);

    return test()->patchJson(route('branch.expense-imports.update', $preview->json('batch.id')), [
        'vendor_party_id' => $vendorId,
    ]);
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  list<string>|null  $rowIds
 */
function bulkCommit(array $ctx, TestResponse $preview, ?array $rowIds = null, ?string $accountId = null): TestResponse
{
    bulkAs($ctx);

    return test()->postJson(route('branch.expense-imports.commit', $preview->json('batch.id')), [
        'row_ids' => $rowIds ?? collect($preview->json('rows'))->where('status', 'valid')->pluck('id')->values()->all(),
        'paid_from_bank_cash_account_id' => $accountId,
    ]);
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $changes
 */
function bulkEdit(array $ctx, TestResponse $preview, int $index, array $changes): TestResponse
{
    bulkAs($ctx);

    return test()->patchJson(route('branch.expense-imports.rows.update', [
        'expenseImportBatch' => $preview->json('batch.id'),
        'expenseImportRow' => $preview->json("rows.{$index}.id"),
    ]), $changes);
}

test('fuel statement previews after column review and commits trip expenses with vouchers', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = CarbonImmutable::parse($fx['today'])->format('d/m/Y');

    bulkAs($ctx);
    test()->get(route('branch.expense-imports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/expenses/bulk-upload')
            ->has('kinds', 2)
            ->where('kinds.0.value', 'fuel')
            ->where('kinds.1.value', 'fastag')
            ->where('can_import', true));

    $csv = "Fuel Card Statement\n\n"
        ."Txn Date,Txn Time,Vehicle No,Retail Outlet Name,Quantity,Rate,Amount,Txn ID\n"
        ."{$day},09:15,MH 12 TRIP 0001,Highway Pump,40,95.5,,FUEL-1\n"
        ."{$day},10:00,MH12TRIP0001,Highway Pump,10,,955,FUEL-2\n"
        ."{$day},11:00,MH12TRIP0001,Highway Pump,20,95.5,1900,FUEL-3\n"
        ."Total,,,,70,,6685,\n";

    $preview = bulkUpload($ctx, 'fuel', $csv)
        ->assertOk()
        ->assertJsonPath('batch.status', 'previewed')
        ->assertJsonPath('batch.summary.total', 3)
        ->assertJsonPath('batch.summary.valid', 3)
        ->assertJsonPath('batch.summary.skipped', 1)
        ->assertJsonPath('rows.0.amount', '3820.00')
        ->assertJsonPath('rows.0.transacted_at', $fx['today'].' 09:15:00')
        ->assertJsonPath('rows.0.trip_id', $fx['trip']->id)
        ->assertJsonPath('rows.1.rate', '95.5000')
        ->assertJsonPath('rows.2.amount', '1900.00');
    expect(TripExpense::query()->count())->toBe(0);

    bulkCommit($ctx, $preview, accountId: $fx['account_id'])
        ->assertOk()
        ->assertJsonPath('batch.status', 'completed')
        ->assertJsonPath('batch.summary.imported', 3)
        ->assertJsonPath('batch.summary.imported_amount', '6675.00');

    $expenses = TripExpense::query()->orderByDesc('amount')->get();
    $first = $expenses->first();
    expect($expenses)->toHaveCount(3)
        ->and($first->trip_id)->toBe($fx['trip']->id)
        ->and($first->is_diesel)->toBeTrue()
        ->and($first->amount)->toBe('3820.00')
        ->and($first->remarks)->toBe('Highway Pump · 09:15 · Ref: FUEL-1')
        ->and($first->paid_from_bank_cash_account_id)->toBe($fx['account_id'])
        ->and($first->payment_mode_id)->toBe(PaymentMode::query()->where('code', 'bank_transfer')->value('id'))
        ->and(OwnerCatalogueItem::query()->find($first->expense_category_id)->name)->toBe('Fuel')
        ->and($expenses->firstWhere('amount', '1900.00'))->not->toBeNull()
        ->and(AccountingPostingLink::query()->where('source_type', TripExpense::class)->count())->toBe(3);

    bulkCommit($ctx, $preview)->assertStatus(422);
    expect(TripExpense::query()->count())->toBe(3);

    $again = bulkUpload($ctx, 'fuel', $csv)
        ->assertOk()
        ->assertJsonPath('batch.summary.duplicate', 3)
        ->assertJsonPath('batch.summary.imported', 0)
        ->assertJsonPath('rows.0.status', 'imported')
        ->assertJsonPath('rows.0.errors.0', 'This transaction was already imported.')
        ->assertJsonPath('batch.paid_from_bank_cash_account_id', $fx['account_id']);
    bulkEdit($ctx, $again, 0, ['reference' => 'FUEL-9'])->assertStatus(422);
});

test('fastag statement skips recharges and failures and imports tolls', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];

    $csv = "Transaction Date Time,Licence Plate No,Activity,Transaction Description,Unique Transaction ID,Amount(CR),Amount(DR),Status\n"
        ."{$day} 08:00:00,MH12TRIP0001,Toll,Khed Plaza,T-1,0,450,Success\n"
        ."{$day} 12:00:00,0001,Toll,Khed Plaza,T-2,0,450,Success\n"
        ."{$day} 13:00:00,MH12TRIP0001,Recharge,Wallet,T-3,5000,0,Success\n"
        ."{$day} 14:00:00,MH12TRIP0001,Toll,Other Plaza,T-4,0,300,Failed\n";

    $preview = bulkUpload($ctx, 'fastag', $csv)
        ->assertOk()
        ->assertJsonPath('batch.summary.total', 2)
        ->assertJsonPath('batch.summary.valid', 2)
        ->assertJsonPath('batch.summary.skipped', 2)
        ->assertJsonPath('rows.1.vehicle_id', $ctx['vehicle']->id)
        ->assertJsonPath('rows.0.location', 'Khed Plaza');

    bulkCommit($ctx, $preview)->assertOk()->assertJsonPath('batch.summary.imported', 2);

    $expense = TripExpense::query()->firstOrFail();
    expect($expense->is_diesel)->toBeFalse()
        ->and($expense->amount)->toBe('450.00')
        ->and(OwnerCatalogueItem::query()->find($expense->expense_category_id)->name)->toBe('Toll / FASTag')
        ->and(AccountingPostingLink::query()->where('source_type', TripExpense::class)->count())->toBe(2);
});

test('overlapping transactions are caught with or without a transaction id', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];

    $first = bulkUpload($ctx, 'fastag', "Date & Time,Vehicle Number,Amount,Transaction ID\n"
        ."{$day} 08:00,MH12TRIP0001,200,A-1\n"
        ."{$day} 09:00,MH12TRIP0001,200,\n"
        ."{$day} 09:00,MH12TRIP0001,200,\n"
        ."{$day} 10:00,MH12TRIP0001,200,\n")
        ->assertOk()
        ->assertJsonPath('rows.2.status', 'duplicate')
        ->assertJsonPath('rows.2.errors.0', 'Duplicate of row 3 in this file.')
        ->assertJsonPath('rows.3.status', 'valid');
    bulkCommit($ctx, $first)->assertOk()->assertJsonPath('batch.summary.imported', 3);

    bulkUpload($ctx, 'fastag', "Date & Time,Vehicle Number,Amount,Transaction ID\n"
        ."{$day} 08:00,MH12TRIP0001,200,\n"
        ."{$day} 09:00,MH12TRIP0001,200,B-1\n"
        ."{$day} 11:00,MH12TRIP0001,200,A-1\n"
        ."{$day} 12:00,MH12TRIP0001,200,B-2\n")
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'imported')
        ->assertJsonPath('rows.1.status', 'imported')
        ->assertJsonPath('rows.2.status', 'imported')
        ->assertJsonPath('rows.3.status', 'valid');
});

test('a manually entered expense is flagged as a possible duplicate and needs explicit selection', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $category = tripOwnerExpenseCategory($ctx, 'Toll / FASTag');
    tripActivate($ctx['company'], $ctx['branch']);
    app(TripExpenseService::class)->add($fx['trip'], $ctx['member'], [
        'expense_category_id' => $category->id,
        'expense_date' => $fx['today'],
        'amount' => '350',
    ]);

    $preview = bulkUpload($ctx, 'fastag', "Date,Vehicle No,Amount\n{$fx['today']},MH12TRIP0001,350\n{$fx['today']},MH12TRIP0001,120")
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'potential_duplicate')
        ->assertJsonPath('rows.1.status', 'valid');

    bulkCommit($ctx, $preview)->assertOk()->assertJsonPath('batch.summary.imported', 1);
    bulkCommit($ctx, $preview, [$preview->json('rows.0.id')])
        ->assertOk()
        ->assertJsonPath('batch.summary.imported', 2);
    expect(TripExpense::query()->count())->toBe(3);
});

test('invalid rows can be corrected in place', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => 'GJ01ZZ0001',
        'is_active' => true,
        'ownership' => $ctx['vehicle']->ownership,
        'truck_type_id' => $ctx['vehicle']->truck_type_id,
        'tyre_layout_id' => $ctx['vehicle']->tyre_layout_id,
    ]);

    $preview = bulkUpload($ctx, 'fuel', "Date,Time,Vehicle No,Litres,Rate,Amount\n"
        ."not-a-date,,0001,10,90,\n"
        ."{$fx['today']},25:99,MH12TRIP0001,10,90,\n"
        ."{$fx['today']},,MH12TRIP0001,2,90,abc\n")
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'invalid')
        ->assertJsonPath('rows.0.errors.0', 'Date "not-a-date" is invalid.')
        ->assertJsonPath('rows.0.errors.1', 'Several vehicles match "0001". Choose a vehicle.')
        ->assertJsonPath('rows.1.status', 'invalid')
        ->assertJsonPath('rows.1.errors.0', 'Time "25:99" is invalid.')
        ->assertJsonPath('rows.2.status', 'invalid');

    bulkEdit($ctx, $preview, 0, [
        'transaction_date' => $fx['today'].' 07:30',
        'vehicle_id' => $ctx['vehicle']->id,
        'litres' => '20',
        'rate' => '90',
        'amount' => '',
    ])->assertOk()
        ->assertJsonPath('rows.0.status', 'valid')
        ->assertJsonPath('rows.0.amount', '1800.00')
        ->assertJsonPath('rows.0.transacted_at', $fx['today'].' 07:30:00');

    bulkEdit($ctx, $preview, 1, [
        'transaction_date' => $fx['today'].' 07:30',
    ])->assertOk()->assertJsonPath('rows.1.status', 'valid');

    $fixed = bulkEdit($ctx, $preview, 2, ['amount' => '180'])
        ->assertOk()
        ->assertJsonPath('batch.summary.valid', 3);

    bulkCommit($ctx, $fixed)->assertOk()->assertJsonPath('batch.summary.imported', 3);
    bulkEdit($ctx, $preview, 0, ['amount' => '1'])->assertStatus(422);
});

test('trips are matched by time and ambiguous matches can be assigned manually', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $timezone = tripCompanyTimezone($ctx['company']);
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($fx['today'].' '.$time, $timezone)->timezone(config('app.timezone'));

    $fx['trip']->forceFill([
        'status' => TripStatus::Completed,
        'departure_at' => $at('06:00'),
        'actual_arrival_at' => $at('12:00'),
    ])->save();

    tripActivate($ctx['company'], $ctx['branch']);
    $ctx['billingCustomer'] = Party::query()->findOrFail($fx['trip']->lorryReceipt->billing_customer_party_id);
    $second = tripCreatePendingTrip($ctx);
    $second->forceFill(['status' => TripStatus::InProgress, 'departure_at' => $at('13:00')])->save();

    $preview = bulkUpload($ctx, 'fastag', "Date & Time,Vehicle Number,Amount\n"
        ."{$fx['today']} 08:00,MH12TRIP0001,100\n"
        ."{$fx['today']} 15:00,MH12TRIP0001,100\n"
        ."{$fx['today']},MH12TRIP0001,150\n"
        .'2000-01-01,MH12TRIP0001,90')
        ->assertOk()
        ->assertJsonPath('rows.0.trip_id', $fx['trip']->id)
        ->assertJsonPath('rows.1.trip_id', $second->id)
        ->assertJsonPath('rows.2.status', 'unmatched')
        ->assertJsonCount(2, 'rows.2.trip_options')
        ->assertJsonPath('batch.summary.other_dates', 1)
        ->assertJsonCount(3, 'rows');

    bulkEdit($ctx, $preview, 2, ['trip_id' => $second->id])
        ->assertOk()
        ->assertJsonPath('rows.2.status', 'valid')
        ->assertJsonPath('rows.2.trip_id', $second->id);
});

test('unrecognised columns can be mapped and single-vehicle statements find their vehicle', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];

    $preview = bulkUpload($ctx, 'fastag', "When,Truck ID X,Charge\n{$fx['today']},MH12TRIP0001,80")
        ->assertOk()
        ->assertJsonPath('batch.status', 'uploaded')
        ->assertJsonPath('batch.mapping_error', 'Map the Date & Time column.');
    $url = route('branch.expense-imports.preview', $preview->json('batch.id'));

    bulkAs($ctx);
    test()->postJson($url, ['header_row' => 0, 'column_map' => ['amount' => 2]])->assertStatus(422);

    bulkAs($ctx);
    test()->postJson($url, [
        'header_row' => 0,
        'column_map' => ['transaction_date' => 0, 'vehicle' => 1, 'amount' => 2],
        'statement_date' => $fx['today'],
        'statement_date_to' => $fx['today'],
    ])->assertOk()->assertJsonPath('rows.0.status', 'valid');

    $single = bulkUpload($ctx, 'fastag', "Vehicle: MH12TRIP0001\nTransaction Date,Amount,Toll Plaza\n{$fx['today']},60,Plaza A")
        ->assertOk()
        ->assertJsonPath('batch.vehicle_id', $ctx['vehicle']->id)
        ->assertJsonPath('rows.0.status', 'valid');

    bulkAs($ctx);
    test()->postJson(route('branch.expense-imports.preview', $single->json('batch.id')), [
        'header_row' => 1,
        'column_map' => null,
        'vehicle_id' => $ctx['vehicle']->id,
    ])->assertOk()
        ->assertJsonPath('batch.status', 'uploaded')
        ->assertJsonPath('batch.mapping_error', null)
        ->assertJsonCount(0, 'rows');
});

test('only fuel and fastag are accepted and their templates are recognised', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];

    foreach (['fuel', 'fastag'] as $kind) {
        bulkAs($ctx);
        $template = test()->get(route('branch.expense-imports.template', ['kind' => $kind]))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'exp-xlsx-').'.xlsx';
        file_put_contents($path, $template->getContent());
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue()
            ->and($zip->locateName('xl/worksheets/sheet1.xml'))->not->toBeFalse()
            ->and($zip->getFromName('xl/workbook.xml'))->not->toContain('Instructions');
        $zip->close();

        bulkAs($ctx);
        test()->post(route('branch.expense-imports.upload'), [
            'kind' => $kind,
            'file' => new UploadedFile($path, "{$kind}.xlsx", null, null, true),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('batch.mapping_error', null)
            ->assertJsonPath('batch.status', 'uploaded');
    }

    bulkUpload($ctx, 'general', "Date,Amount\n{$fx['today']},100")->assertStatus(422);

    $legacy = ExpenseImportBatch::query()->firstOrFail();
    DB::table('expense_import_batches')->where('id', $legacy->id)->update(['kind' => 'general']);
    bulkAs($ctx);
    test()->getJson(route('branch.expense-imports.show', $legacy->id))->assertNotFound();
});

test('permissions, freight visibility and company isolation are enforced', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $preview = bulkUpload($ctx, 'fuel', "Date,Vehicle No,Litres,Rate\n{$fx['today']},MH12TRIP0001,10,64")
        ->assertOk()
        ->assertJsonPath('rows.0.amount', '640.00');
    $batchId = $preview->json('batch.id');

    accountingActAs($ctx, $ctx['viewer'], 'viewer-secret');
    test()->post(route('branch.expense-imports.upload'), [
        'kind' => 'fuel',
        'file' => bulkCsv("Date,Vehicle No,Amount\n2026-12-23,MH12TRIP0001,10"),
    ])->assertForbidden();

    $viewer = rbacBranchPersona($ctx, 'customer.viewer_no_freight');
    accountingActAs($ctx, $viewer, 'rbac-persona-secret');
    test()->get(route('branch.expense-imports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('history.0.imported_amount', null));

    accountingActAs($ctx, $viewer, 'rbac-persona-secret');
    test()->getJson(route('branch.expense-imports.show', $batchId))
        ->assertOk()
        ->assertJsonPath('batch.summary.total_amount', null)
        ->assertJsonPath('batch.summary.current_amount', null)
        ->assertJsonPath('rows.0.amount', null)
        ->assertJsonPath('rows.0.rate', null)
        ->assertJsonMissingPath('rows.0.source.rate');

    $other = tripWorkspace([SubscriptionModule::OwnFleet->value], ['accounting']);
    accountingActAs($other, $other['member'], 'member-secret');
    test()->getJson(route('branch.expense-imports.show', $batchId))->assertNotFound();
});

test('bulk expense upload is denied when the expense subscription feature is off', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value], []);
    CompanyCapabilityResolver::invalidate($ctx['company']);
    tripActivate($ctx['company'], $ctx['branch']);

    bulkAs($ctx);
    test()->get(route('branch.expense-imports.index'))->assertForbidden();
    bulkUpload($ctx, 'fuel', "Date,Amount\n2026-12-23,100")->assertForbidden();
});

test('default fuel pump fills blank stations and vendor due posts a vendor payable', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];
    $pump = bulkVendor($ctx, 'Highway Pump', '9822223333');
    $other = bulkVendor($ctx, 'City Fuels', '9822223334', PartyRoleType::GeneralVendor);

    bulkAs($ctx);
    test()->get(route('branch.expense-imports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('vendors', fn ($vendors): bool => collect($vendors)->pluck('id')->contains($pump->id)
                && collect($vendors)->pluck('id')->contains($other->id)));

    $preview = bulkUpload($ctx, 'fuel', "Date,Vehicle No,Amount,Transaction ID,Fuel Station,Vendor Due\n"
        ."{$day},MH12TRIP0001,100,V-1,,Yes\n"
        ."{$day},MH12TRIP0001,200,V-2,city   FUELS,yes\n"
        ."{$day},MH12TRIP0001,300,V-3,Unknown Station,No\n"
        ."{$day},MH12TRIP0001,400,V-4,Unknown Station,Yes\n"
        ."{$day},MH12TRIP0001,500,V-5,,maybe\n"
        ."{$day},MH12TRIP0001,600,V-6,,\n")
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'invalid')
        ->assertJsonPath('rows.0.errors.0', 'Vendor Due needs a vendor. Choose a vendor.')
        ->assertJsonPath('rows.1.status', 'valid')
        ->assertJsonPath('rows.1.vendor_party_id', $other->id)
        ->assertJsonPath('rows.1.vendor_due', true)
        ->assertJsonPath('rows.2.status', 'valid')
        ->assertJsonPath('rows.2.vendor_party_id', null)
        ->assertJsonPath('rows.3.status', 'invalid')
        ->assertJsonPath('rows.4.status', 'invalid')
        ->assertJsonPath('rows.5.vendor_due', false);

    bulkDefaultVendor($ctx, $preview, $ctx['primaryDriver']->id)->assertStatus(422);

    bulkDefaultVendor($ctx, $preview, $pump->id)
        ->assertOk()
        ->assertJsonPath('batch.vendor_party_id', $pump->id)
        ->assertJsonPath('rows.0.status', 'valid')
        ->assertJsonPath('rows.0.location', 'Highway Pump')
        ->assertJsonPath('rows.0.vendor_party_id', $pump->id)
        ->assertJsonPath('rows.1.location', 'city FUELS')
        ->assertJsonPath('rows.1.vendor_party_id', $other->id)
        ->assertJsonPath('rows.2.location', 'Unknown Station')
        ->assertJsonPath('rows.2.vendor_party_id', null)
        ->assertJsonPath('rows.3.status', 'invalid')
        ->assertJsonPath('rows.5.vendor_party_id', $pump->id);

    bulkEdit($ctx, $preview, 3, ['location' => 'Typed Station'])->assertStatus(422);
    bulkEdit($ctx, $preview, 3, ['vendor_party_id' => $other->id])
        ->assertOk()
        ->assertJsonPath('rows.3.status', 'valid')
        ->assertJsonPath('rows.3.location', 'City Fuels')
        ->assertJsonPath('rows.3.vendor_name', 'City Fuels');
    $fixed = bulkEdit($ctx, $preview, 4, ['vendor_due' => 'No'])
        ->assertOk()
        ->assertJsonPath('batch.summary.valid', 6);

    bulkCommit($ctx, $fixed, accountId: $fx['account_id'])
        ->assertOk()
        ->assertJsonPath('batch.summary.imported', 6)
        ->assertJsonPath('rows.0.later_change', null);

    $due = TripExpense::query()->where('amount', '100.00')->firstOrFail();
    $paid = TripExpense::query()->where('amount', '600.00')->firstOrFail();
    $voucherId = AccountingPostingLink::query()->where('source_type', TripExpense::class)->where('source_id', $due->id)->value('accounting_voucher_id');

    expect($due->is_credit_payable)->toBeTrue()
        ->and($due->vendor_party_id)->toBe($pump->id)
        ->and($due->paid_from_bank_cash_account_id)->toBeNull()
        ->and(AccountingVoucher::query()->findOrFail($voucherId)->voucher_type)->toBe(AccountingVoucherType::Purchase)
        ->and($paid->is_credit_payable)->toBeFalse()
        ->and($paid->vendor_party_id)->toBe($pump->id)
        ->and($paid->paid_from_bank_cash_account_id)->toBe($fx['account_id']);

    $fastag = bulkUpload($ctx, 'fastag', "Date,Vehicle No,Amount,Vendor Due\n{$day},MH12TRIP0001,50,Yes")
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'valid')
        ->assertJsonPath('rows.0.vendor_due', false);
    bulkDefaultVendor($ctx, $fastag, $pump->id)->assertStatus(422);
});

test('later expense edits keep the uploaded fuel amount and show in upload history', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];

    $preview = bulkUpload($ctx, 'fuel', "Date,Vehicle No,Litres,Rate,Amount,Transaction ID\n"
        ."{$day},MH12TRIP0001,20,95.1234,1900,E-1\n"
        ."{$day},MH12TRIP0001,10,90,900,E-2\n");
    bulkCommit($ctx, $preview)->assertOk()->assertJsonPath('batch.summary.current_amount', '2800.00');

    $service = app(TripExpenseService::class);
    $expense = TripExpense::query()->where('amount', '1900.00')->firstOrFail();
    $payload = [
        'expense_category_id' => $expense->expense_category_id,
        'expense_date' => $day,
        'is_diesel' => true,
        'diesel_litres' => '20',
        'diesel_rate_per_litre' => '95.1234',
        'remarks' => 'Checked',
    ];

    tripActivate($ctx['company'], $ctx['branch']);
    expect($service->update($fx['trip'], $ctx['member'], $expense, $payload)->amount)->toBe('1900.00');

    $show = route('branch.expense-imports.show', $preview->json('batch.id'));
    bulkAs($ctx);
    test()->getJson($show)->assertOk()->assertJsonPath('rows.0.later_change', null);

    tripActivate($ctx['company'], $ctx['branch']);
    $updated = $service->update($fx['trip'], $ctx['member'], $expense->fresh(), [...$payload, 'diesel_litres' => '10']);
    expect($updated->amount)->toBe('951.23');
    $service->softDelete($fx['trip'], $ctx['member'], TripExpense::query()->where('amount', '900.00')->firstOrFail());

    bulkAs($ctx);
    test()->getJson($show)
        ->assertOk()
        ->assertJsonPath('rows.0.later_change', 'edited')
        ->assertJsonPath('rows.1.later_change', 'deleted')
        ->assertJsonPath('batch.summary.imported_amount', '2800.00')
        ->assertJsonPath('batch.summary.current_amount', '951.23');

    bulkAs($ctx);
    test()->get(route('branch.expense-imports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('history.0.current_amount', '951.23'));

    bulkCommit($ctx, $preview, [$preview->json('rows.0.id')])->assertStatus(422);
    bulkCommit($ctx, $preview, [$preview->json('rows.1.id')])
        ->assertOk()
        ->assertJsonPath('rows.1.status', 'imported')
        ->assertJsonPath('rows.1.later_change', null)
        ->assertJsonPath('batch.summary.imported', 2)
        ->assertJsonPath('batch.summary.current_amount', '1851.23');

    tripActivate($ctx['company'], $ctx['branch']);
    $service->softDelete($fx['trip'], $ctx['member'], TripExpense::query()->where('amount', '900.00')->firstOrFail());
    $reupload = bulkUpload($ctx, 'fuel', "Date,Vehicle No,Litres,Rate,Amount,Transaction ID\n{$day},MH12TRIP0001,10,90,900,E-2\n")
        ->assertOk()
        ->assertJsonPath('rows.0.status', 'valid');
    bulkCommit($ctx, $reupload)->assertOk()->assertJsonPath('batch.summary.imported', 1);

    bulkAs($ctx);
    test()->getJson($show)
        ->assertOk()
        ->assertJsonPath('rows.1.status', 'imported')
        ->assertJsonPath('rows.1.later_change', null);
    bulkCommit($ctx, $preview, [$preview->json('rows.1.id')])->assertStatus(422);
});

test('zero amounts, credits and balance rows are skipped', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];

    $preview = bulkUpload($ctx, 'fastag', "Date & Time,Vehicle Number,Amount,Toll Plaza\n"
        ."{$day} 08:00,MH12TRIP0001,450,Khed Plaza\n"
        ."{$day} 09:00,MH12TRIP0001,0,Khed Plaza\n"
        ."{$day} 10:00,MH12TRIP0001,-25,Khed Plaza\n"
        ."{$day} 11:00,MH12TRIP0001,80 CR,Khed Plaza\n"
        ."Opening Balance,,,0\n")
        ->assertOk()
        ->assertJsonPath('batch.summary.total', 1)
        ->assertJsonPath('batch.summary.skipped', 4)
        ->assertJsonPath('rows.0.amount', '450.00');

    expect($preview->json('rows'))->toHaveCount(1);
});

test('fuel preview keeps only the chosen fuel date', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $other = CarbonImmutable::parse($fx['today'])->subDay()->toDateString();

    bulkAs($ctx);
    $upload = test()->post(route('branch.expense-imports.upload'), [
        'kind' => 'fuel',
        'file' => bulkCsv("Date,Vehicle No,Litres,Rate,Amount\n"
            ."{$fx['today']},MH12TRIP0001,10,90,900\n"
            ."{$other},MH12TRIP0001,8,90,720\n"),
    ], ['Accept' => 'application/json'])->assertOk();

    bulkAs($ctx);
    test()->postJson(route('branch.expense-imports.preview', $upload->json('batch.id')), [
        'header_row' => $upload->json('batch.header_row'),
        'column_map' => $upload->json('batch.column_map'),
        'date_format' => $upload->json('batch.date_format'),
        'vehicle_id' => $upload->json('batch.vehicle_id'),
        'statement_date' => $fx['today'],
    ])
        ->assertOk()
        ->assertJsonPath('batch.summary.total', 1)
        ->assertJsonPath('batch.summary.other_dates', 1)
        ->assertJsonPath('rows.0.amount', '900.00');
});

test('fastag preview keeps the selected date range and rejects an invalid range', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $from = CarbonImmutable::parse($fx['today'])->subDays(2)->toDateString();
    $middle = CarbonImmutable::parse($fx['today'])->subDay()->toDateString();
    $after = CarbonImmutable::parse($fx['today'])->addDay()->toDateString();
    $empty = CarbonImmutable::parse($fx['today'])->addDays(2)->toDateString();

    bulkAs($ctx);
    $upload = test()->post(route('branch.expense-imports.upload'), [
        'kind' => 'fastag',
        'file' => bulkCsv("Date & Time,Vehicle Number,Amount\n"
            ."{$from} 08:00,MH12TRIP0001,100\n"
            ."{$middle} 09:00,MH12TRIP0001,110\n"
            ."{$fx['today']} 10:00,MH12TRIP0001,120\n"
            ."{$after} 11:00,MH12TRIP0001,130\n"),
    ], ['Accept' => 'application/json'])->assertOk();

    $url = route('branch.expense-imports.preview', $upload->json('batch.id'));
    $map = [
        'header_row' => $upload->json('batch.header_row'),
        'column_map' => $upload->json('batch.column_map'),
        'date_format' => $upload->json('batch.date_format'),
        'vehicle_id' => $upload->json('batch.vehicle_id'),
    ];

    bulkAs($ctx);
    test()->postJson($url, $map + [
        'statement_date' => $from,
        'statement_date_to' => $fx['today'],
    ])
        ->assertOk()
        ->assertJsonPath('batch.summary.total', 3)
        ->assertJsonPath('batch.summary.other_dates', 1);

    bulkAs($ctx);
    test()->postJson($url, $map + [
        'statement_date' => $fx['today'],
        'statement_date_to' => $from,
    ])->assertStatus(422);

    bulkAs($ctx);
    test()->postJson($url, $map + [
        'statement_date' => $from,
        'statement_date_to' => CarbonImmutable::parse($from)->addDays(8)->toDateString(),
    ])->assertStatus(422);

    bulkAs($ctx);
    test()->postJson($url, $map + [
        'statement_date' => $empty,
        'statement_date_to' => $empty,
    ])->assertStatus(422);
});

test('expense statements above 5000 sheet rows are read and more than 2000 expense rows are rejected', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];

    $csv = "Date & Time,Vehicle Number,Amount\n";
    for ($i = 0; $i < 5001; $i++) {
        $csv .= "{$day} 08:00,MH12TRIP0001,0\n";
    }
    $csv .= "{$day} 09:00,MH12TRIP0001,75\n";

    bulkUpload($ctx, 'fastag', $csv)
        ->assertOk()
        ->assertJsonPath('batch.summary.total', 1)
        ->assertJsonPath('batch.summary.skipped', 5001)
        ->assertJsonPath('rows.0.amount', '75.00');

    $tooMany = "Date & Time,Vehicle Number,Amount\n";
    for ($i = 0; $i < 2001; $i++) {
        $tooMany .= "{$day} 08:00,MH12TRIP0001,10\n";
    }

    bulkUpload($ctx, 'fastag', $tooMany)->assertStatus(422);
});

test('expense statements above 10000 sheet rows are rejected', function (): void {
    $fx = bulkExpenseFixtures();
    $ctx = $fx['ctx'];
    $day = $fx['today'];

    $csv = "Date & Time,Vehicle Number,Amount\n";
    for ($i = 0; $i < 10000; $i++) {
        $csv .= "{$day} 08:00,MH12TRIP0001,0\n";
    }

    bulkUpload($ctx, 'fastag', $csv)
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', 'The statement has more than 10000 rows. Split it into smaller files.');
});
