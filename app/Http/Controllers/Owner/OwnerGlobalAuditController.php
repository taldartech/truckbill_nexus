<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\OwnerGlobalPanelService;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Audit\AuditExportService;
use App\Support\Audit\AuditPresentationService;
use App\Support\Audit\AuditQueryFilters;
use App\Support\Audit\AuditQueryService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Cross-company audit feed for Customer Owners (read-only aggregation).
 */
class OwnerGlobalAuditController extends Controller
{
    public function __construct(
        private readonly OwnerGlobalPanelService $panel,
        private readonly AuditQueryService $queries,
        private readonly AuditPresentationService $presentation,
        private readonly AuditExportService $exports,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $filters = AuditQueryFilters::fromRequestArray($request->query());
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));
        $paginator = $this->queries->paginateForOwner($user, $filters, $perPage);
        $entries = array_values($paginator->getCollection()->all());
        $context = $this->presentation->loadContext($entries);

        $branchOptions = Branch::query()
            ->whereIn('company_id', Company::query()
                ->where('owner_user_id', $user->id)
                ->whereNull('deleted_at')
                ->select('id'))
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'company_id'])
            ->map(static fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'company_id' => $branch->company_id,
            ])
            ->values()
            ->all();

        $companyOptions = $this->panel->ownedCompanyFilterOptions($user);

        return Inertia::render('owner/audit/all', [
            'filters' => $filters->toArray(),
            'companyOptions' => $companyOptions,
            'filterOptions' => [
                ...$this->presentation->filterOptions(),
                'companies' => $companyOptions,
                'branches' => $branchOptions,
            ],
            'entries' => [
                'data' => collect($entries)->map(function (AuditEntry $entry) use ($context): array {
                    return $this->presentation->presentListRow(
                        $entry,
                        $context,
                        detailUrl: route('owner.audit.show', $entry->uuid),
                        companyAuditUrl: route('owner.audit.all', ['company' => $entry->company_id]),
                    );
                })->values(),
                'links' => $paginator->linkCollection()->toArray(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                    'per_page' => $paginator->perPage(),
                ],
            ],
            'links' => [
                'index' => route('owner.audit.all'),
                'export' => route('owner.audit.export'),
                'companies' => route('owner.companies.index'),
            ],
            'canExport' => true,
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $entry = $this->queries->findOwnedEntryOrFail($user, $uuid);
        $detail = $this->presentation->presentDetail($entry);

        return Inertia::render('owner/audit/show', [
            'entry' => $detail,
            'links' => [
                'index' => route('owner.audit.all', array_filter([
                    'company' => $entry->company_id,
                ])),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $filters = AuditQueryFilters::fromRequestArray($request->query());
        $format = is_string($request->query('format')) ? (string) $request->query('format') : 'csv';
        $query = $this->queries->baseOwnerQuery($user, $filters);

        return $this->exports->stream($query, $format, 'owner-audit-export');
    }
}
