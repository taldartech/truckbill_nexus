<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domains\WhatsApp\WhatsAppFeatureAvailability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects WhatsApp HTTP surfaces when the global module switch is off.
 */
final class EnsureWhatsAppEnabled
{
    public function __construct(
        private readonly WhatsAppFeatureAvailability $availability,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->availability->ensureModuleEnabled();

        return $next($request);
    }
}
