<?php

use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('bilty register filters market ownership and awaiting hire for dashboard deep links', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $awaiting = brokerCreateBrokerLr($ctx);
    $withHire = brokerCreateLorryHire($ctx);

    seedBranchSession($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['member']);

    $this->get(route('branch.lorry-receipts.index', [
        'ownership' => 'market',
        'status' => LrStatus::Pending->value,
        'without_lorry_hire' => 1,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/lorry-receipts/index')
            ->where('filters.ownership', 'market')
            ->where('filters.without_lorry_hire', '1')
            ->where('filters.status', LrStatus::Pending->value)
            ->has('lorryReceipts.data', 1)
            ->where('lorryReceipts.data.0.id', $awaiting->id)
            ->where('lorryReceipts.data.0.id', fn (string $id): bool => $id !== $withHire->lorry_receipt_id));
});

test('awaiting hire register shows only pending broker bilties without a lorry hire', function (): void {
    brokerGrantLorryHirePermissions();
    brokerGrantInvoicePermissions();
    $ctx = tripWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['lorry_hire_voucher', 'invoice'],
    );
    tripActivate($ctx['company'], $ctx['branch']);

    $awaiting = brokerCreateBrokerLr($ctx);
    $withHire = brokerCreateLorryHire($ctx);
    $pendingOwnFleet = tripCreateOwnFleetLr($ctx);
    $deliveredOwnFleet = tripCreateOwnFleetLr($ctx);
    $deliveredOwnFleet->forceFill(['status' => LrStatus::Delivered->value])->save();

    seedBranchSession($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['member']);

    $this->get(route('branch.lorry-receipts.index', [
        'without_lorry_hire' => 1,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/lorry-receipts/index')
            ->where('filters.without_lorry_hire', '1')
            ->where('filters.status', LrStatus::Pending->value)
            ->has('lorryReceipts.data', 1)
            ->where('lorryReceipts.data.0.id', $awaiting->id)
            ->where('lorryReceipts.data.0.id', fn (string $id): bool => $id !== $withHire->lorry_receipt_id)
            ->where('lorryReceipts.data.0.id', fn (string $id): bool => $id !== $pendingOwnFleet->id)
            ->where('lorryReceipts.data.0.id', fn (string $id): bool => $id !== $deliveredOwnFleet->id));
});

test('lorry hire register status open returns pending and active and excludes cancelled', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $openHire = brokerCreateLorryHire($ctx);
    $cancelledHire = brokerCreateLorryHire($ctx);
    $cancelledHire->forceFill(['status' => LorryHireStatus::Cancelled->value])->save();

    seedBranchSession($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['member']);

    $this->get(route('branch.broker.lorry-hires.index', [
        'status' => 'open',
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/lorry-hires/index')
            ->where('filters.status', 'open')
            ->where('statusOptions.0.value', 'open')
            ->has('lorryHires.data', 1)
            ->where('lorryHires.data.0.id', $openHire->id)
            ->where('lorryHires.data.0.id', fn (string $id): bool => $id !== $cancelledHire->id));
});

test('branch dashboard exposes clickable broker attention deep links', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerCreateBrokerLr($ctx);
    brokerCreateLorryHire($ctx);
    brokerCreateBrokerLr($ctx);

    seedBranchSession($ctx['company'], $ctx['branch']);
    $this->actingAs($ctx['member']);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/dashboard')
            ->missing('insights.modules')
            ->where('insights.alerts', function ($alerts): bool {
                $pendingHire = collect($alerts)->firstWhere('key', 'pending_lorry_hire');
                $transporter = collect($alerts)->firstWhere('key', 'transporter_payments');

                return is_array($pendingHire)
                    && str_contains((string) $pendingHire['href'], 'without_lorry_hire=1')
                    && str_contains((string) $pendingHire['href'], 'ownership=market')
                    && is_array($transporter)
                    && str_contains((string) $transporter['href'], 'status=open');
            }));
});
