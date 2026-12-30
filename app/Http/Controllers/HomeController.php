<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Workspace\WorkspaceLandingController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Application gateway at `/`.
 * Guests go to login. Authenticated users reuse workspace landing so panel,
 * branch session, verification, and access restrictions stay unchanged.
 */
class HomeController extends Controller
{
    public function __invoke(
        Request $request,
        WorkspaceLandingController $landing,
    ): RedirectResponse {
        if ($request->user() === null) {
            return redirect()->route('login');
        }

        return $landing($request);
    }
}
