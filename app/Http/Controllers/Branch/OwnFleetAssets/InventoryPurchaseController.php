<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\OwnFleetAssets\Enums\PurchaseGstType;
use App\Domains\OwnFleetAssets\Enums\PurchasePaymentStatus;
use App\Domains\OwnFleetAssets\Enums\PurchaseReturnSettlementType;
use App\Domains\OwnFleetAssets\Enums\SparePartClassification;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DocumentAttachment;
use App\Models\FleetStore;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseItem;
use App\Models\InventoryPurchaseReturn;
use App\Models\SparePart;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InventoryPurchaseController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly InventoryPurchaseService $purchases,
        private readonly FleetStoreService $stores,
        private readonly AccountingReportExporter $exporter,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'search' => $request->string('search')->toString(),
            'store_id' => $request->string('store_id')->toString(),
            'supplier_party_id' => $request->string('supplier_party_id')->toString(),
            'payment_status' => $request->string('payment_status')->toString(),
            'status' => $request->string('status')->toString(),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
            'asset_category' => $request->string('asset_category')->toString(),
        ];

        $page = $this->purchases->paginate(
            $actor,
            $company,
            $branch,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        $canViewAmounts = $this->canViewAmounts($actor, $company, $branch);
        $canPurchase = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_PURCHASE, $company, $branch);
        $canExport = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_EXPORT, $company, $branch);

        $purchaseIds = collect($page->items())->map(static fn (InventoryPurchase $p): string => $p->id)->all();
        $attachmentsByPurchase = [];
        if ($purchaseIds !== []) {
            $attachmentsByPurchase = DocumentAttachment::query()
                ->where('company_id', $company->id)
                ->where('parent_type', DocumentParentTypes::INVENTORY_PURCHASE)
                ->whereIn('parent_id', $purchaseIds)
                ->whereNull('deleted_at')
                ->with('storedFile')
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('parent_id')
                ->map(static function ($group): array {
                    return $group->map(static function (DocumentAttachment $att): array {
                        $stored = $att->storedFile;
                        $downloadable = $stored !== null && $stored->isDownloadable();

                        return [
                            'id' => $att->id,
                            'original_name' => $stored !== null ? $stored->original_name : 'Invoice File',
                            'is_downloadable' => $downloadable,
                            'download_url' => $downloadable
                                ? route('branch.documents.download', ['attachment' => $att->id], absolute: false)
                                : null,
                        ];
                    })->values()->all();
                })
                ->all();
        }

        $stores = $this->stores->listAccessible($actor, $company, $branch, ['active_only' => true])
            ->map(static fn ($s): array => [
                'id' => $s->id,
                'store_code' => $s->store_code,
                'name' => $s->name,
            ])
            ->values()
            ->all();

        $parts = SparePart::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('part_code')
            ->limit(400)
            ->get()
            ->map(static fn (SparePart $p): array => [
                'id' => $p->id,
                'part_code' => $p->part_code,
                'name' => $p->name,
                'unit_of_measurement' => $p->unit_of_measurement,
                'allows_fractional_qty' => (bool) $p->allows_fractional_qty && ! $p->part_classification->isSerialized(),
                'gst_rate_percent' => (string) $p->gst_rate_percent,
                'part_classification' => $p->part_classification->value,
                'part_classification_label' => $p->part_classification->label(),
                'is_serialized' => $p->part_classification->isSerialized(),
                'manufacturer' => $p->manufacturer,
                'manufacturer_part_number' => $p->manufacturer_part_number,
                'hsn_code' => $p->hsn_code,
            ])
            ->values()
            ->all();

        $suppliers = app(PartyOptionQuery::class)->forRoles(
            $company,
            $branch,
            [PartyRoleType::GeneralVendor, PartyRoleType::PumpVendor],
            200,
        );

        $bankAccounts = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(static function ($q) use ($branch): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->orderBy('name')
            ->get()
            ->map(static fn (BankCashAccount $a): array => [
                'id' => $a->id,
                'name' => $a->name,
                'account_kind' => $a->account_kind,
            ])
            ->values()
            ->all();

        $vendorSummary = $this->purchases->vendorOutstandingSummary(
            $actor,
            $company,
            $branch,
            $filters['supplier_party_id'] !== '' ? $filters['supplier_party_id'] : null,
            $canViewAmounts,
        );

        $rows = collect($page->items())->map(function (InventoryPurchase $p) use ($canViewAmounts, $attachmentsByPurchase): array {
            $remaining = $this->purchases->remainingPayableForPurchase($p);

            return [
                'id' => $p->id,
                'purchase_number' => $p->purchase_number,
                'supplier_party_id' => $p->supplier_party_id,
                'supplier_name' => $p->supplier->name,
                'supplier_invoice_number' => $p->supplier_invoice_number,
                'supplier_invoice_date' => $p->supplier_invoice_date?->toDateString(),
                'receipt_date' => $p->receipt_date->toDateString(),
                'store_id' => $p->store_id,
                'store_name' => $p->store->name,
                'asset_categories' => $p->items->map(fn (InventoryPurchaseItem $it): string => $it->classification_snapshot ?: $it->sparePart->part_classification->value)->unique()->values()->all(),
                'gst_type' => $p->gst_type->value,
                'gst_type_label' => $p->gst_type->label(),
                'subtotal_amount' => $this->freightPresentation->presentAmount($p->subtotal_amount, $canViewAmounts),
                'discount_amount' => $this->freightPresentation->presentAmount($p->discount_amount, $canViewAmounts),
                'taxable_amount' => $this->freightPresentation->presentAmount($p->taxableAmount(), $canViewAmounts),
                'gst_amount' => $this->freightPresentation->presentAmount($p->gst_amount, $canViewAmounts),
                'additional_charges' => $this->freightPresentation->presentAmount($p->additional_charges, $canViewAmounts),
                'total_amount' => $this->freightPresentation->presentAmount($p->total_amount, $canViewAmounts),
                'paid_amount' => $this->freightPresentation->presentAmount($p->paid_amount, $canViewAmounts),
                'returned_amount' => $this->freightPresentation->presentAmount($p->returned_amount, $canViewAmounts),
                'remaining_payable' => $this->freightPresentation->presentAmount($remaining, $canViewAmounts),
                'raw_remaining_payable' => $canViewAmounts ? $remaining : null,
                'payment_status' => $p->payment_status->value,
                'payment_status_label' => $p->payment_status->label(),
                'status' => $p->status,
                'remarks' => $p->remarks,
                'attachments' => $attachmentsByPurchase[$p->id] ?? [],
                'items' => $p->items->map(function (InventoryPurchaseItem $it) use ($canViewAmounts): array {
                    return [
                        'id' => $it->id,
                        'spare_part_id' => $it->spare_part_id,
                        'part_code' => $it->sparePart->part_code,
                        'part_name' => $it->sparePart->name,
                        'uom' => $it->sparePart->unit_of_measurement,
                        'quantity' => FleetDecimal::scale((string) $it->quantity, 3),
                        'returned_quantity' => FleetDecimal::scale((string) $it->returned_quantity, 3),
                        'returnable_quantity' => $it->returnableQuantity(),
                        'unit_rate' => $this->freightPresentation->presentAmount($it->unit_rate, $canViewAmounts),
                        'gst_rate_percent' => (string) $it->gst_rate_percent,
                        'gst_amount' => $this->freightPresentation->presentAmount($it->gst_amount, $canViewAmounts),
                        'taxable_amount' => $this->freightPresentation->presentAmount($it->taxable_amount ?? '0', $canViewAmounts),
                        'hsn_code' => $it->hsn_code_snapshot ?: $it->sparePart->hsn_code,
                        'brand' => $it->brand_snapshot ?: $it->sparePart->manufacturer,
                        'classification' => $it->classification_snapshot ?: $it->sparePart->part_classification->value,
                        'serialized_specs' => $it->serialized_specs,
                        'effective_unit_cost' => $this->freightPresentation->presentAmount($it->effective_unit_cost, $canViewAmounts),
                        'line_total' => $this->freightPresentation->presentAmount($it->line_total, $canViewAmounts),
                        'warranty_months' => $it->warranty_months,
                        'warranty_expiry_date' => $it->warranty_expiry_date?->toDateString(),
                    ];
                })->values()->all(),
                'returns' => $p->returns->map(function (InventoryPurchaseReturn $ret) use ($canViewAmounts): array {
                    return [
                        'id' => $ret->id,
                        'return_number' => $ret->return_number,
                        'return_date' => $ret->return_date->toDateString(),
                        'settlement_type_label' => $ret->settlement_type->label(),
                        'total_amount' => $this->freightPresentation->presentAmount($ret->total_amount, $canViewAmounts),
                        'reason' => $ret->reason,
                    ];
                })->values()->all(),
                'links' => [
                    'show' => route('branch.fleet.purchases.show', ['purchase' => $p], absolute: false),
                    'edit' => route('branch.fleet.purchases.edit', ['purchase' => $p], absolute: false),
                    'print' => route('branch.fleet.purchases.print', ['purchase' => $p], absolute: false),
                    'pay' => route('branch.fleet.purchases.pay', ['purchase' => $p], absolute: false),
                    'return' => route('branch.fleet.purchases.return', ['purchase' => $p], absolute: false),
                    'cancel' => route('branch.fleet.purchases.cancel', ['purchase' => $p], absolute: false),
                ],
            ];
        })->values()->all();

        $exportQuery = array_filter($filters, static fn (string $v): bool => $v !== '');

        return Inertia::render('branch/fleet/inventory/purchases/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => CompanyBusinessClock::today($company),
            'permissions' => [
                'can_purchase' => $canPurchase,
                'can_view_amounts' => $canViewAmounts,
                'can_export' => $canExport,
            ],
            'filters' => $filters,
            'purchases' => [
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'from' => $page->firstItem(),
                    'to' => $page->lastItem(),
                ],
            ],
            'vendorOutstanding' => $vendorSummary,
            'stores' => $stores,
            'parts' => $parts,
            'suppliers' => $suppliers,
            'bankAccounts' => $bankAccounts,
            'gstTypes' => PurchaseGstType::options(),
            'paymentStatuses' => PurchasePaymentStatus::options(),
            'returnSettlementTypes' => PurchaseReturnSettlementType::options(),
            'assetCategories' => SparePartClassification::options(),
            'routes' => [
                'create' => route('branch.fleet.purchases.create', absolute: false),
                'store' => route('branch.fleet.purchases.store', absolute: false),
                'exportExcel' => route('branch.fleet.purchases.export', [...$exportQuery, 'format' => 'excel'], absolute: false),
                'exportPdf' => route('branch.fleet.purchases.export', [...$exportQuery, 'format' => 'pdf'], absolute: false),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);

        return Inertia::render('branch/fleet/inventory/purchases/create', $this->formPagePayload($actor, $company, $branch));
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);

        $validated = $request->validate($this->purchaseRules());

        $purchase = $this->purchases->createPurchase(
            $actor,
            $company,
            $branch,
            $validated,
            $request->file('invoice_file'),
        );

        return redirect()
            ->route('branch.fleet.purchases.show', ['purchase' => $purchase])
            ->with('success', "Purchase {$purchase->purchase_number} recorded and received into stock.");
    }

    public function show(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        return Inertia::render('branch/fleet/inventory/purchases/show', $this->detailPagePayload($actor, $company, $branch, $purchase));
    }

    public function edit(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        return Inertia::render('branch/fleet/inventory/purchases/edit', $this->detailPagePayload($actor, $company, $branch, $purchase));
    }

    public function update(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        $validated = $request->validate([
            'supplier_invoice_number' => ['nullable', 'string', 'max:80'],
            'supplier_invoice_date' => ['nullable', 'date'],
            'place_of_supply' => ['nullable', 'string', 'max:80'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'remark' => ['required', 'string', 'max:500'],
            'invoice_file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);

        $this->purchases->updatePurchase($actor, $company, $branch, $purchase, $validated, $request->file('invoice_file'));

        return redirect()
            ->route('branch.fleet.purchases.show', ['purchase' => $purchase])
            ->with('success', "Purchase {$purchase->purchase_number} updated.");
    }

    public function print(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        $payload = $this->detailPagePayload($actor, $company, $branch, $purchase);

        return Inertia::render('branch/fleet/inventory/purchases/print', [
            'company' => $payload['company'],
            'purchase' => $payload['purchase'],
            'show_url' => route('branch.fleet.purchases.show', ['purchase' => $purchase], absolute: false),
        ]);
    }

    public function pay(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_date' => ['nullable', 'date'],
            'bank_cash_account_id' => ['required', 'uuid'],
            'reference' => ['nullable', 'string', 'max:120'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        $this->purchases->recordVendorPayment($actor, $company, $branch, $purchase, $validated);

        return back()->with('success', "Vendor payment recorded against {$purchase->purchase_number}.");
    }

    public function returnItems(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        $validated = $request->validate([
            'return_date' => ['nullable', 'date'],
            'settlement_type' => ['nullable', 'string', 'in:vendor_credit,cash_refund,bank_refund'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'reason' => ['required', 'string', 'max:240'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.inventory_purchase_item_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $ret = $this->purchases->createPurchaseReturn($actor, $company, $branch, $purchase, $validated);

        return back()->with('success', "Purchase return {$ret->return_number} posted.");
    }

    public function cancel(Request $request, InventoryPurchase $purchase, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanPurchase($actor, $company, $branch);
        $this->assertPurchaseAccessible($actor, $company, $branch, $purchase);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $this->purchases->cancelPurchase($actor, $company, $branch, $purchase, (string) $validated['remark']);

        return back()->with('success', "Purchase {$purchase->purchase_number} cancelled and stock reversed.");
    }

    public function export(Request $request, Company $company, Branch $branch): StreamedResponse|HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_EXPORT, $company, $branch)) {
            abort(403, 'Missing permission to export fleet reports.');
        }

        $format = $request->string('format', 'csv')->toString();
        $filters = [
            'search' => $request->string('search')->toString(),
            'store_id' => $request->string('store_id')->toString(),
            'supplier_party_id' => $request->string('supplier_party_id')->toString(),
            'payment_status' => $request->string('payment_status')->toString(),
            'status' => $request->string('status')->toString(),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
        ];

        $all = $this->purchases->paginate($actor, $company, $branch, $filters, perPage: 5000);
        $canViewAmounts = $this->canViewAmounts($actor, $company, $branch);

        $columns = [
            ['key' => 'purchase_number', 'label' => 'Purchase #', 'numeric' => false],
            ['key' => 'receipt_date', 'label' => 'Receipt Date', 'numeric' => false],
            ['key' => 'supplier_name', 'label' => 'Supplier', 'numeric' => false],
            ['key' => 'supplier_invoice_number', 'label' => 'Supplier Inv #', 'numeric' => false],
            ['key' => 'store_name', 'label' => 'Store', 'numeric' => false],
            ['key' => 'payment_status', 'label' => 'Payment', 'numeric' => false],
            ['key' => 'status', 'label' => 'Status', 'numeric' => false],
        ];
        if ($canViewAmounts) {
            $columns[] = ['key' => 'subtotal_amount', 'label' => 'Subtotal', 'numeric' => true];
            $columns[] = ['key' => 'gst_amount', 'label' => 'GST', 'numeric' => true];
            $columns[] = ['key' => 'total_amount', 'label' => 'Total', 'numeric' => true];
            $columns[] = ['key' => 'paid_amount', 'label' => 'Paid', 'numeric' => true];
            $columns[] = ['key' => 'balance_due', 'label' => 'Balance Due', 'numeric' => true];
        }

        $rows = [];
        $grandTotal = '0.00';
        $grandDue = '0.00';

        /** @var InventoryPurchase $p */
        foreach ($all->items() as $p) {
            $due = $this->purchases->remainingPayableForPurchase($p);
            if ($p->status === 'received') {
                $grandTotal = bcadd($grandTotal, FleetDecimal::scale((string) $p->total_amount, 2), 2);
                $grandDue = bcadd($grandDue, $due, 2);
            }

            $row = [
                'purchase_number' => $p->purchase_number,
                'receipt_date' => $p->receipt_date->toDateString(),
                'supplier_name' => $p->supplier->name,
                'supplier_invoice_number' => $p->supplier_invoice_number,
                'store_name' => $p->store->name,
                'payment_status' => $p->payment_status->label(),
                'status' => ucfirst($p->status),
            ];
            if ($canViewAmounts) {
                $row['subtotal_amount'] = number_format((float) $p->subtotal_amount, 2, '.', '');
                $row['gst_amount'] = number_format((float) $p->gst_amount, 2, '.', '');
                $row['total_amount'] = number_format((float) $p->total_amount, 2, '.', '');
                $row['paid_amount'] = number_format((float) $p->paid_amount, 2, '.', '');
                $row['balance_due'] = number_format((float) $due, 2, '.', '');
            }
            $rows[] = $row;
        }

        $totals = $canViewAmounts
            ? [['label' => 'Total Purchases', 'values' => ['total_amount' => $grandTotal, 'balance_due' => $grandDue]]]
            : [];

        return $this->exporter->download([
            'title' => 'Inventory Purchase Register',
            'company' => $company->name,
            'period' => 'As of '.CompanyBusinessClock::today($company),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
        ], $format, 'fleet_purchase_register');
    }

    private function canViewAmounts(User $actor, Company $company, Branch $branch): bool
    {
        return $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_PURCHASE, $company, $branch)) {
            abort(403);
        }
    }

    private function assertCanPurchase(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_PURCHASE, $company, $branch)) {
            abort(403);
        }
    }

    private function assertPurchaseAccessible(User $actor, Company $company, Branch $branch, InventoryPurchase $purchase): void
    {
        if ($purchase->company_id !== $company->id) {
            abort(404);
        }

        $store = FleetStore::query()
            ->where('company_id', $company->id)
            ->find($purchase->store_id);
        if ($store === null) {
            abort(404);
        }

        $this->fleetAccess->assertStoreAccessible($actor, $company, $branch, $store);
    }

    /**
     * @return array<string, mixed>
     */
    private function purchaseRules(): array
    {
        return [
            'store_id' => ['required', 'uuid'],
            'supplier_party_id' => ['required', 'uuid'],
            'purchase_number' => ['nullable', 'string', 'max:64'],
            'supplier_invoice_number' => ['nullable', 'string', 'max:80'],
            'supplier_invoice_date' => ['nullable', 'date'],
            'receipt_date' => ['required', 'date'],
            'gst_type' => ['nullable', 'string', 'in:intra_state,inter_state,none'],
            'gst_inclusive' => ['nullable', 'boolean'],
            'place_of_supply' => ['nullable', 'string', 'max:80'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'additional_charges' => ['nullable', 'numeric', 'min:0'],
            'round_off_amount' => ['nullable', 'numeric'],
            'payment_status' => ['nullable', 'string', 'in:credit,partial,paid'],
            'paid_amount' => ['nullable', 'numeric', 'min:0'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'invoice_file' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.spare_part_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_rate' => ['required', 'numeric', 'min:0'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
            'items.*.gst_rate_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.warranty_months' => ['nullable', 'integer', 'min:0', 'max:240'],
            'items.*.remarks' => ['nullable', 'string', 'max:255'],
            'items.*.units' => ['nullable', 'array'],
            'items.*.units.*.serial_number' => ['nullable', 'string', 'max:80'],
            'items.*.units.*.brand' => ['nullable', 'string', 'max:80'],
            'items.*.units.*.model' => ['nullable', 'string', 'max:120'],
            'items.*.units.*.size' => ['nullable', 'string', 'max:40'],
            'items.*.units.*.tyre_type' => ['nullable', 'string', 'max:40'],
            'items.*.units.*.battery_type' => ['nullable', 'string', 'max:40'],
            'items.*.units.*.voltage' => ['nullable', 'string', 'max:20'],
            'items.*.units.*.capacity_ah' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formPagePayload(User $actor, Company $company, Branch $branch): array
    {
        $stores = $this->stores->listAccessible($actor, $company, $branch, ['active_only' => true])
            ->map(static fn ($s): array => [
                'id' => $s->id,
                'store_code' => $s->store_code,
                'name' => $s->name,
            ])
            ->values()
            ->all();

        $parts = SparePart::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('part_code')
            ->limit(400)
            ->get()
            ->map(static fn (SparePart $p): array => [
                'id' => $p->id,
                'part_code' => $p->part_code,
                'name' => $p->name,
                'unit_of_measurement' => $p->unit_of_measurement,
                'allows_fractional_qty' => (bool) $p->allows_fractional_qty && ! $p->part_classification->isSerialized(),
                'gst_rate_percent' => (string) $p->gst_rate_percent,
                'part_classification' => $p->part_classification->value,
                'part_classification_label' => $p->part_classification->label(),
                'is_serialized' => $p->part_classification->isSerialized(),
                'manufacturer' => $p->manufacturer,
                'manufacturer_part_number' => $p->manufacturer_part_number,
                'hsn_code' => $p->hsn_code,
            ])
            ->values()
            ->all();

        $suppliers = app(PartyOptionQuery::class)->forRoles(
            $company,
            $branch,
            [PartyRoleType::GeneralVendor, PartyRoleType::PumpVendor],
            200,
        );

        $bankAccounts = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->where(static function ($q) use ($branch): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->orderBy('name')
            ->get()
            ->map(static fn (BankCashAccount $a): array => [
                'id' => $a->id,
                'name' => $a->name,
                'account_kind' => $a->account_kind,
            ])
            ->values()
            ->all();

        return [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => CompanyBusinessClock::today($company),
            'stores' => $stores,
            'parts' => $parts,
            'suppliers' => $suppliers,
            'bankAccounts' => $bankAccounts,
            'gstTypes' => PurchaseGstType::options(),
            'paymentStatuses' => PurchasePaymentStatus::options(),
            'assetCategories' => SparePartClassification::options(),
            'buyerState' => app(EffectiveGstConfigurationResolver::class)->resolve($company, $branch)->supplierState,
            'routes' => [
                'index' => route('branch.fleet.purchases.index', absolute: false),
                'store' => route('branch.fleet.purchases.store', absolute: false),
                'partyOptions' => route('branch.parties.options', absolute: false),
                'partyStore' => route('branch.parties.store', absolute: false),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPagePayload(User $actor, Company $company, Branch $branch, InventoryPurchase $purchase): array
    {
        $canViewAmounts = $this->canViewAmounts($actor, $company, $branch);
        $canPurchase = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_PURCHASE, $company, $branch);
        $purchase->load(['store', 'supplier', 'items.sparePart', 'returns', 'payments', 'tyres', 'batteries']);
        $remaining = $this->purchases->remainingPayableForPurchase($purchase);

        return [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => [
                'can_purchase' => $canPurchase,
                'can_view_amounts' => $canViewAmounts,
            ],
            'purchase' => [
                'id' => $purchase->id,
                'purchase_number' => $purchase->purchase_number,
                'supplier_name' => $purchase->supplier->name,
                'supplier_gstin' => $purchase->supplier_gstin,
                'supplier_invoice_number' => $purchase->supplier_invoice_number,
                'supplier_invoice_date' => $purchase->supplier_invoice_date?->toDateString(),
                'receipt_date' => $purchase->receipt_date->toDateString(),
                'store_name' => $purchase->store->name,
                'place_of_supply' => $purchase->place_of_supply,
                'gst_type' => $purchase->gst_type->value,
                'gst_type_label' => $purchase->gst_type->label(),
                'gst_inclusive' => (bool) $purchase->gst_inclusive,
                'itc_eligible' => (bool) $purchase->itc_eligible,
                'buyer_gstin' => $purchase->buyer_gstin,
                'subtotal_amount' => $this->freightPresentation->presentAmount($purchase->subtotal_amount, $canViewAmounts),
                'discount_amount' => $this->freightPresentation->presentAmount($purchase->discount_amount, $canViewAmounts),
                'taxable_amount' => $this->freightPresentation->presentAmount($purchase->taxableAmount(), $canViewAmounts),
                'cgst_amount' => $this->freightPresentation->presentAmount($purchase->cgst_amount, $canViewAmounts),
                'sgst_amount' => $this->freightPresentation->presentAmount($purchase->sgst_amount, $canViewAmounts),
                'igst_amount' => $this->freightPresentation->presentAmount($purchase->igst_amount, $canViewAmounts),
                'gst_amount' => $this->freightPresentation->presentAmount($purchase->gst_amount, $canViewAmounts),
                'additional_charges' => $this->freightPresentation->presentAmount($purchase->additional_charges, $canViewAmounts),
                'round_off_amount' => $this->freightPresentation->presentAmount($purchase->round_off_amount ?? '0', $canViewAmounts),
                'total_amount' => $this->freightPresentation->presentAmount($purchase->total_amount, $canViewAmounts),
                'paid_amount' => $this->freightPresentation->presentAmount($purchase->paid_amount, $canViewAmounts),
                'remaining_payable' => $this->freightPresentation->presentAmount($remaining, $canViewAmounts),
                'payment_status_label' => $purchase->payment_status->label(),
                'status' => $purchase->status,
                'remarks' => $purchase->remarks,
                'items' => $purchase->items->map(function (InventoryPurchaseItem $it) use ($canViewAmounts): array {
                    return [
                        'id' => $it->id,
                        'part_code' => $it->sparePart->part_code,
                        'part_name' => $it->item_name_snapshot ?: $it->sparePart->name,
                        'brand' => $it->brand_snapshot ?: $it->sparePart->manufacturer,
                        'model' => $it->model_snapshot ?: $it->sparePart->manufacturer_part_number,
                        'hsn_code' => $it->hsn_code_snapshot ?: $it->sparePart->hsn_code,
                        'uom' => $it->unit_snapshot ?: $it->sparePart->unit_of_measurement,
                        'quantity' => FleetDecimal::scale((string) $it->quantity, 3),
                        'unit_rate' => $this->freightPresentation->presentAmount($it->unit_rate, $canViewAmounts),
                        'discount_amount' => $this->freightPresentation->presentAmount($it->discount_amount, $canViewAmounts),
                        'taxable_amount' => $this->freightPresentation->presentAmount($it->taxable_amount ?? '0', $canViewAmounts),
                        'gst_rate_percent' => (string) $it->gst_rate_percent,
                        'gst_amount' => $this->freightPresentation->presentAmount($it->gst_amount, $canViewAmounts),
                        'line_total' => $this->freightPresentation->presentAmount($it->line_total, $canViewAmounts),
                        'serialized_specs' => $it->serialized_specs,
                    ];
                })->values()->all(),
                'assets' => [
                    'tyres' => $purchase->tyres->map(static fn ($tyre): array => [
                        'id' => $tyre->id,
                        'internal_number' => $tyre->internal_number,
                        'serial_number' => $tyre->serial_number,
                        'status' => $tyre->status->value,
                        'register_url' => route('branch.fleet.tyres.index', ['search' => $tyre->serial_number], absolute: false),
                    ])->values()->all(),
                    'batteries' => $purchase->batteries->map(static fn ($battery): array => [
                        'id' => $battery->id,
                        'internal_number' => $battery->internal_number,
                        'serial_number' => $battery->serial_number,
                        'status' => $battery->status->value,
                        'register_url' => route('branch.fleet.batteries.index', ['search' => $battery->serial_number], absolute: false),
                    ])->values()->all(),
                ],
                'links' => [
                    'index' => route('branch.fleet.purchases.index', absolute: false),
                    'show' => route('branch.fleet.purchases.show', ['purchase' => $purchase], absolute: false),
                    'edit' => route('branch.fleet.purchases.edit', ['purchase' => $purchase], absolute: false),
                    'print' => route('branch.fleet.purchases.print', ['purchase' => $purchase], absolute: false),
                    'update' => route('branch.fleet.purchases.update', ['purchase' => $purchase], absolute: false),
                    'cancel' => route('branch.fleet.purchases.cancel', ['purchase' => $purchase], absolute: false),
                ],
            ],
        ];
    }
}
