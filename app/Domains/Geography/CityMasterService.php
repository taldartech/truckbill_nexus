<?php

declare(strict_types=1);

namespace App\Domains\Geography;

use App\Models\City;
use App\Models\State;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Resolve an existing City Master row or create one under a known State.
 * States are never created here.
 */
final class CityMasterService
{
    public function __construct(
        private readonly GeographyLookupService $geography = new GeographyLookupService,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @throws ValidationException
     */
    public function resolveOrCreateForState(
        State $state,
        string $cityName,
        User $actor,
        string $source = 'Party bulk upload',
    ): City {
        $name = trim($cityName);
        if ($name === '') {
            throw ValidationException::withMessages([
                'city' => 'City is required.',
            ]);
        }
        if (mb_strlen($name) > 120) {
            throw ValidationException::withMessages([
                'city' => 'City name must be 120 characters or fewer.',
            ]);
        }

        $existingId = $this->geography->findActiveCityIdByName($state->id, $name);
        if ($existingId !== null) {
            $existing = City::query()->whereKey($existingId)->first();
            if ($existing instanceof City) {
                return $existing;
            }
        }

        $normalized = City::normalizeName($name);
        $matched = City::query()
            ->where('state_id', $state->id)
            ->where('name_normalized', $normalized)
            ->first();

        if ($matched instanceof City) {
            if (! $matched->is_active) {
                throw ValidationException::withMessages([
                    'city' => 'This City exists but is deactivated. Ask an Internal operator to reactivate it.',
                ]);
            }

            return $matched;
        }

        try {
            return $this->withPlatformTenant(function () use ($state, $name, $normalized, $actor, $source): City {
                return DB::transaction(function () use ($state, $name, $normalized, $actor, $source): City {
                    $created = City::query()->create([
                        'state_id' => $state->id,
                        'name' => $name,
                        'name_normalized' => $normalized,
                        'is_active' => true,
                    ]);

                    $this->audit->write(
                        AuditAction::Created,
                        City::class,
                        $created->id,
                        remark: 'City created from '.$source.' by user #'.$actor->id,
                        before: null,
                        after: $created->toArray(),
                    );

                    return $created;
                });
            });
        } catch (UniqueConstraintViolationException) {
            $raced = City::query()
                ->where('state_id', $state->id)
                ->where('name_normalized', $normalized)
                ->first();

            if ($raced instanceof City && $raced->is_active) {
                return $raced;
            }

            throw ValidationException::withMessages([
                'city' => 'City could not be created for the selected State.',
            ]);
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
