<?php

use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Rbac\PermissionCodes;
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

it('stores goods receipt freight and splits delivery freight from crossing freight', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);

    $deliveryLine = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Delivery);
    $forwardLine = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Forward);

    expect($deliveryLine?->basis_of_booking)->toBe('To Pay')
        ->and($deliveryLine?->agent_name)->not->toBeEmpty()
        ->and($deliveryLine?->status)->toBe(PartloadInwardLineStatus::Pending)
        ->and((float) $inward->total_delivery_freight)->toBe(500.0)
        ->and((float) $inward->total_crossing_freight)->toBe(1200.0)
        ->and((float) $inward->total_packages)->toBe(15.0)
        ->and($forwardLine?->disposition)->toBe(PartloadInwardDisposition::Forward);
});

it('rejects an external inward when a goods receipt field is missing', function (): void {
    $ctx = partloadWorkspace();

    expect(fn () => app(PartloadInwardService::class)->createExternal($ctx['company'], $ctx['branch'], $ctx['member'], [
        'challan_number' => 'EXT-MISSING',
        'challan_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lines' => [[
            'gr_number' => 'GR-INCOMPLETE',
            'gr_date' => tripCompanyToday($ctx),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'consignor_party_id' => $ctx['customer']->id,
            'consignee_party_id' => $ctx['customer']->id,
            'goods_type_id' => $ctx['goodsType']->id,
            'packages' => 5,
            'weight_kg' => 100,
            'basis_of_booking' => 'To Pay',
            'freight' => 500,
        ]],
    ]))->toThrow(ValidationException::class);
});

it('lets a pending forward line load on one onward challan and releases it when that challan is cancelled', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);
    $line = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Forward);
    expect($line)->not->toBeNull();

    $challans = app(PartloadChallanService::class);
    $onward = $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['toStation']->id,
        'to_station_id' => $line->to_station_id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [],
        'partload_inward_line_ids' => [$line->id],
    ]);

    expect($line->fresh()->status)->toBe(PartloadInwardLineStatus::Challaned);

    expect(fn () => $challans->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['toStation']->id,
        'to_station_id' => $line->to_station_id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [],
        'partload_inward_line_ids' => [$line->id],
    ]))->toThrow(ValidationException::class);

    $challans->cancel($onward, $ctx['member'], 'Released before the next hop');

    expect($line->fresh()->status)->toBe(PartloadInwardLineStatus::Pending);
});

it('offers only pending delivery inward lines for a delivery receipt', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);
    $deliveryLine = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Delivery);
    $forwardLine = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Forward);
    expect($deliveryLine)->not->toBeNull()
        ->and($forwardLine)->not->toBeNull();

    $sources = app(PartloadDeliveryReceiptService::class)->grSources($ctx['company'], $ctx['branch']);
    $sourceKeys = collect($sources)->pluck('key');

    expect($sourceKeys)->toContain('inward:'.$deliveryLine->id)
        ->and($sourceKeys)->not->toContain('inward:'.$forwardLine->id)
        ->and($deliveryLine->status)->toBe(PartloadInwardLineStatus::Pending);
});

it('updates external GR lines and keeps a forwarded line locked after onward challan', function (): void {
    $ctx = partloadWorkspace();
    $forwardStation = Station::factory()->create([
        'owner_user_id' => $ctx['company']->owner_user_id,
        'name' => 'Forward Lock Hub',
        'city' => 'Pune',
        'state' => 'MH',
        'is_active' => true,
    ]);
    $inward = partloadCreateExternalInward($ctx, [
        'forward_station' => $forwardStation,
        'challan_number' => 'EXT-QTY-001',
    ]);
    $line = $inward->lines->firstWhere('disposition', PartloadInwardDisposition::Forward);
    expect($line)->not->toBeNull();

    $updated = app(PartloadInwardService::class)->update($ctx['company'], $ctx['branch'], $ctx['member'], $inward, [
        'edit_remark' => 'Adjusted forward packages before onward challan',
        'challan_number' => 'EXT-QTY-001',
        'challan_date' => $inward->challan_date?->toDateString(),
        'from_station_id' => $inward->from_station_id,
        'to_station_id' => $inward->to_station_id,
        'vehicle_id' => $inward->vehicle_id,
        'driver_party_id' => $inward->driver_party_id,
        'lines' => $inward->lines->map(function (PartloadInwardLine $existing) use ($line): array {
            $base = [
                'id' => $existing->id,
                'gr_number' => $existing->gr_number,
                'gr_date' => $existing->gr_date?->toDateString(),
                'from_station_id' => $existing->from_station_id,
                'to_station_id' => $existing->to_station_id,
                'consignor_party_id' => $existing->consignor_party_id,
                'consignee_party_id' => $existing->consignee_party_id,
                'goods_type_id' => $existing->goods_type_id,
                'packages' => (float) $existing->packages,
                'weight_kg' => (float) $existing->weight_kg,
                'basis_of_booking' => $existing->basis_of_booking,
                'freight' => (float) $existing->freight,
                'agent_party_id' => $existing->agent_party_id,
            ];
            if ($existing->id === $line->id) {
                $base['packages'] = 8;
                $base['weight_kg'] = 160;
            }

            return $base;
        })->values()->all(),
    ]);

    $edited = $updated->lines->firstWhere('id', $line->id);
    expect($edited)->not->toBeNull()
        ->and((float) $edited->packages)->toBe(8.0)
        ->and((float) $edited->shortage_packages)->toBe(0.0)
        ->and($edited->disposition)->toBe(PartloadInwardDisposition::Forward);

    app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['toStation']->id,
        'to_station_id' => $forwardStation->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [],
        'partload_inward_line_ids' => [$line->id],
    ]);

    expect(fn () => app(PartloadInwardService::class)->update($ctx['company'], $ctx['branch'], $ctx['member'], $updated, [
        'edit_remark' => 'Should fail while challaned',
        'challan_number' => 'EXT-QTY-001',
        'challan_date' => $updated->challan_date?->toDateString(),
        'from_station_id' => $updated->from_station_id,
        'to_station_id' => $updated->to_station_id,
        'vehicle_id' => $updated->vehicle_id,
        'driver_party_id' => $updated->driver_party_id,
        'lines' => $updated->lines->map(fn (PartloadInwardLine $existing): array => [
            'id' => $existing->id,
            'gr_number' => $existing->id === $line->id ? 'CHANGED' : $existing->gr_number,
            'gr_date' => $existing->gr_date?->toDateString(),
            'from_station_id' => $existing->from_station_id,
            'to_station_id' => $existing->to_station_id,
            'consignor_party_id' => $existing->consignor_party_id,
            'consignee_party_id' => $existing->consignee_party_id,
            'goods_type_id' => $existing->goods_type_id,
            'packages' => 1,
            'weight_kg' => 10,
            'basis_of_booking' => $existing->basis_of_booking,
            'freight' => (float) $existing->freight,
            'agent_party_id' => $existing->agent_party_id,
        ])->values()->all(),
    ]))->toThrow(ValidationException::class);

    expect(PartloadInwardLine::query()->find($line->id)?->status)->toBe(PartloadInwardLineStatus::Challaned);
});

it('hides an inward register from another branch', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);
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
    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);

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
    $line = partloadDeliveryInwardLine($ctx, $bilty);
    $inward = $line->inwardRegister->fresh(['lines']) ?? $line->inwardRegister;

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
