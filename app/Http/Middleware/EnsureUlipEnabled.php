<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\Ulip\Access\UlipFeatureAvailability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects ULIP HTTP surfaces when the global module switch is off.
 * Optional feature key also requires that catalogue feature to be available.
 */
final class EnsureUlipEnabled
{
    public function __construct(
        private readonly UlipFeatureAvailability $availability,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        if ($feature === null || $feature === '') {
            $this->availability->ensureModuleEnabled();
        } else {
            $this->availability->ensureFeature($feature);
        }

        return $next($request);
    }
}
