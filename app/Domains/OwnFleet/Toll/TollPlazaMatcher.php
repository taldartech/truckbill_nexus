<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Models\TollPlaza;
use App\Models\TripTollTransaction;
use Illuminate\Support\Collection;

/**
 * Compares FASTag crossing plazas with TOLL_01 plazas by name, distance and state.
 */
final class TollPlazaMatcher
{
    private const NOISE = ['toll', 'tolls', 'plaza', 'plazas', 'pllaza', 'plazza', 'plasa', 'plza', 'tollplaza', 'fee', 'fees', 'gate', 'booth', 'naka', 'naaka', 'tp'];

    private const NEAR_KM = 3.0;

    private const FAR_KM = 15.0;

    public static function normalize(string $name): string
    {
        $tokens = self::tokens($name);
        $meaningful = array_values(array_diff($tokens, self::NOISE));

        return implode(' ', $meaningful === [] ? $tokens : $meaningful);
    }

    public static function sourceKey(TripTollTransaction $transaction): string
    {
        $location = $transaction->latitude === null || $transaction->longitude === null
            ? ''
            : number_format((float) $transaction->latitude, 2, '.', '').','.number_format((float) $transaction->longitude, 2, '.', '');

        return self::normalize($transaction->toll_plaza_name).'|'.$location;
    }

    /**
     * The most distinctive word of a plaza name, used for the TOLL_01 name search.
     */
    public static function searchTerm(string $name): ?string
    {
        $tokens = array_filter(explode(' ', self::normalize($name)), fn (string $token): bool => strlen($token) >= 3);
        usort($tokens, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $tokens[0] ?? null;
    }

    /**
     * @param  Collection<int, TollPlaza>  $plazas
     * @return array{match: TollPlaza|null, candidates: list<TollPlaza>}
     */
    public static function evaluate(TripTollTransaction $transaction, Collection $plazas): array
    {
        $source = self::normalize($transaction->toll_plaza_name);
        $state = self::stateInName($transaction->toll_plaza_name, $plazas);
        $scored = [];

        foreach ($plazas as $plaza) {
            if ($state !== null && $plaza->state_name !== null && self::tokens($plaza->state_name) !== $state) {
                continue;
            }

            $similarity = self::similarity($source, $plaza->normalized_name);
            $distance = self::distanceKm($transaction, $plaza);
            $near = $distance !== null && $distance <= self::NEAR_KM;

            if (! $near && $similarity < 0.6) {
                continue;
            }

            $strong = $distance === null
                ? $similarity >= 1.0
                : $near && $similarity >= 0.8;

            $scored[] = [
                'plaza' => $plaza,
                'strong' => $strong,
                'near' => $near,
                'rank' => $similarity + ($distance !== null && $distance <= self::FAR_KM ? 1 - $distance / self::FAR_KM : 0),
            ];
        }

        usort($scored, fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);
        $strong = array_values(array_filter($scored, fn (array $row): bool => $row['strong']));
        $nearby = array_filter($scored, fn (array $row): bool => $row['near']);
        $unambiguous = count($strong) === 1 && count($nearby) <= 1
            && ($strong[0]['near'] || count($scored) === 1);

        return [
            'match' => $unambiguous ? $strong[0]['plaza'] : null,
            'candidates' => array_column(array_slice($scored, 0, 10), 'plaza'),
        ];
    }

    private static function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b || str_replace(' ', '', $a) === str_replace(' ', '', $b)) {
            return 1.0;
        }

        $left = explode(' ', $a);
        $right = explode(' ', $b);
        $shared = array_intersect($left, $right);
        $shorter = min(count($left), count($right));
        $containment = count($shared) / $shorter;

        similar_text($a, $b, $percent);

        return max($percent / 100, $containment >= 1.0 ? 0.85 : $containment * 0.8);
    }

    private static function distanceKm(TripTollTransaction $transaction, TollPlaza $plaza): ?float
    {
        if ($transaction->latitude === null || $transaction->longitude === null || $plaza->latitude === null || $plaza->longitude === null) {
            return null;
        }

        $lat1 = deg2rad((float) $transaction->latitude);
        $lat2 = deg2rad((float) $plaza->latitude);
        $dLat = $lat2 - $lat1;
        $dLng = deg2rad((float) $plaza->longitude - (float) $transaction->longitude);
        $h = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($h)));
    }

    /**
     * @param  Collection<int, TollPlaza>  $plazas
     * @return list<string>|null
     */
    private static function stateInName(string $name, Collection $plazas): ?array
    {
        $haystack = ' '.implode(' ', self::tokens($name)).' ';
        foreach ($plazas->pluck('state_name')->filter()->unique() as $state) {
            $tokens = self::tokens((string) $state);
            if ($tokens !== [] && str_contains($haystack, ' '.implode(' ', $tokens).' ')) {
                return $tokens;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function tokens(string $value): array
    {
        $clean = trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($value)));

        return $clean === '' ? [] : explode(' ', $clean);
    }
}
