<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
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
 * Internal Admin platform audit workspace.
 *
 * Authorization reuses INTERNAL_AUDIT_VIEW / INTERNAL_AUDIT_EXPORT.
 * Field-level redaction via SensitiveFieldFilter covers financial/security secrets
 * without additive view_platform / view_financial permission codes in this batch.
 */
class PlatformAuditController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly AuditQueryService $queries,
        private readonly AuditPresentationService $presentation,
        private readonly AuditExportService $exports,
    ) {}

    public function index(Request $request): Response
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_AUDIT_VIEW);

        $filters = AuditQueryFilters::fromRequestArray($request->query());
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));
        $paginator = $this->queries->paginateForInternal($filters, $perPage);
        $entries = $paginator->getCollection()->all();
        $context = $this->presentation->loadContext($entries);

        /** @var User $actor */
        $actor = $request->user();
        $canExport = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_AUDIT_EXPORT);

        return Inertia::render('admin/audit/index', [
            'filters' => $filters->toArray(),
            'filterOptions' => [
                ...$this->presentation->filterOptions(),
                'companies' => Company::query()
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->limit(500)
                    ->get(['id', 'name', 'owner_user_id'])
                    ->map(static fn (Company $company): array => [
                        'id' => $company->id,
                        'name' => $company->name,
                        'owner_id' => $company->owner_user_id !== null ? (string) $company->owner_user_id : null,
                    ])
                    ->values()
                    ->all(),
                'branches' => Branch::query()
                    ->whereNull('deleted_at')
                    ->orderBy('name')
                    ->limit(500)
                    ->get(['id', 'name', 'company_id'])
                    ->map(static fn (Branch $branch): array => [
                        'id' => $branch->id,
                        'name' => $branch->name,
                        'company_id' => $branch->company_id,
                    ])
                    ->values()
                    ->all(),
                'owners' => User::query()
                    ->customer()
                    ->whereIn('id', Company::query()->whereNull('deleted_at')->select('owner_user_id'))
                    ->orderBy('name')
                    ->limit(500)
                    ->get(['id', 'name', 'email'])
                    ->map(static fn (User $owner): array => [
                        'id' => (string) $owner->id,
                        'name' => $owner->name,
                        'email' => $owner->email,
                    ])
                    ->values()
                    ->all(),
            ],
            'entries' => [
                'data' => collect($entries)->map(function (AuditEntry $entry) use ($context): array {
                    return $this->presentation->presentListRow(
                        $entry,
                        $context,
                        detailUrl: route('admin.audit.show', $entry->uuid),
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
                'index' => route('admin.audit.index'),
                'export' => route('admin.audit.export'),
            ],
            'canExport' => $canExport,
        ]);
    }

    public function show(Request $request, string $uuid): Response
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_AUDIT_VIEW);

        $entry = $this->queries->findInternalEntryOrFail($uuid);

        return Inertia::render('admin/audit/show', [
            'entry' => $this->presentation->presentDetail($entry),
            'links' => [
                'index' => route('admin.audit.index'),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_AUDIT_EXPORT);

        $filters = AuditQueryFilters::fromRequestArray($request->query());
        $format = is_string($request->query('format')) ? (string) $request->query('format') : 'csv';
        $query = $this->queries->baseInternalQuery($filters);

        return $this->exports->stream($query, $format, 'platform-audit-export');
    }
}
