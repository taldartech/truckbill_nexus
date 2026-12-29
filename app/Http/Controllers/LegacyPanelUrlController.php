<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Compatibility redirects from previous panel-prefixed URLs.
 * Destination routes still enforce Owner vs Branch panel middleware.
 */
class LegacyPanelUrlController extends Controller
{
    public function __invoke(Request $request, ?string $any = null): RedirectResponse
    {
        $path = trim((string) $any, '/');
        $target = $this->map($path);
        $query = $request->getQueryString();
        if (is_string($query) && $query !== '') {
            $target .= '?'.$query;
        }

        $status = $request->isMethodSafe() ? 301 : 308;

        return redirect($target, $status);
    }

    private function map(string $path): string
    {
        if ($path === '') {
            return '/dashboard';
        }

        if ($path === 'company' || str_starts_with($path, 'company/')) {
            return '/companies';
        }

        if ($path === 'subscription' || str_starts_with($path, 'subscription/')) {
            $suffix = $path === 'subscription' ? '' : substr($path, strlen('subscription'));

            return '/subscriptions'.$suffix;
        }

        if ($path === 'support' || str_starts_with($path, 'support/')) {
            return '/help/'.ltrim(substr($path, strlen('support')), '/');
        }

        if ($path === 'audit' || str_starts_with($path, 'audit/')) {
            return '/audit-logs'.substr($path, strlen('audit'));
        }

        return '/'.$path;
    }
}
