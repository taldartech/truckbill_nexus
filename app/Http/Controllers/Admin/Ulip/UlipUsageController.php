<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApiUsageDaily;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class UlipUsageController extends Controller
{
    use AuthorizesUlipAdmin;

    public function index(Request $request): Response
    {
        $this->authorizeUlipView($request);

        $days = max(1, min(90, (int) $request->query('days', 14)));
        $timezone = (string) config('ulip.quota_timezone', 'Asia/Kolkata');
        $end = Carbon::now($timezone)->startOfDay();
        $start = $end->copy()->subDays($days - 1);

        $rows = UlipApiUsageDaily::query()
            ->whereBetween('usage_date', [$start->toDateString(), $end->toDateString()])
            ->orderByDesc('usage_date')
            ->orderBy('api_code')
            ->limit(500)
            ->get();

        $totals = [
            'dispatched' => (int) $rows->sum('dispatched_attempts'),
            'success' => (int) $rows->sum('success_count'),
            'no_data' => (int) $rows->sum('no_data_count'),
            'failed' => (int) $rows->sum('failed_count'),
            'internal_reject' => (int) $rows->sum('internal_reject_count'),
        ];

        return Inertia::render('admin/ulip/usage', [
            'filters' => ['days' => $days],
            'totals' => $totals,
            'rows' => $rows->map(fn (UlipApiUsageDaily $row): array => [
                'usage_date' => $row->usage_date,
                'environment' => $row->environment,
                'api_code' => $row->api_code,
                'scope_type' => $row->scope_type,
                'dispatched_attempts' => $row->dispatched_attempts,
                'success_count' => $row->success_count,
                'no_data_count' => $row->no_data_count,
                'failed_count' => $row->failed_count,
                'internal_reject_count' => $row->internal_reject_count,
            ])->values()->all(),
        ]);
    }
}
