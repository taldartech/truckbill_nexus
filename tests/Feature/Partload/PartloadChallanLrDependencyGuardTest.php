<?php

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Exceptions\LorryReceiptConflictException;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function partloadOccupyBilty(array $ctx, LorryReceipt $lr): PartloadChallan
{
    return app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);
}

it('rejects LR cancel while the bilty is on a Created challan', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = partloadOccupyBilty($ctx, $lr);

    expect($challan->status)->toBe(PartloadChallanStatus::Created);

    expect(fn () => app(LorryReceiptService::class)->cancel(
        $lr->fresh() ?? $lr,
        $ctx['member'],
        'Cancel while loaded',
    ))->toThrow(
        LorryReceiptConflictException::class,
        'Cannot cancel LR while it is loaded on an active Partload Challan.',
    );

    expect($lr->fresh()?->status)->toBe(LrStatus::InProgress);
});

it('rejects LR cancel while the bilty is on an In Progress challan', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = partloadMoveChallanInProgress($ctx, partloadOccupyBilty($ctx, $lr));

    expect($challan->status)->toBe(PartloadChallanStatus::InProgress);

    expect(fn () => app(LorryReceiptService::class)->cancel(
        $lr->fresh() ?? $lr,
        $ctx['member'],
        'Cancel while in progress',
    ))->toThrow(
        LorryReceiptConflictException::class,
        'Cannot cancel LR while it is loaded on an active Partload Challan.',
    );

    expect($lr->fresh()?->status)->toBe(LrStatus::InProgress);
});

it('cancels an LR after its Partload challan is cancelled', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = partloadOccupyBilty($ctx, $lr);

    app(PartloadChallanService::class)->cancel($challan, $ctx['member'], 'Released before bilty cancel');

    $cancelled = app(LorryReceiptService::class)->cancel(
        $lr->fresh() ?? $lr,
        $ctx['member'],
        'Bilty cancelled after challan release',
    );

    expect($cancelled->status)->toBe(LrStatus::Cancelled);
});

it('cancels an LR that is not on a Partload challan', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);

    $cancelled = app(LorryReceiptService::class)->cancel($lr, $ctx['member'], 'No challan line');

    expect($cancelled->status)->toBe(LrStatus::Cancelled);
});

it('rejects LR soft-delete while a Created challan still loads the bilty', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    partloadOccupyBilty($ctx, $lr);
    $lr->fresh()?->forceFill(['status' => LrStatus::Pending])->save();

    expect(fn () => app(LorryReceiptService::class)->softDelete(
        $lr->fresh() ?? $lr,
        $ctx['member'],
        'Delete while loaded',
    ))->toThrow(
        LorryReceiptConflictException::class,
        'Cannot soft-delete LR while it is loaded on an active Partload Challan.',
    );

    expect($lr->fresh()?->deleted_at)->toBeNull()
        ->and($lr->fresh()?->status)->toBe(LrStatus::Pending);
});
