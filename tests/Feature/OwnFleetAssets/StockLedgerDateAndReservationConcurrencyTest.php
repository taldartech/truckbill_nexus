<?php

declare(strict_types=1);

/**
 * P10-CON-002 — authoritative stock date validation under balance lock and reservation binding.
 */

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Company;
use App\Models\JobCard;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

uses()->group('concurrency');

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('backdated stock movement is rejected after a later-dated movement posts under the same balance lock scope', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'DATE-LOCK',
        'name' => 'Date Lock Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'DATE-FLT',
        'name' => 'Date Lock Filter',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);

    $ledger = app(StockLedgerService::class);
    $today = CompanyBusinessClock::today($company);
    $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();

    $ledger->recordOpeningStock($owner, $company, $branch, $store, $part, '5', '100', $yesterday, 'OPEN-Y');

    $backdateRejected = false;

    DB::transaction(function () use ($ledger, $owner, $company, $branch, $store, $part, $today, $yesterday, &$backdateRejected): void {
        $ledger->postInbound(
            actor: $owner,
            company: $company,
            branch: $branch,
            store: $store,
            part: $part,
            transactionType: StockTransactionType::PurchaseReceipt,
            quantity: '2',
            unitCost: '120',
            transactionDate: $today,
            sourceType: 'purchase',
            sourceId: (string) Str::uuid(),
            sourceDocumentNumber: 'P-CURRENT',
        );

        try {
            $ledger->postOutbound(
                actor: $owner,
                company: $company,
                branch: $branch,
                store: $store,
                part: $part,
                transactionType: StockTransactionType::DirectMaintenanceIssue,
                quantity: '1',
                transactionDate: $yesterday,
                sourceType: 'maintenance',
                sourceId: (string) Str::uuid(),
            );
        } catch (ValidationException) {
            $backdateRejected = true;
        }
    });

    expect($backdateRejected)->toBeTrue();
});

test('reservation consumption rejects cross job card source binding and release after full consumption is idempotent', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'RES-BIND',
        'name' => 'Reservation Binding Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'RES-PART',
        'name' => 'Reserved Part',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);

    $ledger = app(StockLedgerService::class);
    $today = CompanyBusinessClock::today($company);
    $ledger->recordOpeningStock($owner, $company, $branch, $store, $part, '3', '50', $today);

    $jobA = (string) Str::uuid();
    $jobB = (string) Str::uuid();

    $reservation = $ledger->reserve(
        $owner,
        $company,
        $branch,
        $store,
        $part,
        '2',
        JobCard::class,
        $jobA,
        'Reserved for JC-A',
    );

    expect(fn () => $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $part,
        transactionType: StockTransactionType::JobCardIssue,
        quantity: '1',
        transactionDate: $today,
        sourceType: JobCard::class,
        sourceId: $jobB,
        reservationId: $reservation->id,
    ))->toThrow(ValidationException::class);

    $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $part,
        transactionType: StockTransactionType::JobCardIssue,
        quantity: '2',
        transactionDate: $today,
        sourceType: JobCard::class,
        sourceId: $jobA,
        reservationId: $reservation->id,
    );

    /** @var StockReservation $freshRes */
    $freshRes = StockReservation::query()->findOrFail($reservation->id);
    expect($freshRes->status)->toBe('fulfilled');

    $released = $ledger->releaseReservation($owner, $company, $branch, $freshRes, 'Already fulfilled');
    expect($released->status)->toBe('fulfilled');
});

test('duplicate issue against last unit fails while duplicate job card return inbound is guarded by business services', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['spare_parts_store']);
    /** @var User $owner */
    $owner = $ctx['owner'];
    /** @var Company $company */
    $company = $ctx['company'];
    $branch = $ctx['branch'];

    app(CompanyAccessService::class)->activateContext($owner, $company, $branch);

    $store = app(FleetStoreService::class)->create($owner, $company, $branch, [
        'store_code' => 'DUP-ISS',
        'name' => 'Duplicate Issue Store',
        'branch_id' => $branch->id,
    ]);
    $part = app(SparePartService::class)->create($owner, $company, $branch, [
        'part_code' => 'DUP-P',
        'name' => 'Duplicate Issue Part',
        'part_classification' => SparePartClassification::Consumable->value,
        'unit_of_measurement' => 'piece',
    ]);

    $ledger = app(StockLedgerService::class);
    $today = CompanyBusinessClock::today($company);
    $ledger->recordOpeningStock($owner, $company, $branch, $store, $part, '1', '25', $today);

    $sourceId = (string) Str::uuid();

    $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $part,
        transactionType: StockTransactionType::JobCardIssue,
        quantity: '1',
        transactionDate: $today,
        sourceType: 'job_card',
        sourceId: $sourceId,
        sourceDocumentNumber: 'JC-DUP-1',
    );

    expect(fn () => $ledger->postOutbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $part,
        transactionType: StockTransactionType::JobCardIssue,
        quantity: '1',
        transactionDate: $today,
        sourceType: 'job_card',
        sourceId: $sourceId,
        sourceDocumentNumber: 'JC-DUP-2',
    ))->toThrow(ValidationException::class);

    $ledger->postInbound(
        actor: $owner,
        company: $company,
        branch: $branch,
        store: $store,
        part: $part,
        transactionType: StockTransactionType::JobCardReturn,
        quantity: '1',
        unitCost: '25',
        transactionDate: $today,
        sourceType: 'job_card',
        sourceId: $sourceId,
        sourceDocumentNumber: 'JC-RET-1',
    );

    expect((string) $ledger->getBalanceSnapshot($company, $store, $part)?->physical_qty)->toBe('1.000');
});
