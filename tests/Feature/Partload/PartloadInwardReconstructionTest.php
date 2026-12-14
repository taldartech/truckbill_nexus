<?php

use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Models\Branch;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadInwardLine;
use App\Models\Station;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    config(['auth.customer_session_test_claim' => true]);
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

it('lists only in progress challans for inward at the receiving branch', function (): void {
    $ctx = partloadWorkspace();
    $created = partloadChallanFor($ctx);
    $inProgress = partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx));
    $received = partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx));
    app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $received->id,
    ]);

    $eligible = app(PartloadInwardService::class)
        ->eligibleChallansForInward($ctx['company'], $ctx['branch'])
        ->pluck('id');

    expect($eligible)->toContain($inProgress->id)
        ->and($eligible)->not->toContain($created->id)
        ->and($eligible)->not->toContain($received->id)
        ->and($received->fresh()->status)->toBe(PartloadChallanStatus::Completed);
});

it('stores goods receipt freight and splits delivery freight from crossing freight', function (): void {
    $ctx = partloadWorkspace();
    $delivery = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $forward = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $challan = partloadMoveChallanInProgress($ctx, app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$delivery->id, $forward->id],
    ]));

    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [
            ['lorry_receipt_id' => $delivery->id, 'disposition' => PartloadInwardDisposition::Delivery->value],
            ['lorry_receipt_id' => $forward->id, 'disposition' => PartloadInwardDisposition::Forward->value],
        ],
    ]);

    $deliveryLine = $inward->lines->firstWhere('lorry_receipt_id', $delivery->id);
    $forwardLine = $inward->lines->firstWhere('lorry_receipt_id', $forward->id);

    expect($deliveryLine?->basis_of_booking)->toBe('To Pay')
        ->and($deliveryLine?->agent_name)->not->toBeEmpty()
        ->and($deliveryLine?->status)->toBe(PartloadInwardLineStatus::Pending)
        ->and((float) $inward->total_delivery_freight)->toBe((float) $delivery->freight_total)
        ->and((float) $inward->total_crossing_freight)->toBe((float) $forward->freight_total)
        ->and((float) $inward->total_packages)->toBe(
            (float) $challan->lines->sum(fn ($line) => (float) $line->packages),
        )
        ->and($forwardLine?->disposition)->toBe(PartloadInwardDisposition::Forward);
});

it('rejects an inward when a goods receipt field is missing', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx);
    $bilty->goodsRows()->delete();
    $challan = partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx, $bilty));

    expect(fn () => app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
    ]))->toThrow(ValidationException::class);
});

it('lets a pending forward line load on one onward challan and releases it when that challan is cancelled', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $inbound = partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx, $bilty));
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $inbound->id,
        'lines' => [[
            'lorry_receipt_id' => $bilty->id,
            'disposition' => PartloadInwardDisposition::Forward->value,
        ]],
    ]);
    $line = $inward->lines->firstOrFail();

    $challans = app(PartloadChallanService::class);
    expect($challans->eligibleBilties($ctx['company'], $ctx['branch'])->modelKeys())->toContain($bilty->id);

    $onward = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
    ]);

    expect($line->fresh()->status)->toBe(PartloadInwardLineStatus::Challaned)
        ->and($challans->eligibleBilties($ctx['company'], $ctx['branch'])->modelKeys())->not->toContain($bilty->id);

    expect(fn () => $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
    ]))->toThrow(PartloadConflictException::class);

    $challans->cancel($onward, $ctx['member'], 'Released before the next hop');

    expect($line->fresh()->status)->toBe(PartloadInwardLineStatus::Pending)
        ->and($challans->eligibleBilties($ctx['company'], $ctx['branch'])->modelKeys())->toContain($bilty->id);
});

