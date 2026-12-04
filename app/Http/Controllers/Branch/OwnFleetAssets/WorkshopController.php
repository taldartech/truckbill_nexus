<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\OwnFleetAssets\Enums\WorkshopType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Workshop\WorkshopService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Workshop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class WorkshopController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FleetAssetAccess $fleetAccess,
        private readonly WorkshopService $workshops,
        private readonly CompanyCapabilityResolver $capabilities,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );

        $canManage = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS)
            && $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_JOB_CARD_MANAGE);

        $rows = [];
        foreach ($this->workshops->list($company, false) as $ws) {
            $rows[] = [
                'id' => $ws->id,
                'code' => $ws->code,
                'name' => $ws->name,
                'workshop_type' => $ws->workshop_type->value,
                'workshop_type_label' => $ws->workshop_type->label(),
                'vendor_name' => $ws->vendor?->name,
                'store_name' => $ws->associatedStore?->name,
                'branch_name' => $ws->branch?->name,
                'contact_person' => $ws->contact_person,
                'contact_phone' => $ws->contact_phone,
                'address' => $ws->address,
                'is_active' => $ws->is_active,
            ];
        }

        $stores = [];
        foreach (app(FleetStoreService::class)->listAccessible($actor, $company, $branch) as $store) {
            $stores[] = ['id' => $store->id, 'name' => $store->name, 'store_code' => $store->store_code];
        }

        return Inertia::render('branch/fleet/workshops/index', [
            'company' => ['id' => $company->id, 'name' => $company->name],
            'branch' => ['id' => $branch->id, 'name' => $branch->name],
            'can_manage' => $canManage,
            'workshops' => $rows,
            'options' => [
                'workshop_types' => WorkshopType::options(),
                'vendors' => app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::GeneralVendor, 150),
                'stores' => $stores,
            ],
            'links' => [
                'index' => route('branch.fleet.workshops.index', absolute: false),
                'store' => route('branch.fleet.workshops.store', absolute: false),
                'job_cards' => route('branch.fleet.job-cards.index', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:160'],
            'workshop_type' => ['required', Rule::in(['internal', 'external'])],
            'vendor_party_id' => ['nullable', 'uuid'],
            'associated_store_id' => ['nullable', 'uuid'],
            'address' => ['nullable', 'string', 'max:300'],
            'contact_person' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'available_services' => ['nullable', 'array'],
            'available_services.*' => ['string', 'max:80'],
        ]);

        $ws = $this->workshops->create($actor, $company, $branch, $data);

        return back()->with('success', "Workshop [{$ws->name}] created.");
    }

    public function toggle(Request $request, Workshop $workshop, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($workshop->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:250'],
        ]);

        $this->workshops->toggle($actor, $company, $branch, $workshop, (bool) $data['is_active'], $data['remark']);

        return back()->with('success', 'Workshop status updated.');
    }
}
