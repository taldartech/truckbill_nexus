<?php

declare(strict_types=1);

use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('persists challan delivery at party from legacy Delivery At agent field', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    $challan = app(PartloadChallanService::class)->create(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        [
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $ctx['primaryDriver']->id,
            'lorry_receipt_ids' => [$bilty->id],
            'delivery_at_party_id' => $ctx['customer']->id,
            'to_account_party_id' => $ctx['transporter']->id,
        ],
    );

    expect($challan->fresh()->delivery_at_party_id)->toBe($ctx['customer']->id)
        ->and($challan->fresh()->to_account_party_id)->toBe($ctx['transporter']->id)
        ->and($challan->fresh()->loadMissing('deliveryAtParty')->deliveryAtParty?->name)
        ->toBe($ctx['customer']->name);

    partloadActAsBranch($ctx, $ctx['member']);
    $this->get(route('branch.partload.challans.print', $challan))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/print')
            ->where('challan.delivery_at_party_id', $ctx['customer']->id)
            ->where('challan.delivery_at_party_name', $ctx['customer']->name));
});
