<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\Admin\UlipResultPresenter;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Domains\Ulip\Gateway\UlipGateway;
use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class UlipTestController extends Controller
{
    use AuthorizesUlipAdmin;

    public function __construct(
        private readonly UlipGateway $gateway,
        private readonly UlipResultPresenter $presenter,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->authorizeUlipManage($request);
        $canExecute = $this->ulipInternalAuth()->allows($actor, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE)
            || $this->ulipInternalAuth()->allows($actor, PermissionCodes::INTERNAL_ULIP_MANAGE);

        $apis = UlipApi::query()
            ->where('implementation_status', UlipImplementationStatus::Implemented)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'category', 'is_enabled']);

        return Inertia::render('admin/ulip/test', [
            'canExecute' => $canExecute,
            'apis' => $apis->map(fn (UlipApi $api): array => [
                'code' => $api->code,
                'name' => $api->name,
                'category' => $api->category,
                'is_enabled' => $api->is_enabled,
            ])->values()->all(),
            'probe_url' => route('admin.ulip.test.probe'),
            'last_result' => $request->session()->get('ulip_probe_result'),
            'settings' => $this->ulipSettingsSnapshot(),
        ]);
    }

    public function probe(Request $request): RedirectResponse
    {
        $actor = $this->authorizeUlipManage($request);
        if (! $this->ulipInternalAuth()->allows($actor, PermissionCodes::INTERNAL_ULIP_MCA_EXECUTE)) {
            abort(403, 'Execute permission is required for API probes.');
        }

        $validated = $request->validate([
            'api_code' => ['required', 'string', 'max:32'],
            'cin' => ['nullable', 'string', 'max:21'],
            'din' => ['nullable', 'string', 'max:8'],
        ]);

        $input = array_filter([
            'cin' => $validated['cin'] ?? null,
            'din' => $validated['din'] ?? null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        $context = $this->ulipContextFactory()->forProbe($actor);
        $result = $this->gateway->execute($context, $validated['api_code'], $input);

        if ($result->status->value === 'validation_rejected') {
            throw ValidationException::withMessages([
                'cin' => $result->message ?? 'Validation rejected.',
            ]);
        }

        $presented = $this->presenter->present($result);

        return redirect()
            ->route('admin.ulip.test')
            ->with('ulip_probe_result', $presented);
    }
}
