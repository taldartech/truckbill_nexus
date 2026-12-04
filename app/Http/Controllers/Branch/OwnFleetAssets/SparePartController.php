<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\SparePart;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class SparePartController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly SparePartService $spareParts,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'search' => $request->string('search')->toString(),
            'classification' => $request->string('classification')->toString(),
            'category' => $request->string('category')->toString(),
            'is_active' => $request->input('is_active', ''),
        ];

        $page = $this->spareParts->search(
            $actor,
            $company,
            $branch,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        $vendors = app(PartyOptionQuery::class)->forRoles(
            $company,
            $branch,
            [PartyRoleType::GeneralVendor],
            150,
        );

        $categories = SparePart::query()
            ->where('company_id', $company->id)
            ->whereNotNull('category_name')
            ->distinct()
            ->orderBy('category_name')
            ->pluck('category_name')
            ->filter(static fn (mixed $v): bool => is_string($v) && $v !== '')
            ->values()
            ->all();

        $vehicleTypes = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (OwnerCatalogueItem $t): array => ['id' => $t->id, 'name' => $t->name])
            ->values()
            ->all();

        $canManage = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_SPARE_PART_MANAGE, $company, $branch);

        return Inertia::render('branch/fleet/inventory/spare-parts/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => [
                'can_manage' => $canManage,
            ],
            'filters' => $filters,
            'spareParts' => [
                'data' => collect($page->items())->map(fn (SparePart $p): array => [
                    'id' => $p->id,
                    'part_code' => $p->part_code,
                    'name' => $p->name,
                    'category_name' => $p->category_name,
                    'part_classification' => $p->part_classification->value,
                    'part_classification_label' => $p->part_classification->label(),
                    'is_serialized' => $p->part_classification->isSerialized(),
                    'manufacturer' => $p->manufacturer,
                    'manufacturer_part_number' => $p->manufacturer_part_number,
                    'alternate_part_number' => $p->alternate_part_number,
                    'unit_of_measurement' => $p->unit_of_measurement,
                    'allows_fractional_qty' => (bool) $p->allows_fractional_qty,
                    'hsn_code' => $p->hsn_code,
                    'gst_rate_percent' => (string) $p->gst_rate_percent,
                    'reorder_level' => (string) $p->reorder_level,
                    'minimum_stock' => (string) $p->minimum_stock,
                    'maximum_stock' => $p->maximum_stock !== null ? (string) $p->maximum_stock : null,
                    'preferred_vendor_party_id' => $p->preferred_vendor_party_id,
                    'preferred_vendor_name' => $p->preferredVendor !== null ? $p->preferredVendor->name : null,
                    'storage_location' => $p->storage_location,
                    'compatible_vehicle_types' => $p->compatible_vehicle_types ?? [],
                    'description' => $p->description,
                    'is_active' => (bool) $p->is_active,
                    'links' => [
                        'update' => route('branch.fleet.spare-parts.update', ['sparePart' => $p], absolute: false),
                        'destroy' => route('branch.fleet.spare-parts.destroy', ['sparePart' => $p], absolute: false),
                    ],
                ])->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'classifications' => array_map(
                static fn (SparePartClassification $c): array => [
                    'value' => $c->value,
                    'label' => $c->label(),
                    'is_serialized' => $c->isSerialized(),
                ],
                SparePartClassification::cases(),
            ),
            'uomOptions' => [
                ['value' => 'piece', 'label' => 'Piece'],
                ['value' => 'set', 'label' => 'Set'],
                ['value' => 'litre', 'label' => 'Litre'],
                ['value' => 'kilogram', 'label' => 'Kilogram'],
                ['value' => 'metre', 'label' => 'Metre'],
            ],
            'categories' => $categories,
            'vendors' => $vendors,
            'vehicleTypes' => $vehicleTypes,
            'storeRoute' => route('branch.fleet.spare-parts.store', absolute: false),
        ]);
    }

    public function options(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $page = $this->spareParts->search(
            $actor,
            $company,
            $branch,
            [
                'search' => $request->string('q')->toString(),
                'classification' => $request->string('classification')->toString(),
                'is_active' => true,
            ],
            perPage: 40,
        );

        return response()->json([
            'options' => collect($page->items())->map(static fn (SparePart $p): array => [
                'id' => $p->id,
                'part_code' => $p->part_code,
                'name' => $p->name,
                'part_classification' => $p->part_classification->value,
                'unit_of_measurement' => $p->unit_of_measurement,
                'allows_fractional_qty' => (bool) $p->allows_fractional_qty,
                'gst_rate_percent' => (string) $p->gst_rate_percent,
                'hsn_code' => $p->hsn_code,
            ])->values()->all(),
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $this->validatePayload($request);
        $this->spareParts->create($actor, $company, $branch, $validated);

        return back()->with('success', 'Spare part created.');
    }

    public function update(Request $request, SparePart $sparePart, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        if ($sparePart->company_id !== $company->id) {
            abort(404);
        }

        $validated = $this->validatePayload($request, requireRemark: true);
        $this->spareParts->update($actor, $company, $branch, $sparePart, $validated, (string) $validated['remark']);

        return back()->with('success', 'Spare part updated.');
    }

    public function destroy(Request $request, SparePart $sparePart, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        if ($sparePart->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $this->spareParts->softDelete($actor, $company, $branch, $sparePart, (string) $validated['remark']);

        return back()->with('success', 'Spare part deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $requireRemark = false): array
    {
        $rules = [
            'part_code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:180'],
            'category_name' => ['nullable', 'string', 'max:80'],
            'part_classification' => ['required', Rule::in(array_map(static fn (SparePartClassification $c): string => $c->value, SparePartClassification::cases()))],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'manufacturer_part_number' => ['nullable', 'string', 'max:120'],
            'alternate_part_number' => ['nullable', 'string', 'max:120'],
            'unit_of_measurement' => ['required', 'string', 'max:24'],
            'allows_fractional_qty' => ['sometimes', 'boolean'],
            'hsn_code' => ['nullable', 'string', 'max:32'],
            'gst_rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reorder_level' => ['nullable', 'numeric', 'min:0'],
            'minimum_stock' => ['nullable', 'numeric', 'min:0'],
            'maximum_stock' => ['nullable', 'numeric', 'min:0'],
            'preferred_vendor_party_id' => ['nullable', 'uuid'],
            'storage_location' => ['nullable', 'string', 'max:120'],
            'compatible_vehicle_types' => ['nullable', 'array'],
            'compatible_vehicle_types.*' => ['string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];

        if ($requireRemark) {
            $rules['remark'] = ['required', 'string', 'max:500'];
        }

        return $request->validate($rules);
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_SPARE_PART_MANAGE, $company, $branch)) {
            abort(403);
        }
    }

    private function assertCanManage(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_SPARE_PART_MANAGE, $company, $branch)) {
            abort(403);
        }
    }
}
