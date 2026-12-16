<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Domains\Ulip\Enums\UlipEnvironment;
use App\Domains\Ulip\Enums\UlipScopeType;
use App\Domains\Ulip\Support\UlipScopeKey;
use App\Domains\Ulip\Usage\UlipUsageService;
use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApi;
use App\Models\Ulip\UlipApiLimit;
use App\Models\Ulip\UlipApiPermission;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class UlipAccessController extends Controller
{
    use AuthorizesUlipAdmin;

    public function index(Request $request): Response
    {
        $this->authorizeUlipManage($request);

        $apis = UlipApi::query()->orderBy('code')->get();
        $permissions = UlipApiPermission::query()->where('scope_type', UlipScopeType::Global->value)->get()->keyBy('ulip_api_id');
        $limits = UlipApiLimit::query()->where('scope_type', UlipScopeType::Global->value)->get()->keyBy('ulip_api_id');

        return Inertia::render('admin/ulip/access', [
            'apis' => $apis->map(function (UlipApi $api) use ($permissions, $limits): array {
                $permission = $permissions->get($api->id);
                $limit = $limits->get($api->id);

                return [
                    'id' => $api->id,
                    'code' => $api->code,
                    'name' => $api->name,
                    'is_allowed' => $permission?->is_allowed ?? true,
                    'allowed_purposes' => $permission?->allowed_purposes ?? $api->approved_purposes ?? [],
                    'daily_limit' => $limit?->daily_limit ?? $api->default_daily_limit,
                    'monthly_limit' => $limit?->monthly_limit ?? $api->default_monthly_limit,
                ];
            })->values()->all(),
            'save_url' => route('admin.ulip.access.store'),
            'purposes' => array_keys((array) config('ulip.purposes', [])),
        ]);
    }

    public function store(Request $request, UlipUsageService $usageService): RedirectResponse
    {
        $this->authorizeUlipManage($request);

        $validated = $request->validate([
            'rows' => ['required', 'array'],
            'rows.*.api_id' => ['required', 'uuid', 'exists:ulip_apis,id'],
            'rows.*.is_allowed' => ['required', 'boolean'],
            'rows.*.allowed_purposes' => ['nullable', 'array'],
            'rows.*.allowed_purposes.*' => ['string', Rule::in(array_keys((array) config('ulip.purposes', [])))],
            'rows.*.daily_limit' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'rows.*.monthly_limit' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ]);

        DB::transaction(function () use ($validated, $usageService): void {
            $environment = UlipEnvironment::fromConfig(config('ulip.environment'));
            $now = CarbonImmutable::now((string) config('ulip.quota_timezone', 'Asia/Kolkata'));
            $scopeKey = UlipScopeKey::make(UlipScopeType::Global, null, null);

            foreach ($validated['rows'] as $row) {
                $apiId = (string) $row['api_id'];
                $api = UlipApi::query()->findOrFail($apiId);

                UlipApiPermission::query()->updateOrCreate(
                    [
                        'ulip_api_id' => $apiId,
                        'scope_key' => $scopeKey,
                    ],
                    [
                        'scope_type' => UlipScopeType::Global->value,
                        'company_id' => null,
                        'user_id' => null,
                        'is_allowed' => (bool) $row['is_allowed'],
                        'allowed_purposes' => $row['allowed_purposes'] ?? null,
                    ],
                );

                UlipApiLimit::query()->updateOrCreate(
                    [
                        'ulip_api_id' => $apiId,
                        'scope_key' => $scopeKey,
                    ],
                    [
                        'scope_type' => UlipScopeType::Global->value,
                        'company_id' => null,
                        'user_id' => null,
                        'daily_limit' => $row['daily_limit'] ?? null,
                        'monthly_limit' => $row['monthly_limit'] ?? null,
                    ],
                );

                // Mid-period limit changes must seed Redis from durable usage.
                $usageService->ensureCounterReflectsDurableUsage(
                    $environment,
                    $api->code,
                    'daily',
                    $now->format('Y-m-d'),
                    $scopeKey,
                );
                $usageService->ensureCounterReflectsDurableUsage(
                    $environment,
                    $api->code,
                    'monthly',
                    $now->format('Y-m'),
                    $scopeKey,
                );
            }
        });

        return redirect()
            ->route('admin.ulip.access')
            ->with('success', 'ULIP access and limits saved.');
    }
}
