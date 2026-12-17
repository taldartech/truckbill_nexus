<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApiRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class UlipLogsController extends Controller
{
    use AuthorizesUlipAdmin;

    public function index(Request $request): Response
    {
        $this->authorizeUlipLogs($request);

        $apiCode = trim((string) $request->query('api_code', ''));
        $status = trim((string) $request->query('result_status', ''));
        $userId = trim((string) $request->query('user_id', ''));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $query = UlipApiRequest::query()
            ->with('user:id,name,email')
            ->where('is_authentication_call', false)
            ->orderByDesc('requested_at');

        if ($apiCode !== '') {
            $query->where('api_code', $apiCode);
        }
        if ($status !== '') {
            $query->where('result_status', $status);
        }
        if ($userId !== '' && ctype_digit($userId)) {
            $query->where('user_id', (int) $userId);
        }
        if ($dateFrom !== '') {
            $query->where('requested_at', '>=', Carbon::parse($dateFrom)->startOfDay());
        }
        if ($dateTo !== '') {
            $query->where('requested_at', '<=', Carbon::parse($dateTo)->endOfDay());
        }

        $summaryQuery = (clone $query)->getQuery();
        $totals = [
            'total' => (clone $summaryQuery)->count(),
            'success' => (clone $summaryQuery)->where('result_status', 'success')->count(),
            'no_data' => (clone $summaryQuery)->where('result_status', 'no_data')->count(),
            'failed' => (clone $summaryQuery)->whereNotIn('result_status', [
                'success',
                'no_data',
                'validation_rejected',
                'api_disabled',
                'not_implemented',
                'module_disabled',
                'environment_blocked',
                'access_denied',
                'purpose_rejected',
                'quota_exceeded',
            ])->where('was_dispatched', true)->count(),
        ];

        $logs = $query->paginate(25)->withQueryString();

        return Inertia::render('admin/ulip/logs', [
            'filters' => [
                'api_code' => $apiCode,
                'result_status' => $status,
                'user_id' => $userId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'totals' => $totals,
            'logs' => $logs->through(fn (UlipApiRequest $row): array => [
                'id' => $row->id,
                'attempt_id' => $row->attempt_id,
                'api_code' => $row->api_code,
                'environment' => $row->environment,
                'result_status' => $row->result_status,
                'was_dispatched' => $row->was_dispatched,
                'duration_ms' => $row->duration_ms,
                'requested_at' => $row->requested_at?->toIso8601String(),
                'user' => $row->user === null ? null : [
                    'id' => $row->user->id,
                    'name' => $row->user->name,
                ],
            ]),
        ]);
    }
}
