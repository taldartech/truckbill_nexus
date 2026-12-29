<?php

namespace App\Domains\Geography;

use App\Models\City;
use App\Models\State;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Central State/City lookup and validation for Master-based address forms.
 * Names are derived exclusively from selected Master records — no client text fallback.
 */
final class GeographyLookupService
{
    /**
     * @return list<array{id: string, name: string, code: string, gst_code: string}>
     */
    public function listActiveStates(
        ?string $search = null,
        int $limit = 50,
        ?string $selectedId = null,
    ): array {
        $query = State::query()
            ->where('country_code', 'IN')
            ->where('is_active', true);

        $search = trim((string) $search);
        if ($search !== '') {
            CaseInsensitiveLike::whereAnyContains($query, ['name', 'code'], $search);
            $this->orderBySearchRelevance($query, ['name', 'code'], $search);
        } else {
            $query->orderBy('name');
        }

        /** @var list<array{id: string, name: string, code: string, gst_code: string}> $states */
        $states = array_values($query->limit($limit)->get()->map(fn (State $state): array => [
            'id' => $state->id,
            'name' => $state->name,
            'code' => $state->code,
            'gst_code' => $state->gst_code,
        ])->all());

        return $this->includeSelectedState($states, $selectedId);
    }

    /**
     * @return list<array{id: string, name: string, state_id: string}>
     */
    public function searchCities(
        string $stateId,
        ?string $search = null,
        int $limit = 40,
        ?string $selectedId = null,
    ): array {
        $state = State::query()->whereKey($stateId)->where('is_active', true)->first();
        if ($state === null) {
            return [];
        }

        $query = City::query()
            ->where('state_id', $state->id)
            ->where('is_active', true);

        $search = trim((string) $search);
        if ($search !== '') {
            CaseInsensitiveLike::whereAnyContains($query, ['name'], $search);
            $this->orderBySearchRelevance($query, ['name'], $search);
        } else {
            $query->orderBy('name');
        }

        /** @var list<array{id: string, name: string, state_id: string}> $cities */
        $cities = array_values($query->limit($limit)->get()->map(fn (City $city): array => [
            'id' => $city->id,
            'name' => $city->name,
            'state_id' => $city->state_id,
        ])->all());

        return $this->includeSelectedCity($cities, $state->id, $selectedId);
    }

    /**
     * Resolve an active India State master ID by exact name or ISO code (case-insensitive).
     */
    public function findActiveStateIdByName(string $stateName): ?string
    {
        $name = trim($stateName);
        if ($name === '') {
            return null;
        }

        $needle = mb_strtolower($name, 'UTF-8');

        $state = State::query()
            ->where('country_code', 'IN')
            ->where('is_active', true)
            ->where(function ($query) use ($needle): void {
                $query->whereRaw('lower(name) = ?', [$needle])
                    ->orWhereRaw('lower(code) = ?', [$needle]);
            })
            ->first();

        return $state?->id;
    }

    /**
     * Resolve an active City master ID by name within a State (exact, then normalized prefix).
     */
    public function findActiveCityIdByName(string $stateId, string $cityName): ?string
    {
        $name = trim($cityName);
        if ($name === '' || ! $this->looksLikeUuid($stateId)) {
            return null;
        }

        $normalized = City::normalizeName($name);
        $city = City::query()
            ->where('state_id', $stateId)
            ->where('is_active', true)
            ->where(function ($query) use ($name, $normalized): void {
                $query->whereRaw('lower(name) = ?', [mb_strtolower($name)])
                    ->orWhere('name_normalized', $normalized)
                    ->orWhere('name_normalized', 'like', $normalized.'%');
            })
            ->orderByRaw(
                'case when lower(name) = ? then 0 when name_normalized = ? then 1 when name_normalized like ? then 2 else 3 end',
                [mb_strtolower($name), $normalized, $normalized.'%'],
            )
            ->orderBy('name')
            ->first();

        return $city?->id;
    }