it('offers only pending delivery inward lines for a delivery receipt', function (): void {
    $ctx = partloadWorkspace();
    $local = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $onward = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::Paid);
    $challan = partloadMoveChallanInProgress($ctx, app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$local->id, $onward->id],
    ]));

    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [
            ['lorry_receipt_id' => $local->id, 'disposition' => PartloadInwardDisposition::Delivery->value],
            ['lorry_receipt_id' => $onward->id, 'disposition' => PartloadInwardDisposition::Forward->value],
        ],
    ]);

    $sources = app(PartloadDeliveryReceiptService::class)->grSources($ctx['company'], $ctx['branch']);
    $sourceIds = collect($sources)->pluck('lorry_receipt_id');

    expect($sourceIds)->toContain($local->id)
        ->and($sourceIds)->not->toContain($onward->id)
        ->and($inward->lines->firstWhere('lorry_receipt_id', $local->id)?->status)->toBe(PartloadInwardLineStatus::Pending);
});

it('updates received quantities and keeps a forwarded line locked', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx);
    $challan = partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx, $bilty));
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
        'lines' => [[
            'lorry_receipt_id' => $bilty->id,
            'packages' => 4,
            'weight_kg' => 800,
            'disposition' => PartloadInwardDisposition::Delivery->value,
        ]],
    ]);
    $line = $inward->lines->firstOrFail();

    $updated = app(PartloadInwardService::class)->update($ctx['company'], $ctx['branch'], $ctx['member'], $inward, [
        'inward_date' => now()->toDateString(),
        'lines' => [[
            'id' => $line->id,
            'packages' => 3,
            'weight_kg' => 700,
            'disposition' => PartloadInwardDisposition::Forward->value,
            'is_damaged' => true,
        ]],
    ]);

    $edited = $updated->lines->firstOrFail();
    expect($edited->disposition)->toBe(PartloadInwardDisposition::Forward)
        ->and((float) $edited->packages)->toBe(3.0)
        ->and((float) $edited->shortage_packages)->toBe(2.0)
        ->and($edited->is_damaged)->toBeTrue()
        ->and((float) $updated->total_crossing_freight)->toBe((float) $bilty->freight_total);

    app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
    ]);

    expect(fn () => app(PartloadInwardService::class)->update($ctx['company'], $ctx['branch'], $ctx['member'], $updated, [
        'lines' => [[
            'id' => $line->id,
            'packages' => 1,
            'weight_kg' => 100,
            'disposition' => PartloadInwardDisposition::Delivery->value,
        ]],
    ]))->toThrow(ValidationException::class);

    expect(PartloadInwardLine::query()->find($line->id)?->status)->toBe(PartloadInwardLineStatus::Challaned);
});

it('hides an inward register from another branch', function (): void {
    $ctx = partloadWorkspace();
    $inward = app(PartloadInwardService::class)->createFromChallan(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        ['partload_challan_id' => partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx))->id],
    );
    $other = Branch::factory()->create([
        'company_id' => $ctx['company']->id,
        'name' => 'Other Hub',
    ]);

    expect(fn () => app(PartloadInwardService::class)->findForBranch($ctx['company'], $other, $inward->id))
        ->toThrow(PartloadDomainException::class);
});

