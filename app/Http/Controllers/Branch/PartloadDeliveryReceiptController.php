<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardLine;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartloadDeliveryReceiptController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly PartloadDeliveryReceiptService $deliveryReceipts,
        private readonly PartyOptionQuery $partyOptions = new PartyOptionQuery,
        private readonly EffectiveGstConfigurationResolver $gstResolver = new EffectiveGstConfigurationResolver,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $search = $request->string('search')->toString() ?: null;
        $fromDate = $request->string('from_date')->toString() ?: null;
        $toDate = $request->string('to_date')->toString() ?: null;
        $consigneePartyId = $request->string('consignee_party_id')->toString() ?: null;

        $page = $this->deliveryReceipts->search(
            company: $company,
            branch: $branch,
            search: $search,
            fromDate: $fromDate,
            toDate: $toDate,
            consigneePartyId: $consigneePartyId,
            perPage: min(100, max(1, (int) $request->input('per_page', 15))),
        );

        return Inertia::render('partload/delivery-receipts/index', [
            'filters' => [
                'search' => $search ?? '',
                'from_date' => $fromDate ?? '',
                'to_date' => $toDate ?? '',
                'consignee_party_id' => $consigneePartyId ?? '',
            ],
            'filterOptions' => [
                'consignees' => $this->partyOptions->forRoles($company, $branch, [PartyRoleType::Consignee, PartyRoleType::Customer]),
            ],
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'deliveryReceipts' => [
                'data' => collect($page->items())->map(fn (PartloadDeliveryReceipt $dr): array => $this->listRow($dr, $maySeeFreight))->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.partload.delivery-receipts.index', absolute: false),
                'create' => route('branch.partload.delivery-receipts.create', absolute: false),
                'pending_delivery' => route('branch.partload.pending-delivery.index', absolute: false),
            ],
        ]);
    }

    public function grLookup(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_CREATE);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $key = $request->string('key')->toString();
        if ($key === '') {
            throw ValidationException::withMessages(['key' => 'GR source key is required.']);
        }

        return response()->json([
            'data' => $this->deliveryReceipts->grLookup($company, $branch, $key, $maySeeFreight),
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_CREATE);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $lrId = $request->string('lorry_receipt_id')->toString();
        $inwardLineId = $request->string('partload_inward_line_id')->toString();
        $lr = null;
        $inwardLine = null;
        if ($lrId !== '') {
            $lr = LorryReceipt::query()
                ->with([
                    'consignee:id,name',
                    'consignor:id,name',
                    'billingCustomer:id,name',
                    'fromStation:id,name',
                    'toStation:id,name',
                    'goodsRows',
                ])
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($lrId)
                ->whereNull('deleted_at')
                ->firstOrFail();

            if ($inwardLineId !== '') {
                $inwardLine = PartloadInwardLine::query()
                    ->where('company_id', $company->id)
                    ->where('lorry_receipt_id', $lr->id)
                    ->whereKey($inwardLineId)
                    ->whereNull('deleted_at')
                    ->with('inwardRegister:id,inward_number')
                    ->first();
            }
        }

        $effectiveGst = $this->gstResolver->resolve($company, $branch);
        $gstRate = (float) ($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0);
        $masterPermissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        return Inertia::render('partload/delivery-receipts/create', [
            'lorryReceipt' => $lr === null ? null : [
                'id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
                'consignee_name' => $lr->consignee?->name,
                'billing_customer_name' => $lr->billingCustomer?->name,
            ],
            'biltyContext' => $lr === null
                ? null
                : [
                    ...$this->deliveryReceipts->serializeBiltyOperationalContext($lr, $inwardLine, $maySeeFreight),
                    'billing_customer_name' => $lr->billingCustomer?->name,
                    'bilty_show_url' => route('branch.partload.bilties.show', $lr, absolute: false),
                ],
            'partload_inward_line_id' => $inwardLineId !== '' ? $inwardLineId : null,
            'gr_sources' => $this->deliveryReceipts->grSources($company, $branch, $maySeeFreight),
            'gst_rate' => $gstRate,
            'gst_exemption_limit' => (float) $effectiveGst->gstExemptionLimit,
            'paymentModeOptions' => collect(PartloadDeliveryPaymentMode::cases())->map(fn (PartloadDeliveryPaymentMode $mode): array => [
                'value' => $mode->value,
                'label' => $mode->label(),
            ])->values()->all(),
            'bankCashAccounts' => $this->bankCashAccountOptions($company, $branch),
            'dueFromParties' => $this->partyOptions->forRoles(
                $company,
                $branch,
                [PartyRoleType::Customer, PartyRoleType::Consignee],
            ),
            'permissions' => [
                'can_create_bank_cash' => $masterPermissions['can_create'],
                'can_create_party' => $masterPermissions['can_create'],
                'can_view_freight' => $maySeeFreight,
            ],
            'urls' => [
                'index' => route('branch.partload.delivery-receipts.index', absolute: false),
                'store' => route('branch.partload.delivery-receipts.store', absolute: false),
                'gr_lookup' => route('branch.partload.delivery-receipts.gr-lookup', absolute: false),
                'bank_cash_store' => route('branch.bank-cash.store', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
                'parties_store' => route('branch.parties.store', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate([
            // Nullable for external Inward GRs that have no internal LorryReceipt.
            'lorry_receipt_id' => ['nullable', 'uuid'],
            'partload_inward_line_id' => ['required', 'uuid'],
            'dr_date' => ['nullable', 'date'],
            'haste' => ['nullable', 'string', 'max:255'],
            'payment_mode' => ['required', Rule::enum(PartloadDeliveryPaymentMode::class)],
            'payment_due_from_party_id' => ['nullable', 'uuid'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'freight' => ['nullable', 'numeric', 'min:0'],
            'handling_charge' => ['nullable', 'numeric', 'min:0'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'stationery_charge' => ['nullable', 'numeric', 'min:0'],
            'demurrage' => ['nullable', 'numeric', 'min:0'],
            'cartage_charge' => ['nullable', 'numeric', 'min:0'],
            'other_charge' => ['nullable', 'numeric', 'min:0'],
            'gst_on' => ['nullable', Rule::in(['total_charge', 'delivery_charge', 'freight_only', 'other_charges'])],
            'gst_pay_by' => ['nullable', 'string', 'max:32'],
            'less_amount' => ['nullable', 'numeric', 'min:0'],
            'remark' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $dr = $this->deliveryReceipts->create($company, $branch, $actor, [
                ...$validated,
                'recompute_gst_from_config' => true,
            ]);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['partload_inward_line_id' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.delivery-receipts.show', $dr)
            ->with('success', 'Delivery Receipt '.$dr->dr_number.' posted.');
    }

    public function show(Request $request, PartloadDeliveryReceipt $partloadDeliveryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $dr = $this->findOrFail($company, $branch, $partloadDeliveryReceipt);
        $dr->loadMissing([
            'consignee',
            'dueFromParty',
            'inwardLine.inwardRegister',
            'inwardLine.consignor',
            'inwardLine.consignee',
            'inwardLine.fromStation',
            'inwardLine.toStation',
            'inwardLine.goodsType',
            'lorryReceipt.consignor',
            'lorryReceipt.consignee',
            'lorryReceipt.fromStation',
            'lorryReceipt.toStation',
            'lorryReceipt.goodsRows.goodsType',
        ]);

        return Inertia::render('partload/delivery-receipts/show', [
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'deliveryReceipt' => $this->detailPayload($company, $dr, $maySeeFreight),
            'urls' => [
                'index' => route('branch.partload.delivery-receipts.index', absolute: false),
                'edit' => route('branch.partload.delivery-receipts.edit', $dr, absolute: false),
                'destroy' => route('branch.partload.delivery-receipts.destroy', $dr, absolute: false),
                'print' => route('branch.partload.delivery-receipts.print', $dr, absolute: false),
            ],
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'partload_delivery_receipt',
                subjectId: $dr->id,
                documentLabel: 'Delivery Receipt '.$dr->dr_number,
                eventCode: 'partload.delivery.completed',
                candidateRecipients: [
                    ['role' => 'consignee', 'label' => 'Consignee', 'party' => $dr->consignee],
                    ['role' => 'customer', 'label' => 'Due From Party', 'party' => $dr->dueFromParty],
                ],
            ),
        ]);
    }

    public function edit(Request $request, PartloadDeliveryReceipt $partloadDeliveryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_EDIT);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $dr = $this->findOrFail($company, $branch, $partloadDeliveryReceipt);
        $dr->loadMissing([
            'inwardLine.inwardRegister',
            'inwardLine.consignor',
            'inwardLine.consignee',
            'inwardLine.fromStation',
            'inwardLine.toStation',
            'inwardLine.goodsType',
            'lorryReceipt.goodsRows.goodsType',
        ]);
        $effectiveGst = $this->gstResolver->resolve($company, $branch);

        return Inertia::render('partload/delivery-receipts/edit', [
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'deliveryReceipt' => $this->detailPayload($company, $dr, $maySeeFreight),
            'gst_rate' => (float) ($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0),
            'gst_exemption_limit' => (float) $effectiveGst->gstExemptionLimit,
            'paymentModeOptions' => collect(PartloadDeliveryPaymentMode::cases())->map(fn (PartloadDeliveryPaymentMode $mode): array => [
                'value' => $mode->value,
                'label' => $mode->label(),
            ])->values()->all(),
            'bankCashAccounts' => $this->bankCashAccountOptions($company, $branch),
            'dueFromParties' => $this->partyOptions->forRoles(
                $company,
                $branch,
                [PartyRoleType::Customer, PartyRoleType::Consignee],
            ),
            'urls' => [
                'index' => route('branch.partload.delivery-receipts.index', absolute: false),
                'show' => route('branch.partload.delivery-receipts.show', $dr, absolute: false),
                'update' => route('branch.partload.delivery-receipts.update', $dr, absolute: false),
            ],
        ]);
    }

    public function update(Request $request, PartloadDeliveryReceipt $partloadDeliveryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $dr = $this->findOrFail($company, $branch, $partloadDeliveryReceipt);

        $validated = $request->validate([
            'dr_date' => ['required', 'date'],
            'haste' => ['nullable', 'string', 'max:255'],
            'payment_mode' => ['required', Rule::enum(PartloadDeliveryPaymentMode::class)],
            'payment_due_from_party_id' => ['nullable', 'uuid'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'freight' => ['required', 'numeric', 'min:0'],
            'handling_charge' => ['nullable', 'numeric', 'min:0'],
            'delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'stationery_charge' => ['nullable', 'numeric', 'min:0'],
            'demurrage' => ['nullable', 'numeric', 'min:0'],
            'cartage_charge' => ['nullable', 'numeric', 'min:0'],
            'other_charge' => ['nullable', 'numeric', 'min:0'],
            'gst_on' => ['nullable', Rule::in(['total_charge', 'delivery_charge', 'freight_only', 'other_charges'])],
            'gst_pay_by' => ['nullable', 'string', 'max:32'],
            'less_amount' => ['nullable', 'numeric', 'min:0'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'edit_remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->deliveryReceipts->update($dr, $actor, [
                ...$validated,
                'recompute_gst_from_config' => true,
            ]);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException|PartloadDomainException $e) {
            throw ValidationException::withMessages(['dr' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.delivery-receipts.show', $updated)
            ->with('success', 'Delivery Receipt '.$updated->dr_number.' updated.');
    }

    public function destroy(Request $request, PartloadDeliveryReceipt $partloadDeliveryReceipt, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $dr = $this->findOrFail($company, $branch, $partloadDeliveryReceipt);

        $validated = $request->validate([
            'delete_remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->deliveryReceipts->delete($dr, $actor, $validated['delete_remark']);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException|PartloadDomainException $e) {
            throw ValidationException::withMessages(['delete_remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.delivery-receipts.index')
            ->with('success', 'Delivery Receipt '.$dr->dr_number.' deleted.');
    }

    public function print(Request $request, PartloadDeliveryReceipt $partloadDeliveryReceipt, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_DR_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $dr = $this->findOrFail($company, $branch, $partloadDeliveryReceipt);

        return $this->renderPrintPage(
            'partload/delivery-receipts/print',
            $company,
            $branch,
            PrintDocumentType::DeliveryReceipt,
            [
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'gstin' => $company->gstin,
                    'registered_address' => $company->registered_address,
                    'mobile' => $company->mobile,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                ],
                'branch' => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'address' => $branch->address,
                    'contact_number' => $branch->contact_number,
                ],
                'permissions' => [
                    'can_view_freight' => $maySeeFreight,
                ],
                'deliveryReceipt' => $this->detailPayload($company, $dr, $maySeeFreight),
                'urls' => [
                    'show' => route('branch.partload.delivery-receipts.show', $dr, absolute: false),
                    'pdf' => route('branch.documents.pdf', ['partload_delivery_receipt', $dr->id], absolute: false),
                ],
            ],
        );
    }

    private function findOrFail(Company $company, Branch $branch, PartloadDeliveryReceipt $dr): PartloadDeliveryReceipt
    {
        try {
            return $this->deliveryReceipts->findForBranch($company, $branch, $dr->id);
        } catch (PartloadDomainException) {
            abort(404);
        }
    }

    /**
     * @return list<array{id: string, name: string, account_kind: string}>
     */
    private function bankCashAccountOptions(Company $company, Branch $branch): array
    {
        return array_values(
            BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where(function ($query) use ($branch): void {
                    $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
                })
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name', 'account_kind'])
                ->map(fn (BankCashAccount $account): array => [
                    'id' => $account->id,
                    'name' => $account->name,
                    'account_kind' => strtolower((string) $account->account_kind),
                ])
                ->all(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(PartloadDeliveryReceipt $dr, bool $maySeeFreight): array
    {
        $lr = $dr->lorryReceipt;
        $inwardLine = $dr->inwardLine;
        $quantities = $this->registerQuantities($dr);

        return [
            'id' => $dr->id,
            'dr_number' => $dr->dr_number,
            'dr_date' => $dr->dr_date?->toDateString(),
            'lr_number' => $inwardLine?->displayGrNumber() ?: $lr?->lr_number,
            'consignee_name' => $dr->consignee?->name,
            'destination_name' => ($inwardLine !== null ? $inwardLine->toStation?->name : null)
                ?? ($lr !== null ? ($lr->toStation?->name ?: $lr->to_text) : null),
            'packages' => $quantities['packages'],
            'weight_kg' => $quantities['weight_kg'],
            'freight_payment_term_label' => ($inwardLine !== null ? $inwardLine->basis_of_booking : null)
                ?? ($lr !== null ? $lr->freight_payment_term?->label() : null),
            'haste' => $dr->haste,
            'payment_mode' => $dr->payment_mode->value,
            'payment_mode_label' => $dr->payment_mode->label(),
            'collection_counterparty' => $this->collectionCounterparty($dr),
            'collection_amount' => $this->freightPresentation->presentAmount($dr->final_amount, $maySeeFreight),
            'status' => $dr->status,
            'status_label' => ucfirst((string) $dr->status),
            'due_from_name' => $dr->dueFromParty?->name,
            'final_amount' => $this->freightPresentation->presentAmount($dr->final_amount, $maySeeFreight),
            'urls' => [
                'show' => route('branch.partload.delivery-receipts.show', $dr, absolute: false),
                'edit' => route('branch.partload.delivery-receipts.edit', $dr, absolute: false),
                'print' => route('branch.partload.delivery-receipts.print', $dr, absolute: false),
                'destroy' => route('branch.partload.delivery-receipts.destroy', $dr, absolute: false),
            ],
        ];
    }

    /**
     * @return array{packages: string, weight_kg: string}
     */
    private function registerQuantities(PartloadDeliveryReceipt $dr): array
    {
        $inward = $dr->inwardLine;
        if ($inward !== null) {
            return [
                'packages' => (string) $inward->packages,
                'weight_kg' => (string) $inward->weight_kg,
            ];
        }

        $lr = $dr->lorryReceipt;
        if ($lr === null) {
            return [
                'packages' => '0',
                'weight_kg' => '0.000',
            ];
        }

        $packages = 0;
        $weightKg = '0.000';
        foreach ($lr->goodsRows as $row) {
            $packages += (int) ($row->package_count ?? 0);
            $weight = trim((string) ($row->charged_weight ?? '0'));
            if ($weight !== '' && is_numeric($weight)) {
                $weightKg = bcadd($weightKg, $weight, 3);
            }
        }

        return [
            'packages' => (string) $packages,
            'weight_kg' => $weightKg,
        ];
    }

    private function collectionCounterparty(PartloadDeliveryReceipt $dr): ?string
    {
        if ($dr->payment_mode === PartloadDeliveryPaymentMode::Due) {
            return $dr->dueFromParty?->name;
        }

        return $dr->bankCashAccount?->name;
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(Company $company, PartloadDeliveryReceipt $dr, bool $maySeeFreight): array
    {
        $voucher = null;
        $link = AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('source_type', PartloadDeliveryReceipt::class)
            ->where('source_id', $dr->id)
            ->where('posting_purpose', 'partload_delivery_receipt')
            ->where('status', 'posted')
            ->first();

        if ($link?->accounting_voucher_id !== null) {
            $v = AccountingVoucher::query()->find($link->accounting_voucher_id);
            if ($v !== null) {
                $voucher = [
                    'id' => $v->id,
                    'voucher_number' => $v->voucher_number,
                    'voucher_type' => $v->voucher_type->value,
                    'voucher_date' => $v->voucher_date->toDateString(),
                    'total_debit' => $this->freightPresentation->presentAmount($v->total_debit, $maySeeFreight),
                    'show_url' => route('branch.accounting.vouchers.show', $v, absolute: false),
                ];
            }
        }

        $lr = $dr->lorryReceipt;
        $inwardLine = $dr->inwardLine;
        $firstGoodsRow = $lr?->goodsRows->first();
        $goodsName = ($inwardLine !== null ? $inwardLine->goodsType?->name : null)
            ?? ($firstGoodsRow !== null ? ($firstGoodsRow->goodsType?->name ?: $firstGoodsRow->goods_description) : null);
        $packages = $inwardLine !== null
            ? (string) $inwardLine->packages
            : (string) ($lr?->goodsRows?->sum('package_count') ?? 0);
        $weightKg = $inwardLine !== null
            ? (string) $inwardLine->weight_kg
            : null;
        $privateMarka = $inwardLine?->private_marka;
        $basisOfBooking = ($inwardLine !== null ? $inwardLine->basis_of_booking : null)
            ?? ($lr !== null ? $lr->freight_payment_term?->label() : null);
        $collectionTiming = match (true) {
            $inwardLine !== null && ! filled($inwardLine->lorry_receipt_id) => $basisOfBooking === 'To Pay'
                ? 'To Pay freight is collected on this Delivery Receipt.'
                : 'Paid freight was collected at booking.',
            $lr !== null => match ($lr->freight_payment_term) {
                PartloadFreightPaymentTerm::Paid => 'Paid freight was collected at booking.',
                PartloadFreightPaymentTerm::ToBeBilled => 'To Be Billed freight is collected on the customer invoice.',
                PartloadFreightPaymentTerm::Foc => 'FOC freight is not collected.',
                default => 'To Pay freight is collected on this Delivery Receipt.',
            },
            default => null,
        };
        $grNumber = $inwardLine?->displayGrNumber() ?: $lr?->lr_number;
        $grPayload = $grNumber === null ? null : [
            'id' => $lr?->id,
            'lr_number' => $grNumber,
            'lr_date' => self::optionalDateString($inwardLine?->gr_date) ?? ($lr !== null ? $lr->lr_date?->toDateString() : null),
            'consignor_name' => ($inwardLine !== null ? $inwardLine->consignor?->name : null) ?? ($lr !== null ? $lr->consignor?->name : null),
            'consignee_name' => ($inwardLine !== null ? $inwardLine->consignee?->name : null) ?? ($lr !== null ? $lr->consignee?->name : null),
            'from_station_name' => ($inwardLine !== null ? $inwardLine->fromStation?->name : null) ?? ($lr !== null ? $lr->fromStation?->name : null),
            'to_station_name' => ($inwardLine !== null ? $inwardLine->toStation?->name : null) ?? ($lr !== null ? $lr->toStation?->name : null),
            'goods_name' => $goodsName,
            'packages' => (int) round((float) $packages),
            'weight_kg' => $weightKg,
            'show_url' => $lr !== null
                ? route('branch.partload.bilties.show', $lr, absolute: false)
                : null,
        ];

        return [
            'id' => $dr->id,
            'dr_number' => $dr->dr_number,
            'dr_date' => $dr->dr_date?->toDateString(),
            'lorry_receipt_id' => $dr->lorry_receipt_id,
            'partload_inward_line_id' => $dr->partload_inward_line_id,
            'consignee_party_id' => $dr->consignee_party_id,
            'consignee_name' => $dr->consignee?->name,
            'haste' => $dr->haste,
            'payment_mode' => $dr->payment_mode->value,
            'payment_mode_label' => $dr->payment_mode->label(),
            'payment_due_from_party_id' => $dr->payment_due_from_party_id,
            'due_from_name' => $dr->dueFromParty?->name,
            'bank_cash_account_id' => $dr->bank_cash_account_id,
            'freight' => $this->freightPresentation->presentAmount($dr->freight, $maySeeFreight),
            'handling_charge' => $this->freightPresentation->presentAmount($dr->handling_charge, $maySeeFreight),
            'delivery_charge' => $this->freightPresentation->presentAmount($dr->delivery_charge, $maySeeFreight),
            'stationery_charge' => $this->freightPresentation->presentAmount($dr->stationery_charge, $maySeeFreight),
            'demurrage' => $this->freightPresentation->presentAmount($dr->demurrage, $maySeeFreight),
            'cartage_charge' => $this->freightPresentation->presentAmount($dr->cartage_charge, $maySeeFreight),
            'other_charge' => $this->freightPresentation->presentAmount($dr->other_charge, $maySeeFreight),
            'gst_on' => $dr->gst_on,
            'gst_rate' => (string) $dr->gst_rate,
            'gst_amount' => $this->freightPresentation->presentAmount($dr->gst_amount, $maySeeFreight),
            'gst_pay_by' => $dr->gst_pay_by,
            'less_amount' => $this->freightPresentation->presentAmount($dr->less_amount, $maySeeFreight),
            'final_amount' => $this->freightPresentation->presentAmount($dr->final_amount, $maySeeFreight),
            'status' => $dr->status,
            'status_label' => ucfirst((string) $dr->status),
            'consignee_address' => $dr->consignee?->address,
            'consignee_city' => $dr->consignee?->city,
            'private_marka' => $privateMarka ?? $dr->haste,
            'basis_of_booking' => $basisOfBooking,
            'gr_date' => self::optionalDateString($inwardLine?->gr_date) ?? ($lr !== null ? $lr->lr_date?->toDateString() : null),
            'received_date' => $inwardLine?->inwardRegister?->inward_date?->toDateString(),
            'collection_timing' => $collectionTiming,
            'bank_account_name' => $dr->bankCashAccount?->name,
            'remark' => $dr->remark,
            'edit_remark' => $dr->edit_remark,
            'freight_payment_term_label' => $basisOfBooking ?? $lr?->freight_payment_term?->label(),
            'inward' => $inwardLine === null ? null : [
                'inward_number' => $inwardLine->inwardRegister?->inward_number,
                'packages' => (string) $inwardLine->packages,
                'weight_kg' => (string) $inwardLine->weight_kg,
            ],
            'lr' => $grPayload,
            'accounting_voucher' => $voucher,
        ];
    }

    /**
     * @return array{can_view: bool, can_create: bool, can_edit: bool, can_delete: bool, can_view_freight: bool}
     */
    private function permissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $isOwner = (int) $actor->id === (int) $company->owner_user_id;

        return [
            'can_view' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_VIEW, $company, $branch),
            'can_create' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_CREATE, $company, $branch),
            'can_edit' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_EDIT, $company, $branch),
            'can_delete' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_DR_DELETE, $company, $branch),
            'can_view_freight' => $maySeeFreight,
        ];
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403);
        }
    }

    private static function optionalDateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }
}
