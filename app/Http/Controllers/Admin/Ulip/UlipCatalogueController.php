<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Domains\Rbac\PermissionCodes;
use App\Domains\Ulip\Enums\UlipImplementationStatus;
use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use App\Models\Ulip\UlipApi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class UlipCatalogueController extends Controller
{
    use AuthorizesUlipAdmin;

    public function index(Request $request): Response
    {
        $actor = $this->authorizeUlipView($request);
        $canManage = $this->ulipInternalAuth()->allows($actor, PermissionCodes::INTERNAL_ULIP_MANAGE);

        $apis = UlipApi::query()->orderBy('category')->orderBy('code')->get();

        return Inertia::render('admin/ulip/catalogue', [
            'canManage' => $canManage,
            'apis' => $apis->map(fn (UlipApi $api): array => [
                'id' => $api->id,
                'code' => $api->code,
                'name' => $api->name,
                'category' => $api->category,
                'implementation_status' => $api->implementation_status->value,
                'is_enabled' => $api->is_enabled,
                'can_toggle' => $canManage
                    && $api->implementation_status === UlipImplementationStatus::Implemented,
                'update_url' => $canManage ? route('admin.ulip.catalogue.update', $api) : null,
            ])->values()->all(),
        ]);
    }

    public function update(Request $request, UlipApi $api): RedirectResponse
    {
        $this->authorizeUlipManage($request);

        if ($api->implementation_status !== UlipImplementationStatus::Implemented) {
            return redirect()
                ->route('admin.ulip.catalogue')
                ->with('error', 'Only implemented APIs can be enabled or disabled.');
        }

        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
        ]);

        $api->forceFill(['is_enabled' => (bool) $validated['is_enabled']])->save();

        return redirect()
            ->route('admin.ulip.catalogue')
            ->with('success', "{$api->code} ".($api->is_enabled ? 'enabled' : 'disabled').'.');
    }
}