    /**
     * Resolve Master geographic IDs into authoritative ID + denormalized name pairs.
     * Client-supplied names are ignored once IDs are known; CRM Lead free-text is handled separately.
     *
     * @return array{state_id: string|null, city_id: string|null, state: string|null, city: string|null}
     */
    public function resolveAddressFields(?string $stateId, ?string $cityId): array
    {
        $state = null;
        $city = null;

        if (filled($stateId)) {
            if (! $this->looksLikeUuid((string) $stateId) || str_starts_with((string) $stateId, 'custom:')) {
                throw ValidationException::withMessages([
                    'state_id' => 'Select a valid State from the master list.',
                ]);
            }

            $state = State::query()->whereKey($stateId)->where('is_active', true)->first();
            if ($state === null) {
                throw ValidationException::withMessages([
                    'state_id' => 'Select a valid State from the master list.',
                ]);
            }
        }

        if (filled($cityId)) {
            if (! $this->looksLikeUuid((string) $cityId) || str_starts_with((string) $cityId, 'custom:')) {
                throw ValidationException::withMessages([
                    'city_id' => 'Select a valid City from the master list.',
                ]);
            }

            $city = City::query()->whereKey($cityId)->where('is_active', true)->first();
            if ($city === null) {
                throw ValidationException::withMessages([
                    'city_id' => 'Select a valid City from the master list.',
                ]);
            }

            if ($state === null || $city->state_id !== $state->id) {
                throw ValidationException::withMessages([
                    'city_id' => 'City must belong to the selected State.',
                ]);
            }
        }

        return [
            'state_id' => $state?->id,
            'city_id' => $city?->id,
            'state' => $state?->name,
            'city' => $city?->name,
        ];
    }

    /**
     * @return Collection<int, State>
     */
    public function allActiveStates(): Collection
    {
        return State::query()
            ->where('country_code', 'IN')
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  list<array{id: string, name: string, code: string, gst_code: string}>  $states
     * @return list<array{id: string, name: string, code: string, gst_code: string}>
     */
    private function includeSelectedState(array $states, ?string $selectedId): array
    {
        if ($selectedId === null || $selectedId === '' || ! $this->looksLikeUuid($selectedId)) {
            return $states;
        }

        foreach ($states as $state) {
            if ($state['id'] === $selectedId) {
                return $states;
            }
        }

        $selected = State::query()
            ->whereKey($selectedId)
            ->where('country_code', 'IN')
            ->where('is_active', true)
            ->first();
        if ($selected === null) {
            return $states;
        }

        array_unshift($states, [
            'id' => $selected->id,
            'name' => $selected->name,
            'code' => $selected->code,
            'gst_code' => $selected->gst_code,
        ]);

        return $states;
    }

    /**
     * @param  list<array{id: string, name: string, state_id: string}>  $cities
     * @return list<array{id: string, name: string, state_id: string}>
     */
    private function includeSelectedCity(
        array $cities,
        string $stateId,
        ?string $selectedId,
    ): array {
        if ($selectedId === null || $selectedId === '' || ! $this->looksLikeUuid($selectedId)) {
            return $cities;
        }

        foreach ($cities as $city) {
            if ($city['id'] === $selectedId) {
                return $cities;
            }
        }

        $selected = City::query()
            ->whereKey($selectedId)
            ->where('state_id', $stateId)
            ->where('is_active', true)
            ->first();
        if ($selected === null) {
            return $cities;
        }

        array_unshift($cities, [
            'id' => $selected->id,
            'name' => $selected->name,
            'state_id' => $selected->state_id,
        ]);

        return $cities;
    }

    private function looksLikeUuid(string $value): bool
    {
        return (bool) preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $value,
        );
    }

    /**
     * Exact match → prefix match → substring match, then alphabetical.
     *
     * @param  Builder<State>|Builder<City>  $query
     * @param  list<string>  $columns
     */
    private function orderBySearchRelevance(Builder $query, array $columns, string $search): void
    {
        $needle = mb_strtolower(trim($search), 'UTF-8');
        $prefix = $needle.'%';
        $connection = $query->getConnection();
        if (! $connection instanceof Connection) {
            return;
        }

        $driver = $connection->getDriverName();

        $bindings = [$needle, $prefix];
        if (count($columns) === 1) {
            $relevanceSql = $driver === 'pgsql'
                ? 'CASE WHEN LOWER(name) = ? THEN 0 WHEN LOWER(name) LIKE ? THEN 1 ELSE 2 END'
                : 'CASE WHEN LOWER(`name`) = ? THEN 0 WHEN LOWER(`name`) LIKE ? THEN 1 ELSE 2 END';
        } else {
            $relevanceSql = $driver === 'pgsql'
                ? 'CASE WHEN LOWER(name) = ? THEN 0 WHEN LOWER(name) LIKE ? THEN 1 WHEN LOWER(code) = ? THEN 0 WHEN LOWER(code) LIKE ? THEN 1 ELSE 2 END'
                : 'CASE WHEN LOWER(`name`) = ? THEN 0 WHEN LOWER(`name`) LIKE ? THEN 1 WHEN LOWER(`code`) = ? THEN 0 WHEN LOWER(`code`) LIKE ? THEN 1 ELSE 2 END';
            $bindings = [$needle, $prefix, $needle, $prefix];
        }

        $query->orderByRaw($relevanceSql, $bindings)
            ->orderBy('name');
    }
}
