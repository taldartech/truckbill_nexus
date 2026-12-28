<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Enums\TollCategory;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Fastag\FastagLookup;
use App\Domains\Ulip\Fastag\VehicleFastagService;
use App\Domains\Ulip\UlipService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TollPlaza;
use App\Models\TollPlazaMapping;
use App\Models\Trip;
use App\Models\TripTollTransaction;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matches crossings to TOLL_01 plazas and snapshots the estimated single-journey charge.
 */
final class TripTollRateService
{
    public const MAX_LOOKUPS = 10;

    public function __construct(
        private readonly UlipService $ulip,
        private readonly UlipFeatureAvailability $availability,
        private readonly UlipAccessService $access,
        private readonly VehicleFastagService $fastags,
    ) {}

    public function availableTo(User $actor, Company $company, Branch $branch): bool
    {
        return $this->availability->featureAvailable(UlipFeatureAvailability::FEATURE_TOLL_RATES)
            && $this->access->allowsDedicatedApi($actor, 'TOLL_01', $company, $branch);
    }

    /**
     * Estimate newly fetched crossings without failing the crossing fetch itself.
     */
    public function estimateAfterFetch(Trip $trip, User $actor): void
    {
        $company = Company::query()->find($trip->company_id);
        $branch = Branch::query()->find($trip->branch_id);
        if ($company === null || $branch === null || ! $this->availableTo($actor, $company, $branch)) {
            return;
        }

        try {
            $this->update($trip, $actor, refresh: false);
        } catch (ValidationException) {
            // Crossings stay saved; the user can retry with Refresh Toll Rates.
        }
    }

    public function refresh(Trip $trip, User $actor): void
    {
        $this->update($trip, $actor, refresh: true);
    }

    public function search(Trip $trip, User $actor, string $transactionId, string $field, string $term): int
    {
        $transaction = $this->pending($trip)->whereKey($transactionId)->firstOrFail();
        $plazas = $this->lookup($trip, $actor, $field, $term);
        $evaluation = TollPlazaMatcher::evaluate($transaction, $plazas);
        $ordered = collect($evaluation['candidates'])->merge($plazas)->unique('id')->take(25);

        $this->withPending($trip, function (TripTollTransaction $row) use ($ordered): void {
            $row->plaza_candidate_ids = array_values($ordered->map(fn (TollPlaza $plaza): string => $plaza->id)->all());
        }, [$transaction->id]);

        return $ordered->count();
    }

    public function confirmPlaza(Trip $trip, User $actor, string $transactionId, string $plazaId): void
    {
        $transaction = $this->pending($trip)->whereKey($transactionId)->firstOrFail();
        $plaza = TollPlaza::query()->where('company_id', $trip->company_id)->whereKey($plazaId)->firstOrFail();
        $key = TollPlazaMatcher::sourceKey($transaction);

        TollPlazaMapping::query()->updateOrCreate(
            ['company_id' => $trip->company_id, 'source_key' => $key],
            ['source_name' => $transaction->toll_plaza_name, 'toll_plaza_id' => $plaza->id, 'confirmed_by_user_id' => $actor->id],
        );

        $this->withPending($trip, function (TripTollTransaction $row) use ($key, $plaza): void {
            if (TollPlazaMatcher::sourceKey($row) === $key) {
                $this->applyPlaza($row, $plaza);
            }
        });
    }

    public function confirmCategory(Trip $trip, TollCategory $category): void
    {
        $this->withPending($trip, function (TripTollTransaction $row) use ($category): void {
            $row->toll_category = $category;
            $row->category_confirmed = true;
            $this->price($row, $row->tollPlaza);
        });
    }

