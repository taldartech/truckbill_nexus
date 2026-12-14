<?php

use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Models\PartloadChallan;
use App\Models\PartloadMainChallan;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('saves a Created Main Challan and moves selected Challans to In Progress', function (): void {
    $ctx = partloadWorkspace();
    $a = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $b = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);

    $challans = app(PartloadChallanService::class);
    $challanA = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$a->id],
        'dispatch' => false,
    ]);
    $challanB = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$b->id],
        'dispatch' => false,
    ]);

    $mains = app(PartloadMainChallanService::class);
    $main = $mains->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challanA->id, $challanB->id],
        'truck_freight' => 800,
    ]);

    expect($main->status)->toBe(PartloadMainChallanStatus::Created)
        ->and($main->lines)->toHaveCount(2)
        ->and($challanA->fresh()->status)->toBe(PartloadChallanStatus::InProgress)
        ->and($challanB->fresh()->status)->toBe(PartloadChallanStatus::InProgress)
        ->and($challanA->fresh()->partload_main_challan_id)->toBe($main->id);

    // Already In Progress via Main — independent dispatch does not change status.
    $eligibleIds = $mains->eligibleChallans($ctx['company'], $ctx['branch'])->pluck('id');

    expect($challans->dispatch($challanA->fresh(), $ctx['member'])->status)
        ->toBe(PartloadChallanStatus::InProgress)
        ->and($eligibleIds->contains($challanA->id))->toBeFalse()
        ->and($eligibleIds->contains($challanB->id))->toBeFalse();
});

it('lists only Created challans with the charge columns the form sums', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
        'crossing_freight' => 75,
        'labour_charge' => 40,
        'cash_payment' => 20,
    ]);

    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.main-challans.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/create')
            ->has('eligibleChallans', 1)
            ->where('eligibleChallans.0.id', $challan->id)
            ->where('eligibleChallans.0.crossing_freight', '0.00')
            ->where('eligibleChallans.0.labour_charge', '40.00')
            ->where('eligibleChallans.0.cash_paid', '20.00'));
});

it('stores the legacy total from child challans and ignores posted crossing and other charge', function (): void {
    $ctx = partloadWorkspace();
    $challans = app(PartloadChallanService::class);
    $make = function (array $charges) use ($ctx, $challans): PartloadChallan {
        $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

        return $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'vehicle_id' => $ctx['vehicle']->id,
            'driver_party_id' => $ctx['primaryDriver']->id,
            'lorry_receipt_ids' => [$bilty->id],
            ...$charges,
        ]);
    };

    $first = $make([
        'crossing_freight' => 100,
        'cartage_dalali_pf' => 40,
        'gst_amount' => 18,
        'labour_charge' => 25,
    ]);
    $second = $make([
        'crossing_freight' => 50,
        'cartage_dalali_pf' => 10,
        'gst_amount' => 0,
        'labour_charge' => 5,
    ]);

    partloadActAsBranch($ctx, $ctx['member']);

    $this->post(route('branch.partload.main-challans.store'), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$first->id, $second->id],
        'labour_charge' => 80,
        'truck_freight' => 200,
        'cash_paid' => 15,
        'cash_received' => 10,
        'crossing_freight' => 9999,
        'other_charge' => 500,
        'to_account_party_id' => $ctx['customer']->id,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $main = PartloadMainChallan::query()->latest('created_at')->firstOrFail();

    expect($main->status)->toBe(PartloadMainChallanStatus::Created)
        ->and($main->to_account_party_id)->toBe($ctx['customer']->id)
        ->and((string) $main->crossing_freight)->toBe('0.00')
        ->and((string) $main->cartage_dalali_pf)->toBe('50.00')
        ->and((string) $main->gst_amount)->toBe('18.00')
        ->and((string) $main->other_charge)->toBe('0.00')
        ->and((string) $main->to_pay_amount)->toBe('3000.00')
        ->and((string) $main->total_amount)->toBe('2725.00')
        ->and($first->fresh()->status)->toBe(PartloadChallanStatus::InProgress)
        ->and($second->fresh()->status)->toBe(PartloadChallanStatus::InProgress);
});

it('persists to_account_party_id on create when provided', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
    ]);

    $main = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'to_account_party_id' => $ctx['transporter']->id,
    ]);

    expect($main->to_account_party_id)->toBe($ctx['transporter']->id);
});

it('blocks duplicate challan attachment and releases on cancel', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx);
    $challans = app(PartloadChallanService::class);
    $challan = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
        'dispatch' => false,
    ]);

    $mains = app(PartloadMainChallanService::class);
    $main = $mains->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
    ]);

    expect($main->status)->toBe(PartloadMainChallanStatus::Created)
        ->and($challan->fresh()->partload_main_challan_id)->toBe($main->id);

    expect(fn () => $mains->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
    ]))->toThrow(PartloadConflictException::class);

    expect($challans->dispatch($challan->fresh(), $ctx['member'])->status)
        ->toBe(PartloadChallanStatus::InProgress);

    $mains->cancel($main, $ctx['member'], 'Wrong consolidation');

    expect($main->fresh()->status)->toBe(PartloadMainChallanStatus::Cancelled)
        ->and($challan->fresh()->partload_main_challan_id)->toBeNull()
        ->and(
            PartloadChallan::query()
                ->whereKey($challan->id)
                ->whereNull('partload_main_challan_id')
                ->where('status', PartloadChallanStatus::Created->value)
                ->exists(),
        )->toBeTrue();
});
