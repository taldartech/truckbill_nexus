<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Ulip;

use App\Http\Controllers\Admin\Ulip\Concerns\AuthorizesUlipAdmin;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class UlipSettingsController extends Controller
{
    use AuthorizesUlipAdmin;

    public function index(Request $request): Response
    {
        $this->authorizeUlipView($request);

        return Inertia::render('admin/ulip/settings', [
            'settings' => $this->ulipSettingsSnapshot(),
            'purposes' => config('ulip.purposes', []),
            'default_purpose' => (string) config('ulip.default_purpose'),
        ]);
    }
}
