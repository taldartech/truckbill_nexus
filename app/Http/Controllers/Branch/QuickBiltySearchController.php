<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\QuickBilty\QuickBiltyOverviewAssembler;
use App\Domains\Consignment\QuickBilty\QuickBiltySearchService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class QuickBiltySearchController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly QuickBiltySearchService $search,
        private readonly QuickBiltyOverviewAssembler $assembler,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertAccess($actor, $company, $branch);

        $q = $this->searchQuery($request);
        $results = $q !== '' ? $this->search->search($actor, $company, $branch, $q) : [];

        $overview = null;
        $selected = null;

        if ($q !== '') {
            $exact = $this->search->autoOpenHit($results, $q);
            if ($exact !== null) {
                $selected = LorryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereKey($exact['id'] ?? null)
                    ->first();
            }
        }

        if ($selected instanceof LorryReceipt) {
            $this->assertLr($selected, $company, $branch);
            $this->assertContextEntitled($actor, $company, $branch, $selected);
            $overview = $this->assembler->assemble($actor, $company, $branch, $selected);
        }

        return Inertia::render('branch/quick-bilty-search/index', [
            'query' => $q,
            'results' => $results,
            'overview' => $overview,
            'urls' => [
                'index' => route('branch.quick-bilty-search.index', absolute: false),
                'results' => route('branch.quick-bilty-search.results', absolute: false),
            ],
        ]);
    }

    public function results(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertAccess($actor, $company, $branch);

        $q = $this->searchQuery($request);

        return response()->json([
            'query' => $q,
            'results' => $q !== '' ? $this->search->search($actor, $company, $branch, $q) : [],
        ]);
    }

    public function show(Request $request, LorryReceipt $lorryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertAccess($actor, $company, $branch);
        $this->assertLr($lorryReceipt, $company, $branch);
        $this->assertContextEntitled($actor, $company, $branch, $lorryReceipt);

        $overview = $this->assembler->assemble($actor, $company, $branch, $lorryReceipt);

        return Inertia::render('branch/quick-bilty-search/index', [
            'query' => (string) $lorryReceipt->lr_number,
            'results' => [$this->search->mapHit($lorryReceipt, $company, $branch)],
            'overview' => $overview,
            'urls' => [
                'index' => route('branch.quick-bilty-search.index', absolute: false),
                'results' => route('branch.quick-bilty-search.results', absolute: false),
            ],
        ]);
    }

    private function searchQuery(Request $request): string
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return trim((string) ($validated['q'] ?? ''));
    }

    private function assertAccess(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch)) {
            abort(403, 'Not authorized for Quick Bilty Search.');
        }

        if (! $this->search->canAccess($actor, $company, $branch)) {
            abort(403, 'No entitled business model for Quick Bilty Search.');
        }
    }

    private function assertLr(LorryReceipt $lorryReceipt, Company $company, Branch $branch): void
    {
        if ($lorryReceipt->company_id !== $company->id || $lorryReceipt->branch_id !== $branch->id) {
            abort(404);
        }
    }

    private function assertContextEntitled(
        User $actor,
        Company $company,
        Branch $branch,
        LorryReceipt $lorryReceipt,
    ): void {
        $context = $lorryReceipt->workflow_context->value;

        if (! in_array($context, $this->search->entitledContexts($actor, $company, $branch), true)) {
            abort(403, 'Business model not entitled for this Bilty.');
        }
    }
}
