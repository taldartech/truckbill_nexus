<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiRequest;
use App\Models\Ulip\UlipApiUsageDaily;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class UlipDashboardController extends Controller
{
    use AuthorizesUlipAdmin;

    public function __invoke(Request $request): Response
    {
        $this->authorizeUlipView($request);

        $today = Carbon::now((string) config('ulip.quota_timezone', 'Asia/Kolkata'))->toDateString();

        $apis = UlipApi::query()->orderBy('category')->orderBy('code')->get();
        $enabledCount = $apis->where('is_enabled', true)->count();
        $implementedCount = $apis->filter(fn (UlipApi $api): bool => $api->isImplemented())->count();

        $usageToday = UlipApiUsageDaily::query()
            ->where('usage_date', $today)
            ->selectRaw('SUM(dispatched_attempts) as dispatched, SUM(success_count) as success_count, SUM(failed_count) as failed_count')
            ->first();

        $recentRequests = UlipApiRequest::query()
            ->orderByDesc('requested_at')
            ->limit(8)
            ->get(['id', 'api_code', 'environment', 'result_status', 'requested_at', 'was_dispatched']);

        return Inertia::render('admin/ulip/dashboard', [
            'settings' => $this->ulipSettingsSnapshot(),
            'summary' => [
                'api_total' => $apis->count(),
                'api_enabled' => $enabledCount,
                'api_implemented' => $implementedCount,
                'requests_today' => (int) ($usageToday->dispatched ?? 0),
                'success_today' => (int) ($usageToday->success_count ?? 0),
                'failed_today' => (int) ($usageToday->failed_count ?? 0),
            ],
            'recent_requests' => $recentRequests->map(fn (UlipApiRequest $row): array => [
                'id' => $row->id,
                'api_code' => $row->api_code,
                'environment' => $row->environment,
                'result_status' => $row->result_status,
                'requested_at' => $row->requested_at?->toIso8601String(),
                'was_dispatched' => $row->was_dispatched,
            ])->values()->all(),
            'urls' => [
                'catalogue' => route('admin.ulip.catalogue'),
                'mca' => route('admin.ulip.mca.index'),
                'logs' => route('admin.ulip.logs'),
                'settings' => route('admin.ulip.settings'),
            ],
        ]);
    }
}
