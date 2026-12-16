<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApiRequest;
use Illuminate\Http\Request;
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
        $environment = trim((string) $request->query('environment', ''));

        $query = UlipApiRequest::query()
            ->with('user:id,name,email')
            ->orderByDesc('requested_at');

        if ($apiCode !== '') {
            $query->where('api_code', $apiCode);
        }
        if ($status !== '') {
            $query->where('result_status', $status);
        }
        if ($environment !== '') {
            $query->where('environment', $environment);
        }

        $logs = $query->paginate(25)->withQueryString();

        return Inertia::render('admin/ulip/logs', [
            'filters' => [
                'api_code' => $apiCode,
                'result_status' => $status,
                'environment' => $environment,
            ],
            'logs' => $logs->through(fn (UlipApiRequest $row): array => [
                'id' => $row->id,
                'api_code' => $row->api_code,
                'environment' => $row->environment,
                'consumer_type' => $row->consumer_type,
                'purpose' => $row->purpose,
                'result_status' => $row->result_status,
                'was_dispatched' => $row->was_dispatched,
                'http_status' => $row->http_status,
                'duration_ms' => $row->duration_ms,
                'request_identifier_masked' => $row->request_identifier_masked,
                'sanitized_message' => $row->sanitized_message,
                'requested_at' => $row->requested_at?->toIso8601String(),
                'completed_at' => $row->completed_at?->toIso8601String(),
                'user' => $row->user === null ? null : [
                    'id' => $row->user->id,
                    'name' => $row->user->name,
                    'email' => $row->user->email,
                ],
            ]),
        ]);
    }
}
