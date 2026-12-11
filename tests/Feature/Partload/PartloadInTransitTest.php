<?php

use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Reports\PartloadInTransitService;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('lists in progress challans and excludes created challans', function (): void {
    $ctx = partloadWorkspace();
    $inProgressLr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $createdLr = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);

    $challans = app(PartloadChallanService::class);
    $inProgress = partloadMoveChallanInProgress($ctx, $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$inProgressLr->id],
    ]));

    $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$createdLr->id],
    ]);

    $snapshot = app(PartloadInTransitService::class)->snapshot(
        company: $ctx['company'],
        branch: $ctx['branch'],
        actor: $ctx['member'],
    );

    expect($snapshot['totals']['count'])->toBe(1)
        ->and($snapshot['rows'][0]['id'])->toBe($inProgress->id)
        ->and($snapshot['rows'][0]['line_count'])->toBe(1);
});
