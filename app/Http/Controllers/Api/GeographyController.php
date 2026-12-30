<?php

namespace App\Http\Controllers\Api;

use App\Domains\Geography\GeographyLookupService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Remote searchable State/City selectors for authenticated forms.
 */
class GeographyController extends Controller
{
    public function __construct(
        private readonly GeographyLookupService $geography = new GeographyLookupService,
    ) {}

    public function states(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'selected_id' => ['nullable', 'uuid'],
        ]);
        $search = isset($validated['q']) ? (string) $validated['q'] : '';

        return response()->json([
            'data' => $this->geography->listActiveStates(
                $search !== '' ? $search : null,
                selectedId: isset($validated['selected_id'])
                    ? (string) $validated['selected_id']
                    : null,
            ),
        ]);
    }

    public function cities(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'state_id' => ['required', 'uuid', 'exists:states,id'],
            'q' => ['nullable', 'string', 'max:120'],
            'selected_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'data' => $this->geography->searchCities(
                (string) $validated['state_id'],
                isset($validated['q']) ? (string) $validated['q'] : null,
                selectedId: isset($validated['selected_id'])
                    ? (string) $validated['selected_id']
                    : null,
            ),
        ]);
    }
}
