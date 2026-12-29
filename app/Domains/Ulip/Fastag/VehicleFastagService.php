<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Fastag;

use App\Domains\Ulip\Enums\TollCategory;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\FastagIdentifier;
use App\Domains\Ulip\UlipService;
use App\Models\Branch;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleFastag;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fetches and stores FASTag details for a Truck Master vehicle.
 * Vehicle master fields are never overwritten by a lookup.
 */
final class VehicleFastagService
{
    public function __construct(
        private readonly UlipService $ulip,
        private readonly AuditWriter $audit,
    ) {}

    public function fetch(User $user, Vehicle $vehicle, Branch $branch): void
    {
        $result = $this->ulip->fastag02(
            FastagLookup::context($user, 'business_fastag_details', (string) $vehicle->company_id, (string) $branch->id, 'vehicle:'.$vehicle->id),
            FastagIdentifier::normalize($vehicle->registration_number),
        );

        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            FastagLookup::fail($result, 'fastag', 'FASTag details could not be fetched.');
        }

        /** @var list<array<string, mixed>> $tags */
        $tags = $result->data['tags'];

        DB::transaction(function () use ($vehicle, $tags): void {
            $this->lockVehicle($vehicle);
            $fetchedAt = now();

            foreach ($tags as $tag) {
                VehicleFastag::query()->updateOrCreate(
                    ['company_id' => $vehicle->company_id, 'vehicle_id' => $vehicle->id, 'tag_id' => $tag['tag_id']],
                    [...$tag, 'last_fetched_at' => $fetchedAt],
                );
            }

            $returned = array_column($tags, 'tag_id');
            $this->tags($vehicle)->whereNotIn('tag_id', $returned)->update(['is_selected' => false, 'tag_status' => null]);

            $active = $this->tags($vehicle)->whereIn('tag_id', $returned)->get()
                ->filter(fn (VehicleFastag $tag): bool => $tag->isActive());

            $selected = $active->firstWhere('is_selected', true)
                ?? ($active->count() === 1 ? $active->first() : null);

            $this->applySelection($vehicle, $selected?->id);
        });
    }

    public function select(Vehicle $vehicle, string $fastagId): void
    {
        DB::transaction(function () use ($vehicle, $fastagId): void {
            $this->lockVehicle($vehicle);
            $tag = $this->tags($vehicle)->whereKey($fastagId)->first();
            if ($tag === null || ! $tag->isActive()) {
                throw ValidationException::withMessages(['fastag' => 'Only an active FASTag can be selected.']);
            }

            $this->applySelection($vehicle, $tag->id);
            $this->audit->write(
                AuditAction::Updated,
                Vehicle::class,
                $vehicle->id,
                remark: 'Select vehicle FASTag',
                after: ['fastag_id' => $tag->id, 'tag' => $tag->maskedTagId()],
            );
        });
    }

    public function setTollCategory(Vehicle $vehicle, ?TollCategory $category): void
    {
        DB::transaction(function () use ($vehicle, $category): void {
            $locked = $this->lockVehicle($vehicle);
            $before = $locked->toll_category?->value;
            if ($before === $category?->value) {
                return;
            }

            $locked->forceFill(['toll_category' => $category])->save();
            $vehicle->setAttribute('toll_category', $category);
            $this->audit->write(
                AuditAction::Updated,
                Vehicle::class,
                $vehicle->id,
                remark: 'Set vehicle toll category',
                before: ['toll_category' => $before],
                after: ['toll_category' => $category?->value],
            );
        });
    }

    public function selectedTag(Vehicle $vehicle): ?VehicleFastag
    {
        return $this->tags($vehicle)->where('is_selected', true)->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function payloadForVehicle(Vehicle $vehicle): array
    {
        /** @var Collection<int, VehicleFastag> $tags */
        $tags = $this->tags($vehicle)->orderByDesc('issued_on')->orderBy('id')->get();
        $lastFetched = $tags->max('last_fetched_at');

        return [
            'tags' => $tags->map(fn (VehicleFastag $tag): array => [
                'id' => $tag->id,
                'registration_number' => $tag->registration_number,
                'masked_tag_id' => $tag->maskedTagId(),
                'vehicle_class' => $tag->vehicle_class,
                'status' => $tag->statusInterpretation(),
                'status_code' => $tag->tag_status,
                'bank_id' => $tag->bank_id,
                'issued_on' => $tag->issued_on?->format('d-M-Y'),
                'is_commercial' => $tag->is_commercial,
                'is_selected' => $tag->is_selected,
                'last_updated' => $tag->last_fetched_at->copy()->timezone('Asia/Kolkata')->format('d-M-Y h:i A'),
            ])->values()->all(),
            'last_updated' => $lastFetched?->copy()->timezone('Asia/Kolkata')->format('d-M-Y h:i A'),
            'toll_category' => $vehicle->toll_category?->value,
            'toll_category_label' => $vehicle->toll_category?->label(),
            'toll_categories' => TollCategory::options(),
        ];
    }

    private function applySelection(Vehicle $vehicle, ?string $fastagId): void
    {
        $this->tags($vehicle)->where('is_selected', true)->update(['is_selected' => false]);
        if ($fastagId !== null) {
            $this->tags($vehicle)->whereKey($fastagId)->update(['is_selected' => true]);
        }
    }

    /** @return Builder<VehicleFastag> */
    private function tags(Vehicle $vehicle): Builder
    {
        return VehicleFastag::query()
            ->where('company_id', $vehicle->company_id)
            ->where('vehicle_id', $vehicle->id);
    }

    private function lockVehicle(Vehicle $vehicle): Vehicle
    {
        return Vehicle::query()
            ->whereKey($vehicle->id)
            ->where('company_id', $vehicle->company_id)
            ->lockForUpdate()
            ->firstOrFail();
    }
}
