<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Support;

use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportCategoryService;
use App\Domains\Support\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\Support\SupportCategory;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupportCategoryController extends Controller
{
    public function __construct(
        private readonly SupportCategoryService $categories,
        private readonly SupportTicketAccess $access,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanConfigure($actor);

        $categories = SupportCategory::query()->orderBy('sort_order')->orderBy('name')->get();

        return Inertia::render('admin/support/categories/index', [
            'categories' => $categories->map(fn (SupportCategory $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
                'is_active' => $category->is_active,
                'sort_order' => $category->sort_order,
            ])->values()->all(),
            'store_url' => route('admin.support.categories.store'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = $this->assertInternal($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:2000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        try {
            $this->categories->create($actor, $validated);
        } catch (SupportDomainException $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        }

        return back()->with('success', 'Support category created.');
    }

    private function assertInternal(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal support access required.');
        }

        return $actor;
    }
}
