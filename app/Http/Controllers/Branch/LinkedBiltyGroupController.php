<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\LinkedBilty\LinkedBiltyCombinedPaymentService;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Exceptions\LorryReceiptAuthorizationException;
use App\Domains\Consignment\Exceptions\LorryReceiptDomainException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\PresentsBiltyForm;
use App\Http\Controllers\Branch\Concerns\PresentsLinkedBiltyGroup;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupPayment;
use App\Models\User;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LinkedBiltyGroupController extends Controller
{
    use AuthorizesBranchPanel;
    use PresentsBiltyForm;
    use PresentsLinkedBiltyGroup;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly LinkedBiltyGroupService $groups,
        private readonly LinkedBiltyCombinedPaymentService $combinedPayments,
        private readonly TransporterBookBalanceService $bookBalances,
        private readonly TransporterVoucherService $vouchers,
        private readonly FreightAmountPresentation $freightPresentation,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_VIEW);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $permissions = $this->groupPermissions($actor, $company, $branch, $maySeeFreight);

        $page = $this->groups->search(
            company: $company,
            branch: $branch,
            status: $request->string('status')->toString() ?: null,
        );

        return Inertia::render('broker/linked-bilties/index', [
            'filters' => ['status' => $request->string('status')->toString()],
            'permissions' => $permissions,
            'groups' => [
                'data' => collect($page->items())->map(fn (LinkedBiltyGroup $row): array => $this->listPayload($row, $maySeeFreight))->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.broker.linked-bilties.index', absolute: false),
                'create' => $permissions['can_create'] ? route('branch.broker.linked-bilties.create', absolute: false) : null,
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCreatePermission($actor, $company, $branch);

        return Inertia::render('broker/linked-bilties/create', [
            ...$this->formPageProps($actor, $company, $branch),
            'mode' => 'create',
            'group' => null,
            'values' => null,
            'editBlockReason' => null,
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'submit' => route('branch.broker.linked-bilties.store', absolute: false),
                'cancel' => route('branch.lorry-receipts.index', absolute: false),
                ...$this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCreatePermission($actor, $company, $branch);

        $validated = $request->validate([
            ...$this->sharedRules(),
            'vehicle_id' => ['required', 'uuid'],
            'creation_idempotency_key' => ['nullable', 'string', 'max:128'],
            'lrs.*.lr_number' => ['nullable', 'string', 'max:64'],
            ...$this->memberRules(),
        ], $this->validationMessages());

        $group = $this->runGroupMutation(fn (): LinkedBiltyGroup => $this->groups->createWithBilties($actor, $company, $branch, $validated));

        return redirect()
            ->route('branch.broker.linked-bilties.show', [$group])
            ->with('success', 'Linked Bilty '.$group->group_number.' created with '.$group->members->count().' Bilties.');
    }

    public function edit(Request $request, LinkedBiltyGroup $linkedBiltyGroup, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        $this->assertEditPermission($actor, $company, $branch);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $group = $this->groups->findForBranch($company, $branch, $linkedBiltyGroup->id);
        $rows = $this->linkedMemberRows($group);

        return Inertia::render('broker/linked-bilties/edit', [
            ...$this->formPageProps($actor, $company, $branch),
            'mode' => 'edit',
            'group' => [
                'id' => $group->id,
                'group_number' => $group->group_number,
                'vehicle_registration' => $group->vehicle?->registration_number,
                'payee_locked_reason' => collect($rows)->contains(fn (array $row): bool => $row['hire'] !== null)
                    ? 'Pay To and Payee are locked because Lorry Hires exist for these Bilties.'
                    : null,
            ],
            'values' => $this->linkedFormValues($group, $maySeeFreight, $this->freightPresentation),
            'editBlockReason' => $this->groups->editBlockReason($group),
            'urls' => [
                'index' => route('branch.lorry-receipts.index', absolute: false),
                'submit' => route('branch.broker.linked-bilties.update', [$group], absolute: false),
                'cancel' => route('branch.broker.linked-bilties.show', [$group], absolute: false),
                ...$this->biltyMasterUrls($actor, $company, $branch, $this->access, $this->authorizer),
            ],
        ]);
    }

    public function update(Request $request, LinkedBiltyGroup $linkedBiltyGroup, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        $this->assertEditPermission($actor, $company, $branch);

        $validated = $request->validate([
            ...$this->sharedRules(),
            'edit_remark' => ['required', 'string', 'min:3', 'max:500'],
            'lrs.*.lorry_receipt_id' => ['required', 'uuid', 'distinct'],
            ...$this->memberRules(),
        ], [
            ...$this->validationMessages(),
            'edit_remark.required' => 'Enter the reason for editing these Linked Bilties.',
        ]);

        $group = $this->runGroupMutation(fn (): LinkedBiltyGroup => $this->groups->updateWithBilties($linkedBiltyGroup, $actor, $validated));

        return redirect()
            ->route('branch.broker.linked-bilties.show', [$group])
            ->with('success', 'Linked Bilty '.$group->group_number.' updated.');
    }

    public function show(Request $request, LinkedBiltyGroup $linkedBiltyGroup, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_VIEW);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $permissions = $this->groupPermissions($actor, $company, $branch, $maySeeFreight);
        $group = $this->groups->findForBranch($company, $branch, $linkedBiltyGroup->id);
        $rows = $this->linkedMemberRows($group);
        $editBlockReason = $this->groups->editBlockReason($group);
        $missingHire = collect($rows)->contains(fn (array $row): bool => $row['hire'] === null && $row['receipt']->status->value !== 'cancelled');

        return Inertia::render('broker/linked-bilties/show', [
            'group' => [
                'id' => $group->id,
                'group_number' => $group->group_number,
                'group_date' => $group->group_date?->format('d-m-Y'),
                'status' => $group->status,
                'vehicle_registration' => $group->vehicle?->registration_number,
                'vehicle_owner_name' => $group->vehicle?->ownerParty?->name,
                'driver_name' => $group->driver_name,
                'reference' => $group->reference,
                'remarks' => $group->remarks,
                'payee' => $this->payeePayload($group->payee),
                'edit_block_reason' => $editBlockReason,
                'payment_block_reason' => $missingHire
                    ? 'Create the Lorry Hire for every Linked Bilty before Combined Payment.'
                    : null,
                ...$this->linkedMemberPayloads($rows, $maySeeFreight, $this->freightPresentation),
            ],
            'payments' => $this->combinedPaymentPayloads($group, $maySeeFreight, $this->freightPresentation, $permissions['can_change_status']),
            'bankCashAccounts' => BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $branch->id))
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (BankCashAccount $account): array => [
                    'id' => $account->id,
                    'name' => $account->name,
                ])
                ->values()
                ->all(),
            'permissions' => $permissions,
            'urls' => [
                'index' => route('branch.broker.linked-bilties.index', absolute: false),
                'lorry_receipts' => route('branch.lorry-receipts.index', absolute: false),
                'lorry_hires' => route('branch.broker.lorry-hires.index', absolute: false),
                'edit' => $permissions['can_edit'] && $editBlockReason === null
                    ? route('branch.broker.linked-bilties.edit', [$group], absolute: false)
                    : null,
                'pay_context' => route('branch.broker.linked-bilties.pay.context', [$group], absolute: false),
                'pay_preview' => route('branch.broker.linked-bilties.pay.preview', [$group], absolute: false),
                'pay' => route('branch.broker.linked-bilties.pay.store', [$group], absolute: false),
            ],
        ]);
    }

    public function payContext(Request $request, LinkedBiltyGroup $linkedBiltyGroup, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        $this->assertPayPermission($actor, $company, $branch);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $amount = fn (mixed $value): ?string => $this->freightPresentation->presentAmount($value, $maySeeFreight);
        $group = $this->groups->findForBranch($company, $branch, $linkedBiltyGroup->id);

        try {
            $members = $this->combinedPayments->payableMembers($group);
        } catch (BrokerDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        $firstHire = $members[0]['hire'];
        $firstHire->loadMissing(['transporter', 'vehicle']);
        $groupPayable = array_reduce($members, fn (string $carry, array $row): string => bcadd($carry, $row['balance'], 2), '0.00');

        $canCreateParty = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create']
            && app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES);

        return response()->json([
            'group' => [
                'id' => $group->id,
                'group_number' => $group->group_number,
                'vehicle_registration' => $group->vehicle?->registration_number,
            ],
            'payee' => [
                ...$this->payeePayload($firstHire->transporter),
                'tds_percent' => $firstHire->tds_percent,
            ],
            'book_balance' => $amount($this->bookBalances->availableBalance($company, $branch, (string) $firstHire->transporter_party_id)),
            'group_payable' => $amount($groupPayable),
            'members' => array_map(fn (array $row): array => [
                'lorry_hire_id' => $row['hire']->id,
                'hire_number' => $row['hire']->hire_number,
                'lr_number' => $row['receipt']->lr_number,
                'balance' => $amount($row['balance']),
            ], $members),
            'previous_payments' => $this->combinedPaymentPayloads($group, $maySeeFreight, $this->freightPresentation, false),
            'payment_type_options' => $this->enumOptions(VoucherPaymentType::cases()),
            'payment_mode_options' => $this->vouchers->paymentModeOptions(),
            'bank_cash_accounts' => BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $branch->id))
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (BankCashAccount $account): array => ['id' => $account->id, 'name' => $account->name])
                ->values()
                ->all(),
            'pump_vendors' => app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::PumpVendor),
            'today' => $this->vouchers->defaultVoucherDate($company),
            'bank_cash_store_url' => route('branch.bank-cash.store', absolute: false),
            'parties_options_url' => route('branch.parties.options', absolute: false),
            'parties_store_url' => $canCreateParty ? route('branch.parties.store', absolute: false) : null,
            'permissions' => [
                'can_view_freight' => $maySeeFreight,
                'can_create_bank_cash' => $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
                'can_create_party' => $canCreateParty,
            ],
        ]);
    }

    public function payPreview(Request $request, LinkedBiltyGroup $linkedBiltyGroup, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        $this->assertPayPermission($actor, $company, $branch);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $amount = fn (mixed $value): ?string => $this->freightPresentation->presentAmount($value, $maySeeFreight);
        $group = $this->groups->findForBranch($company, $branch, $linkedBiltyGroup->id);

        try {
            $preview = $this->combinedPayments->preview($group, $validated['amount']);
        } catch (BrokerDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        $canCreateParty = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create']
            && app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES);

        return response()->json([
            'payment_amount' => $amount($preview['payment_amount']),
            'offset_amount' => $amount($preview['offset_amount']),
            'group_payable' => $amount($preview['group_payable']),
            'lines' => array_map(fn (array $line): array => [
                'lorry_hire_id' => $line['lorry_hire_id'],
                'lr_number' => $line['lr_number'],
                'hire_number' => $line['hire_number'],
                'balance' => $amount($line['balance']),
                'allocation' => $amount($line['allocation']),
                'cash' => $amount($line['cash']),
                'offset' => $amount($line['offset']),
            ], $preview['lines']),
        ]);
    }

    public function payStore(Request $request, LinkedBiltyGroup $linkedBiltyGroup, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        $this->assertPayPermission($actor, $company, $branch);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'payment_type' => ['required', Rule::enum(VoucherPaymentType::class)],
            'payment_mode' => ['required', Rule::enum(VoucherPaymentMode::class)],
            'voucher_date' => ['required', 'date'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'pump_vendor_party_id' => ['nullable', 'uuid', Rule::requiredIf(fn (): bool => $request->input('payment_mode') === VoucherPaymentMode::PaidToPump->value)],
            'pump_reference' => ['nullable', 'string', 'max:128'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ], [
            'amount.required' => 'Enter the Combined Payment amount.',
            'pump_vendor_party_id.required' => 'Select a Pump Vendor for Paid to Pump.',
        ]);

        $group = $this->groups->findForBranch($company, $branch, $linkedBiltyGroup->id);

        try {
            $payment = $this->combinedPayments->pay($group, $actor, [
                'amount' => $validated['amount'],
                'payment_type' => (string) $validated['payment_type'],
                'payment_mode' => (string) $validated['payment_mode'],
                'voucher_date' => $validated['voucher_date'] ?? null,
                'bank_cash_account_id' => $validated['bank_cash_account_id'] ?? null,
                'pump_vendor_party_id' => $validated['pump_vendor_party_id'] ?? null,
                'pump_reference' => $validated['pump_reference'] ?? null,
                'remark' => $validated['remark'] ?? null,
                'idempotency_key' => (string) $validated['idempotency_key'],
                'confirm_duplicate' => $request->boolean('confirm_duplicate'),
            ]);
        } catch (BrokerAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (BrokerDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        $voucherCount = $payment->vouchers->count();

        return redirect()
            ->route('branch.broker.linked-bilties.show', [$group])
            ->with('success', 'Combined Payment of '.DisplayNumberFormatter::amount($payment->amount).' recorded across '
                .$voucherCount.' Lorry Hire '.($voucherCount === 1 ? 'voucher.' : 'vouchers.'));
    }

    public function paymentStatus(
        Request $request,
        LinkedBiltyGroup $linkedBiltyGroup,
        LinkedBiltyGroupPayment $linkedBiltyGroupPayment,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertGroupTenant($linkedBiltyGroup, $company, $branch);
        if ($linkedBiltyGroupPayment->linked_bilty_group_id !== $linkedBiltyGroup->id) {
            abort(404);
        }
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_STATUS);

        $validated = $request->validate([
            'status' => ['required', Rule::in([VoucherStatus::InProgress->value, VoucherStatus::Paid->value])],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'cash_reference' => ['nullable', 'string', 'max:128'],
        ]);
        $target = VoucherStatus::from($validated['status']);

        try {
            $this->combinedPayments->transitionStatus(
                $linkedBiltyGroupPayment,
                $actor,
                $target,
                [
                    'bank_cash_account_id' => $validated['bank_cash_account_id'] ?? null,
                    'cash_reference' => $validated['cash_reference'] ?? null,
                ],
            );
        } catch (BrokerAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (BrokerDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return back()->with('success', 'Combined Payment marked '.$target->label().'.');
    }

    /**
     * @template TGroup
     *
     * @param  callable(): TGroup  $mutation
     * @return TGroup
     */
    private function runGroupMutation(callable $mutation): mixed
    {
        try {
            return $mutation();
        } catch (BrokerAuthorizationException|LorryReceiptAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (BrokerDomainException|LorryReceiptDomainException $e) {
            throw ValidationException::withMessages(['lrs' => $e->getMessage()]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formPageProps(User $actor, Company $company, Branch $branch): array
    {
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $canCreateMasters = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'];

        return [
            'formOptions' => $this->biltyFormOptions($company, $branch, [VehicleOwnership::Market], $canCreateMasters),
            'permissions' => [
                ...$this->groupPermissions($actor, $company, $branch, $maySeeFreight),
                'can_quick_create_catalogues' => $canCreateMasters,
            ],
            'limits' => [
                'min_members' => LinkedBiltyGroupService::MIN_MEMBERS,
                'max_members' => LinkedBiltyGroupService::MAX_MEMBERS,
            ],
            'today' => $this->vouchers->defaultVoucherDate($company),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function sharedRules(): array
    {
        return [
            'lr_date' => ['required', 'date'],
            'intended_payee_type' => ['nullable', Rule::in(['owner', 'agency'])],
            'intended_payee_party_id' => ['nullable', 'uuid'],
            'reference_by_party_id' => ['nullable', 'uuid'],
            'reference_by' => ['nullable', 'string', 'max:255'],
            'driver_name' => ['nullable', 'string', 'max:191'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'lrs' => ['required', 'array', 'min:'.LinkedBiltyGroupService::MIN_MEMBERS, 'max:'.LinkedBiltyGroupService::MAX_MEMBERS],
        ];
    }

    /**
     * Same goods-row rules as the single Bilty form.
     *
     * @return array<string, list<mixed>>
     */
    private function memberRules(): array
    {
        return [
            'lrs.*.billing_customer_party_id' => ['required', 'uuid'],
            'lrs.*.consignor_party_id' => ['required', 'uuid'],
            'lrs.*.consignee_party_id' => ['required', 'uuid'],
            'lrs.*.from_station_id' => ['nullable', 'uuid'],
            'lrs.*.to_station_id' => ['nullable', 'uuid'],
            'lrs.*.from_text' => ['nullable', 'string', 'max:255'],
            'lrs.*.to_text' => ['nullable', 'string', 'max:255'],
            'lrs.*.external_gr_number' => ['nullable', 'string', 'max:100'],
            'lrs.*.client_invoice_number' => ['nullable', 'string', 'max:100'],
            'lrs.*.client_reference_number' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9\/\-]*$/'],
            'lrs.*.lc_number' => ['nullable', 'string', 'max:100'],
            'lrs.*.lc_date' => ['nullable', 'date'],
            'lrs.*.seal_number' => ['nullable', 'string', 'max:100'],
            'lrs.*.goods' => ['required', 'array', 'min:1'],
            'lrs.*.goods.*.id' => ['nullable', 'uuid'],
            'lrs.*.goods.*.goods_type_id' => ['required', 'uuid'],
            'lrs.*.gst_payable_by_selection' => ['nullable', 'string', 'max:32'],
            'lrs.*.gst_payable_by_party_id' => ['nullable', 'uuid'],
            'lrs.*.goods.*.package_type_id' => ['nullable', 'uuid'],
            'lrs.*.goods.*.goods_description' => ['nullable', 'string', 'max:255'],
            'lrs.*.goods.*.package_count' => ['nullable', 'required_if:lrs.*.goods.*.freight_rate_type,'.FreightRateType::PerPackageUnit->value, 'integer', 'min:1'],
            'lrs.*.goods.*.actual_weight' => ['required', 'numeric', 'gt:0'],
            'lrs.*.goods.*.charged_weight' => ['required', 'numeric', 'gt:0'],
            'lrs.*.goods.*.freight_rate_type' => ['required', Rule::enum(FreightRateType::class)],
            'lrs.*.goods.*.rate_semantics' => ['nullable', 'string', Rule::in(['weight_kg', 'weight_mt'])],
            'lrs.*.goods.*.freight_rate' => ['required', 'numeric', 'gt:0'],
            'lrs.*.goods.*.goods_value' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validationMessages(): array
    {
        return [
            'lr_date.required' => 'Select the Bilty Date.',
            'vehicle_id.required' => 'Select the Market Vehicle.',
            'lrs.min' => 'Add at least two Linked Bilties.',
            'lrs.*.billing_customer_party_id.required' => 'Select the Customer.',
            'lrs.*.consignor_party_id.required' => 'Select the Consignor.',
            'lrs.*.consignee_party_id.required' => 'Select the Consignee.',
            'lrs.*.goods.required' => 'Add at least one goods row.',
            'lrs.*.goods.*.package_count.required_if' => 'Enter the No. of Units — it is required when the Rate Type is Per Unit.',
            'lrs.*.goods.*.package_count.integer' => 'No. of Units must be a whole number.',
            'lrs.*.goods.*.package_count.min' => 'No. of Units must be at least 1.',
            'lrs.*.client_reference_number.regex' => 'Client Reference Number may contain letters, numbers, hyphens, and slashes only.',
            'lrs.*.goods.*.actual_weight.required' => 'Enter the Actual Weight.',
            'lrs.*.goods.*.charged_weight.required' => 'Enter the Charged Weight.',
            'lrs.*.goods.*.freight_rate.required' => 'Enter the Rate.',
            'lrs.*.goods.*.freight_rate.gt' => 'Rate must be greater than zero.',
        ];
    }

    private function assertGroupTenant(LinkedBiltyGroup $group, Company $company, Branch $branch): void
    {
        if ($group->company_id !== $company->id || $group->branch_id !== $branch->id || $group->trashed()) {
            abort(404);
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403, 'Not authorized for Linked Bilty operation.');
        }
    }

    private function assertCreatePermission(User $actor, Company $company, Branch $branch): void
    {
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_CREATE);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_CREATE);
    }

    private function assertEditPermission(User $actor, Company $company, Branch $branch): void
    {
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_CREATE);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::LR_EDIT);
    }

    private function assertPayPermission(User $actor, Company $company, Branch $branch): void
    {
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_LINKED_BILTY_PAY);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_CREATE);
    }

    /**
     * @return array<string, bool>
     */
    private function groupPermissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $allows = fn (string $code): bool => $this->authorizer->allowsCustomer($actor, $code, $company, $branch);

        return [
            'can_view' => $allows(PermissionCodes::BROKER_LINKED_BILTY_VIEW),
            'can_create' => $allows(PermissionCodes::BROKER_LINKED_BILTY_CREATE) && $allows(PermissionCodes::LR_CREATE),
            'can_edit' => $allows(PermissionCodes::BROKER_LINKED_BILTY_CREATE) && $allows(PermissionCodes::LR_EDIT),
            'can_pay' => $allows(PermissionCodes::BROKER_LINKED_BILTY_PAY) && $allows(PermissionCodes::BROKER_VOUCHER_CREATE),
            'can_change_status' => $allows(PermissionCodes::BROKER_VOUCHER_STATUS),
            'can_view_freight' => $maySeeFreight,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listPayload(LinkedBiltyGroup $group, bool $maySeeFreight): array
    {
        return [
            'id' => $group->id,
            'group_number' => $group->group_number,
            'group_date' => $group->group_date?->format('d-m-Y'),
            'status' => $group->status,
            'vehicle_registration' => $group->vehicle?->registration_number,
            'payee_name' => $group->payee?->name,
            'member_count' => $group->members_count ?? $group->members->count(),
            'lr_numbers' => $group->members->map(fn ($member): ?string => $member->lorryReceipt?->lr_number)->filter()->values()->all(),
            'total_amount' => $this->freightPresentation->presentAmount($group->total_amount, $maySeeFreight),
            'urls' => [
                'show' => route('branch.broker.linked-bilties.show', [$group], absolute: false),
            ],
        ];
    }

    /**
     * @param  list<VoucherPaymentMode|VoucherPaymentType>  $cases
     * @return list<array{value: string, label: string}>
     */
    private function enumOptions(array $cases): array
    {
        return array_map(fn (VoucherPaymentMode|VoucherPaymentType $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
        ], $cases);
    }
}