it('creates external inward lines without bilties and splits totals by disposition', function (): void {
    $ctx = partloadWorkspace();
    $forwardStation = Station::factory()->create([
        'owner_user_id' => $ctx['company']->owner_user_id,
        'name' => 'External Forward Station',
        'city' => 'Pune',
        'state' => 'MH',
        'is_active' => true,
    ]);

    $inward = app(PartloadInwardService::class)->createExternal($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_number' => 'EXT-1001',
        'challan_date' => now()->toDateString(),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lines' => [
            [
                'gr_number' => 'GR-D1',
                'gr_date' => now()->toDateString(),
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'consignor_party_id' => $ctx['customer']->id,
                'consignee_party_id' => $ctx['customer']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'packages' => 5,
                'weight_kg' => 50,
                'basis_of_booking' => 'To Pay',
                'freight' => 500,
                'agent_party_id' => $ctx['transporter']->id,
            ],
            [
                'gr_number' => 'GR-D2',
                'gr_date' => now()->toDateString(),
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'consignor_party_id' => $ctx['customer']->id,
                'consignee_party_id' => $ctx['customer']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'packages' => 10,
                'weight_kg' => 80,
                'basis_of_booking' => 'Paid',
                'freight' => 300,
                'agent_party_id' => $ctx['transporter']->id,
            ],
            [
                'gr_number' => 'GR-F1',
                'gr_date' => now()->toDateString(),
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $forwardStation->id,
                'consignor_party_id' => $ctx['customer']->id,
                'consignee_party_id' => $ctx['customer']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'packages' => 3,
                'weight_kg' => 30,
                'basis_of_booking' => 'Paid',
                'freight' => 1200,
                'agent_party_id' => $ctx['transporter']->id,
            ],
            [
                'gr_number' => 'GR-F2',
                'gr_date' => now()->toDateString(),
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $forwardStation->id,
                'consignor_party_id' => $ctx['customer']->id,
                'consignee_party_id' => $ctx['customer']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'packages' => 7,
                'weight_kg' => 70,
                'basis_of_booking' => 'To Pay',
                'freight' => 700,
                'agent_party_id' => $ctx['transporter']->id,
            ],
        ],
    ]);

    expect($inward->lines->every(fn (PartloadInwardLine $line): bool => $line->lorry_receipt_id === null))->toBeTrue()
        ->and((float) $inward->total_packages)->toBe(25.0)
        ->and((float) $inward->total_delivery_freight)->toBe(800.0)
        ->and((float) $inward->total_crossing_freight)->toBe(1900.0)
        ->and($inward->lines->where('disposition', PartloadInwardDisposition::Delivery)->count())->toBe(2)
        ->and($inward->lines->where('disposition', PartloadInwardDisposition::Forward)->count())->toBe(2);
});

it('rejects external inward lines with unsupported booking basis', function (): void {
    $ctx = partloadWorkspace();

    expect(fn () => partloadCreateExternalInward($ctx, [
        'lines' => [[
            'gr_number' => 'GR-TBB',
            'gr_date' => now()->toDateString(),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'consignor_party_id' => $ctx['customer']->id,
            'consignee_party_id' => $ctx['customer']->id,
            'goods_type_id' => $ctx['goodsType']->id,
            'packages' => 2,
            'weight_kg' => 20,
            'basis_of_booking' => 'To Be Billed',
            'freight' => 100,
            'agent_party_id' => $ctx['transporter']->id,
        ]],
    ]))->toThrow(ValidationException::class);
});

it('blocks deleting an inward register when a line is challaned', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);
    $line = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Forward);
    expect($line)->not->toBeNull();
    $line?->forceFill(['status' => PartloadInwardLineStatus::Challaned])->save();

    expect(fn () => app(PartloadInwardService::class)->destroy(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        $inward->fresh() ?? $inward,
        'Should be blocked',
    ))->toThrow(PartloadConflictException::class);
});

it('exposes the next inward number on the create page', function (): void {
    $ctx = partloadWorkspace();
    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.inwards.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/create')
            ->has('nextInwardNumber'));
});

it('renders inward create show and edit with goods receipt fields', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $challan = partloadMoveChallanInProgress($ctx, partloadChallanFor($ctx, $bilty));
    $inward = app(PartloadInwardService::class)->createFromChallan($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_challan_id' => $challan->id,
    ]);

    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.inwards.show', $inward))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/show')
            ->where('inward.lines.0.basis_of_booking', 'To Pay')
            ->where('inward.lines.0.status', 'pending')
            ->where('inward.lines.0.freight', (string) $bilty->fresh()->freight_total)
            ->has('urls.edit'));

    partloadActAsBranch($ctx, $ctx['member']);

    $this->get(route('branch.partload.inwards.edit', $inward))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/inwards/edit')
            ->where('inward.lines.0.goods_name', $ctx['goodsType']->name));
});

/**
 * @param  array<string, mixed>  $ctx
 */
function partloadChallanFor(array $ctx, ?LorryReceipt $bilty = null): PartloadChallan
{
    $bilty ??= partloadCreateBilty($ctx);

    return app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
    ]);
}