    private function update(Trip $trip, User $actor, bool $refresh): void
    {
        $rows = $this->pending($trip)->with('tollPlaza')->orderBy('crossed_at')->get();
        if (! $refresh) {
            $rows = $rows->filter(fn (TripTollTransaction $row): bool => $row->toll_plaza_id === null
                && $row->plaza_candidate_ids === null
                && $row->rate_unavailable_reason === null)->values();
        }
        if ($rows->isEmpty()) {
            return;
        }

        $budget = self::MAX_LOOKUPS;
        $plazas = TollPlaza::query()->where('company_id', $trip->company_id)->get()->keyBy('id');
        $mappings = TollPlazaMapping::query()->where('company_id', $trip->company_id)->pluck('toll_plaza_id', 'source_key');
        $refreshed = [];
        $decisions = [];
        $failure = null;

        foreach ($rows as $row) {
            $key = TollPlazaMatcher::sourceKey($row);
            if (isset($decisions[$key])) {
                continue;
            }

            $known = $mappings->get($key) ?? $row->toll_plaza_id;
            $plaza = $known === null ? null : $plazas->get($known);

            if ($plaza !== null) {
                if ($refresh && ! isset($refreshed[$plaza->id]) && $budget > 0) {
                    $budget--;
                    $refreshed[$plaza->id] = true;
                    try {
                        foreach ($this->lookup($trip, $actor, 'toll_code', $plaza->toll_code) as $fresh) {
                            $plazas->put($fresh->id, $fresh);
                        }
                        $plaza = $plazas->get($plaza->id);
                    } catch (ValidationException $e) {
                        $failure = $e;
                        $budget = 0;
                    }
                }
                $decisions[$key] = ['match' => $plaza, 'candidates' => []];

                continue;
            }

            $evaluation = TollPlazaMatcher::evaluate($row, $plazas->values());
            $term = TollPlazaMatcher::searchTerm($row->toll_plaza_name);
            if ($evaluation['match'] === null && $term !== null && $budget > 0) {
                $budget--;
                try {
                    foreach ($this->lookup($trip, $actor, 'toll_name', $term) as $fresh) {
                        $plazas->put($fresh->id, $fresh);
                    }
                    $evaluation = TollPlazaMatcher::evaluate($row, $plazas->values());
                } catch (ValidationException $e) {
                    $failure = $e;
                    $budget = 0;
                }
            }
            $decisions[$key] = $evaluation;
        }

        $this->withPending($trip, function (TripTollTransaction $row) use ($decisions): void {
            $decision = $decisions[TollPlazaMatcher::sourceKey($row)] ?? null;
            if ($decision === null) {
                return;
            }
            if ($decision['match'] !== null) {
                $this->applyPlaza($row, $decision['match']);

                return;
            }

            $row->plaza_candidate_ids = array_map(fn (TollPlaza $plaza): string => $plaza->id, $decision['candidates']);
            $this->price($row, null);
        }, array_values($rows->map(fn (TripTollTransaction $row): string => $row->id)->all()));

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @param  Closure(TripTollTransaction): void  $change
     * @param  list<string>|null  $ids
     */
    private function withPending(Trip $trip, Closure $change, ?array $ids = null): void
    {
        DB::transaction(function () use ($trip, $change, $ids): void {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            $vehicle = Vehicle::withTrashed()->whereKey($trip->vehicle_id)->where('company_id', $trip->company_id)->firstOrFail();
            $tag = $this->fastags->selectedTag($vehicle);
            $tagClass = $tag !== null && $tag->isActive() ? strtoupper(trim((string) $tag->vehicle_class)) : '';

            $rows = $this->pending($trip)
                ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
                ->with('tollPlaza')
                ->lockForUpdate()
                ->get();

            foreach ($rows as $row) {
                if (! $row->category_confirmed) {
                    $crossingClass = strtoupper(trim((string) $row->vehicle_type));
                    $row->toll_category = $tagClass !== '' && $crossingClass === $tagClass ? $vehicle->toll_category : null;
                }

                $change($row);
                $row->save();
            }
        });
    }

    /**
     * @return Builder<TripTollTransaction>
     */
    private function pending(Trip $trip): Builder
    {
        return TripTollTransaction::query()
            ->where('company_id', $trip->company_id)
            ->where('trip_id', $trip->id)
            ->whereDoesntHave('tripExpense');
    }

    private function applyPlaza(TripTollTransaction $row, TollPlaza $plaza): void
    {
        $row->fill([
            'toll_plaza_id' => $plaza->id,
            'plaza_candidate_ids' => null,
            'matched_toll_code' => $plaza->toll_code,
            'matched_toll_name' => $plaza->toll_name,
            'matched_state_name' => $plaza->state_name,
        ]);
        $this->price($row, $plaza);
    }

    private function price(TripTollTransaction $row, ?TollPlaza $plaza): void
    {
        $category = $row->toll_category;
        $rates = $plaza !== null && $category !== null ? ($plaza->rates[$category->value] ?? []) : null;
        $single = $rates['single'] ?? null;
        $crossingDate = $row->crossed_at->timezone('Asia/Kolkata')->toDateString();
        $effective = $plaza?->effective_from?->toDateString();
        $revision = $plaza?->revision_on?->toDateString();

        $reason = match (true) {
            $plaza === null => 'Toll plaza not matched.',
            $category === null => 'Select the vehicle toll category.',
            $effective === null => 'Tariff effective date is unavailable.',
            $crossingDate < $effective => 'Historical tariff for this crossing date is unavailable.',
            $revision !== null && $crossingDate > $revision => 'Published tariff is past its revision date.',
            $single === null || (float) $single <= 0 => 'No single journey rate is published for this category.',
            default => null,
        };

        $row->fill([
            'estimated_charge' => $reason === null ? $single : null,
            'rate_effective_from' => $effective,
            'rate_revision_on' => $revision,
            'rate_snapshot' => $rates,
            'rate_unavailable_reason' => $reason,
        ]);
    }

    /**
     * @return Collection<int, TollPlaza>
     */
    private function lookup(Trip $trip, User $actor, string $field, string $term): Collection
    {
        $result = $this->ulip->toll01(
            FastagLookup::context($actor, 'business_toll_rates', (string) $trip->company_id, (string) $trip->branch_id, 'trip:'.$trip->id),
            tollCode: $field === 'toll_code' ? $term : '',
            tollName: $field === 'toll_name' ? $term : '',
            stateName: $field === 'state_name' ? $term : '',
        );

        if ($result->status === UlipResultStatus::NoData) {
            return new Collection;
        }
        if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
            FastagLookup::fail($result, 'toll', 'Toll rates could not be fetched.');
        }

        /** @var list<array<string, mixed>> $plazas */
        $plazas = $result->data['plazas'];
        $now = CarbonImmutable::now('UTC');

        return new Collection(array_map(fn (array $plaza): TollPlaza => TollPlaza::query()->updateOrCreate(
            ['company_id' => $trip->company_id, 'toll_code' => $plaza['toll_code']],
            [...$plaza, 'normalized_name' => TollPlazaMatcher::normalize((string) $plaza['toll_name']), 'fetched_at' => $now],
        ), $plazas));
    }
}
