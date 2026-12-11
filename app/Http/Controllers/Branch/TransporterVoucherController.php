<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\Presentation\TransporterVoucherRegisterPresenter;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Broker\Voucher\VoucherPaymentService;
use App\Domains\Broker\Voucher\VoucherPayoutExportService;
use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Audit\AuditHistoryLink;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TransporterVoucherController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly TransporterVoucherService $vouchers,
        private readonly VoucherPaymentService $voucherPayments,
        private readonly LorryHireCalculationService $hireCalculations,
        private readonly TransporterBookBalanceService $bookBalances,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly VoucherPayoutExportService $payoutExport,
        private readonly TransporterVoucherRegisterPresenter $registerRows,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_VIEW);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'lr_number' => ['nullable', 'string', 'max:60'],
            'hire_number' => ['nullable', 'string', 'max:60'],
            'truck_no' => ['nullable', 'string', 'max:40'],
            'transporter_party_id' => ['nullable', 'uuid'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::enum(VoucherStatus::class)],
            'payment_mode' => ['nullable', Rule::enum(VoucherPaymentMode::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $this->vouchers->search(
            company: $company,
            branch: $branch,
            status: $validated['status'] ?? null,
            paymentMode: $validated['payment_mode'] ?? null,
            transporterPartyId: $validated['transporter_party_id'] ?? null,
            perPage: min(100, max(1, (int) ($validated['per_page'] ?? 25))),
            search: $validated['search'] ?? null,
            lrNumber: $validated['lr_number'] ?? null,
            hireNumber: $validated['hire_number'] ?? null,
            vehicleRegistration: $validated['truck_no'] ?? null,
            startDate: $validated['start_date'] ?? null,
            endDate: $validated['end_date'] ?? null,
        );

        $activeQuery = array_filter([
            'search' => $validated['search'] ?? null,
            'lr_number' => $validated['lr_number'] ?? null,
            'hire_number' => $validated['hire_number'] ?? null,
            'truck_no' => $validated['truck_no'] ?? null,
            'transporter_party_id' => $validated['transporter_party_id'] ?? null,
            'start_date' => $validated['start_date'] ?? null,
            'end_date' => $validated['end_date'] ?? null,
            'status' => $validated['status'] ?? null,
            'payment_mode' => $validated['payment_mode'] ?? null,
            'page' => $request->integer('page') > 1 ? $request->integer('page') : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');

        return Inertia::render('broker/vouchers/index', [
            'filters' => [
                'search' => $request->string('search')->toString(),
                'lr_number' => $request->string('lr_number')->toString(),
                'hire_number' => $request->string('hire_number')->toString(),
                'truck_no' => $request->string('truck_no')->toString(),
                'transporter_party_id' => $request->string('transporter_party_id')->toString(),
                'start_date' => $request->string('start_date')->toString(),
                'end_date' => $request->string('end_date')->toString(),
                'status' => $request->string('status')->toString(),
                'payment_mode' => $request->string('payment_mode')->toString(),
            ],
            'filterOptions' => [
                'transporters' => $this->vouchers->registerTransporterOptions($company, $branch),
            ],
            'permissions' => $this->voucherPermissions($actor, $company, $branch, $maySeeFreight),
            'statusOptions' => $this->statusOptions(),
            'paymentModeOptions' => $this->paymentModeOptions(),
            'bankCashAccounts' => $this->bankCashAccountOptions($company, $branch),
            'vouchers' => [
                'data' => collect($page->items())->map(
                    fn (TransporterVoucher $row): array => $this->registerRows->row($row, $maySeeFreight, $activeQuery),
                )->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.broker.vouchers.index', absolute: false),
                'lorry_hires' => route('branch.broker.lorry-hires.index', absolute: false),
                'export_payout' => route('branch.broker.vouchers.export-payout', absolute: false),
            ],
        ]);
    }

    public function exportPayout(Request $request, Company $company, Branch $branch): StreamedResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(VoucherStatus::class)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        try {
            return $this->payoutExport->streamCsv($company, $branch, $actor, $validated);
        } catch (BrokerAuthorizationException $e) {
            abort(403, $e->getMessage());
        }
    }

    /**
     * Voucher Payment modal facts for one or more Lorry Hires of the same Payee and Truck.
     */
    public function paymentContext(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_CREATE);

        $validated = $request->validate([
            'hire_ids' => ['required', 'array', 'min:1', 'max:100'],
            'hire_ids.*' => ['required', 'uuid', 'distinct'],
        ]);

        try {
            $hires = $this->voucherPayments->payableHires($company, $branch, $validated['hire_ids']);
        } catch (BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['hire_ids' => $e->getMessage()]);
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return response()->json($this->paymentContextPayload($actor, $company, $branch, $hires, $maySeeFreight));
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_CREATE);

        $validated = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.lorry_hire_id' => ['required', 'uuid', 'distinct'],
            'lines.*.amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'payment_type' => ['required', Rule::enum(VoucherPaymentType::class)],
            'payment_mode' => ['required', Rule::enum(VoucherPaymentMode::class)],
            'voucher_date' => ['required', 'date'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'pump_vendor_party_id' => ['nullable', 'uuid', Rule::requiredIf(fn (): bool => $request->input('payment_mode') === VoucherPaymentMode::PaidToPump->value)],
            'pump_reference' => ['nullable', 'string', 'max:128'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ], [
            'lines.*.amount.required' => 'Enter the payment amount.',
            'lines.*.amount.min' => 'Payment amount must be greater than zero.',
            'pump_vendor_party_id.required' => 'Select a Pump Vendor for Paid to Pump.',
        ]);

        try {
            $created = $this->voucherPayments->record($company, $branch, $actor, $validated['lines'], [
                'payment_type' => $validated['payment_type'],
                'payment_mode' => $validated['payment_mode'],
                'voucher_date' => $validated['voucher_date'],
                'bank_cash_account_id' => $validated['bank_cash_account_id'] ?? null,
                'pump_vendor_party_id' => $validated['pump_vendor_party_id'] ?? null,
                'pump_reference' => $validated['pump_reference'] ?? null,
                'remark' => $validated['remark'] ?? null,
                'confirm_duplicate' => $request->boolean('confirm_duplicate'),
            ]);
        } catch (BrokerAuthorizationException|BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['lines' => $e->getMessage()]);
        }

        $count = count($created);
        $successMessage = $count === 1 ? 'Voucher payment recorded.' : $count.' voucher payments recorded.';

        if ($validated['payment_mode'] === VoucherPaymentMode::AdjustInAdvance->value) {
            $firstHire = LorryHire::query()
                ->whereKey($validated['lines'][0]['lorry_hire_id'])
                ->with('transporter')
                ->first();

            if ($firstHire !== null) {
                $remainingBalance = $this->bookBalances->availableBalance(
                    $company,
                    $branch,
                    (string) $firstHire->transporter_party_id,
                );
                $transporterName = $firstHire->transporter->name;
                $successMessage .= ' Remaining Book Balance ('.$transporterName.'): ₹'.$remainingBalance.'.';
            }
        }

        return back()->with('success', $successMessage);
    }

    public function show(Request $request, TransporterVoucher $voucher, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_VIEW);
        $this->assertVoucher($voucher, $company, $branch);

        $voucher = $this->vouchers->findForBranch($company, $branch, $voucher->id);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $preservedQuery = $this->preservedFilterQuery($request);
        $permissions = $this->voucherPermissions($actor, $company, $branch, $maySeeFreight);
        $canEditThis = $permissions['can_edit']
            && $voucher->status !== VoucherStatus::Paid
            && $voucher->linked_bilty_group_id === null;

        return Inertia::render('broker/vouchers/show', [
            'voucher' => $this->detailPayload($voucher, $maySeeFreight),
            'permissions' => array_merge($permissions, ['can_edit' => $canEditThis]),
            'statusOptions' => $this->statusOptions(),
            'nextStatus' => $this->nextStatus($voucher->status),
            'bankCashAccounts' => $this->bankCashAccountOptions($company, $branch),
            'urls' => [
                'index' => route('branch.broker.vouchers.index', $preservedQuery, absolute: false),
                'edit' => $canEditThis
                    ? route('branch.broker.vouchers.edit', array_merge([$voucher], $preservedQuery), absolute: false)
                    : null,
                'lorry_hire_show' => route('branch.broker.lorry-hires.show', [$voucher->lorry_hire_id], absolute: false),
                'lr_show' => $voucher->lorryHire?->lorry_receipt_id
                    ? route('branch.lorry-receipts.show', [$voucher->lorryHire->lorry_receipt_id], absolute: false)
                    : null,
                'status' => route('branch.broker.vouchers.status', [$voucher], absolute: false),
                'print' => route('branch.broker.vouchers.print', [$voucher], absolute: false),
                'audit_history' => AuditHistoryLink::ownerUrl(AuditHistoryLink::ownerQuery(
                    companyId: $company->id,
                    subjectType: 'transporter_voucher',
                    subjectId: $voucher->id,
                    recordNumber: (string) $voucher->voucher_number,
                    module: 'broker',
                )),
            ],
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'transporter_voucher',
                subjectId: $voucher->id,
                documentLabel: 'Voucher '.$voucher->voucher_number,
                eventCode: 'broker.voucher.created',
                candidateRecipients: [
                    ['role' => 'transporter', 'label' => 'Transporter', 'party' => $voucher->transporter ?? $voucher->lorryHire?->transporter],
                ],
            ),
        ]);
    }

    public function edit(Request $request, TransporterVoucher $voucher, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_EDIT);
        $this->assertVoucher($voucher, $company, $branch);

        $voucher = $this->vouchers->findForBranch($company, $branch, $voucher->id);
        if ($voucher->status === VoucherStatus::Paid || $voucher->linked_bilty_group_id !== null) {
            abort(409, 'This voucher cannot be edited.');
        }

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $preservedQuery = $this->preservedFilterQuery($request);
        $hire = $voucher->lorryHire;
        $maxEditable = $hire !== null
            ? bcadd(
                $this->vouchers->allocatableAmount($hire),
                number_format((float) $voucher->amount, 2, '.', ''),
                2,
            )
            : number_format((float) $voucher->amount, 2, '.', '');

        $canCreateParty = $this->canCreateParty($actor, $company, $branch);

        return Inertia::render('broker/vouchers/edit', [
            'voucher' => [
                'id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'status' => $voucher->status->value,
                'amount' => number_format((float) $voucher->amount, 2, '.', ''),
                'payment_type' => $voucher->payment_type->value,
                'payment_mode' => $voucher->payment_mode->value,
                'voucher_date' => $voucher->voucher_date?->toDateString() ?? $this->vouchers->defaultVoucherDate($company),
                'bank_cash_account_id' => $voucher->bank_cash_account_id ?? '',
                'pump_vendor_party_id' => $voucher->pump_vendor_party_id ?? '',
                'pump_reference' => $voucher->pump_reference ?? '',
                'remark' => $voucher->remark ?? '',
                'max_amount' => $maySeeFreight ? $maxEditable : null,
                'hire_number' => $hire?->hire_number,
                'lr_number' => $hire?->lorryReceipt?->lr_number,
                'transporter_name' => $hire?->transporter?->name,
            ],
            'paymentTypeOptions' => $this->enumOptions(VoucherPaymentType::cases()),
            'paymentModeOptions' => $this->enumOptions(VoucherPaymentMode::cases()),
            'bankCashAccounts' => BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where(function ($query) use ($branch): void {
                    $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
                })
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (BankCashAccount $account): array => ['id' => $account->id, 'name' => $account->name])
                ->values()
                ->all(),
            'pumpVendors' => app(PartyOptionQuery::class)->forRoles(
                $company,
                $branch,
                PartyRoleType::PumpVendor,
                selectedId: $voucher->pump_vendor_party_id,
            ),
            'urls' => [
                'show' => route('branch.broker.vouchers.show', array_merge([$voucher], $preservedQuery), absolute: false),
                'update' => route('branch.broker.vouchers.update', array_merge([$voucher], $preservedQuery), absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
                'parties_store' => $canCreateParty ? route('branch.parties.store', absolute: false) : null,
            ],
        ]);
    }

    public function update(Request $request, TransporterVoucher $voucher, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_EDIT);
        $this->assertVoucher($voucher, $company, $branch);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'payment_type' => ['required', Rule::enum(VoucherPaymentType::class)],
            'payment_mode' => ['required', Rule::enum(VoucherPaymentMode::class)],
            'voucher_date' => ['required', 'date'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'pump_vendor_party_id' => ['nullable', 'uuid', Rule::requiredIf(fn (): bool => $request->input('payment_mode') === VoucherPaymentMode::PaidToPump->value && ! ($voucher->pump_vendor_party_id === null && filled($voucher->pump_reference)))],
            'pump_reference' => ['nullable', 'string', 'max:128', Rule::requiredIf(fn (): bool => $request->input('payment_mode') === VoucherPaymentMode::PaidToPump->value && $voucher->pump_vendor_party_id === null && filled($voucher->pump_reference) && ! filled($request->input('pump_vendor_party_id')))],
            'remark' => ['required', 'string', 'max:2000'],
        ], [
            'pump_vendor_party_id.required' => 'Select a Pump Vendor for Paid to Pump.',
            'pump_reference.required' => 'Enter the Pump Name for Paid to Pump.',
        ]);

        try {
            $this->vouchers->updateVoucher($voucher, $actor, $validated);
        } catch (BrokerAuthorizationException|BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['amount' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.broker.vouchers.show', array_merge([$voucher], $this->preservedFilterQuery($request)))
            ->with('success', 'Voucher updated.');
    }

    /**
     * @return array<string, string>
     */
    private function preservedFilterQuery(Request $request): array
    {
        $keys = [
            'search',
            'lr_number',
            'hire_number',
            'truck_no',
            'transporter_party_id',
            'start_date',
            'end_date',
            'status',
            'payment_mode',
            'page',
        ];

        $out = [];
        foreach ($keys as $key) {
            $raw = $request->query($key);
            $val = is_scalar($raw) ? trim((string) $raw) : '';
            if ($val !== '') {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    public function print(
        Request $request,
        TransporterVoucher $voucher,
        Company $company,
        Branch $branch,
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_VOUCHER_VIEW);
        $this->assertVoucher($voucher, $company, $branch);

        $voucher = $this->vouchers->findForBranch($company, $branch, $voucher->id);
        $voucher->loadMissing([
            'lorryHire.lorryReceipt.fromStation',
            'lorryHire.lorryReceipt.toStation',
            'lorryHire.lorryReceipt.driver',
            'lorryHire.lorryReceipt.delivery',
            'lorryHire.tdsSnapshot',
            'lorryHire.vouchers',
        ]);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $lr = $voucher->lorryHire?->lorryReceipt;
        $detail = $this->detailPayload($voucher, $maySeeFreight);
        if (is_array($detail['lorry_hire'] ?? null)) {
            $detail['lorry_hire']['memo_number'] = $lr?->delivery?->memo_number;
            $detail['lorry_hire']['pod_number'] = $lr?->delivery?->pod_number;
            $detail['lorry_hire']['driver_name'] = $lr?->driver?->name;
            $detail['lorry_hire']['route'] = $lr !== null
                ? trim(($lr->fromStation->name ?? $lr->from_text ?? '').' -> '.($lr->toStation->name ?? $lr->to_text ?? ''), ' ->')
                : null;
        }

        return $this->renderPrintPage(
            'broker/vouchers/print',
            $company,
            $branch,
            PrintDocumentType::VoucherPayment,
            [
                'company' => [
                    'name' => $company->name,
                    'gstin' => $company->gstin,
                    'pan' => $company->pan,
                    'registered_address' => implode(', ', array_filter([
                        $company->registered_address,
                        $company->city,
                        $company->state,
                        $company->pin,
                    ])),
                    'mobile' => $company->mobile,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                ],
                'branch' => [
                    'name' => $branch->name,
                    'address' => $branch->address,
                    'contact_number' => $branch->contact_number,
                ],
                'voucher' => $detail,
                'urls' => [
                    'show' => route('branch.broker.vouchers.show', [$voucher], absolute: false),
                    'pdf' => route('branch.documents.pdf', ['transporter_voucher', $voucher->id], absolute: false),
                ],
                'sampleBanner' => null,
            ],
        );
    }

    public function updateStatus(Request $request, TransporterVoucher $voucher, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertVoucher($voucher, $company, $branch);

        $validated = $request->validate([
            'status' => ['required', Rule::enum(VoucherStatus::class)],
            'bank_cash_account_id' => ['nullable', 'uuid'],
            'cash_reference' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $this->vouchers->transitionStatus(
                $voucher,
                $actor,
                VoucherStatus::from($validated['status']),
                [
                    'bank_cash_account_id' => $validated['bank_cash_account_id'] ?? null,
                    'cash_reference' => $validated['cash_reference'] ?? null,
                ],
            );
        } catch (BrokerAuthorizationException|BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.broker.vouchers.show', [$voucher])
            ->with('success', 'Voucher status updated.');
    }

    private function assertVoucher(TransporterVoucher $voucher, Company $company, Branch $branch): void
    {
        if ($voucher->company_id !== $company->id || $voucher->branch_id !== $branch->id || $voucher->trashed()) {
            abort(404);
        }
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function bankCashAccountOptions(Company $company, Branch $branch): array
    {
        return array_values(BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where(function ($query) use ($branch): void {
                $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (BankCashAccount $account): array => [
                'id' => $account->id,
                'name' => $account->name,
            ])
            ->all());
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403, 'Not authorized for Broker voucher operation.');
        }
    }

    /**
     * @return array{
     *     can_view: bool,
     *     can_create: bool,
     *     can_edit: bool,
     *     can_status: bool,
     *     can_bulk: bool,
     *     can_view_freight: bool
     * }
     */
    private function voucherPermissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $canCreateParty = $this->canCreateParty($actor, $company, $branch);

        return [
            'can_view' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_VIEW, $company, $branch),
            'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_CREATE, $company, $branch),
            'can_edit' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_EDIT, $company, $branch),
            'can_status' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_STATUS, $company, $branch),
            'can_bulk' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_BULK, $company, $branch),
            'can_view_freight' => $maySeeFreight,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return array_values(collect(VoucherStatus::cases())->map(fn (VoucherStatus $status): array => [
            'value' => $status->value,
            'label' => match ($status) {
                VoucherStatus::Pending => 'Pending',
                VoucherStatus::InProgress => 'In Progress',
                VoucherStatus::Paid => 'Paid',
            },
        ])->all());
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function paymentModeOptions(): array
    {
        return $this->enumOptions(VoucherPaymentMode::cases());
    }

    /**
     * @param  list<VoucherPaymentMode>|list<VoucherPaymentType>  $cases
     * @return list<array{value: string, label: string}>
     */
    private function enumOptions(array $cases): array
    {
        return array_map(fn (VoucherPaymentMode|VoucherPaymentType $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
        ], $cases);
    }

    private function nextStatus(VoucherStatus $current): ?string
    {
        return match ($current) {
            VoucherStatus::Pending => VoucherStatus::InProgress->value,
            VoucherStatus::InProgress => VoucherStatus::Paid->value,
            VoucherStatus::Paid => null,
        };
    }

    /**
     * @param  Collection<string, LorryHire>  $hires
     * @return array<string, mixed>
     */
    private function paymentContextPayload(
        User $actor,
        Company $company,
        Branch $branch,
        Collection $hires,
        bool $maySeeFreight,
    ): array {
        $first = $hires->first();
        $transporter = $first?->transporter;
        $amount = fn (mixed $value): ?string => $this->freightPresentation->presentAmount($value, $maySeeFreight);

        $canCreateParty = $this->canCreateParty($actor, $company, $branch);

        return [
            'payee' => [
                'name' => $transporter?->name,
                'mobile' => $transporter?->contact_number,
                'short_name' => $transporter?->short_name,
                'beneficiary_id' => $transporter?->bank_beneficiary_id,
                'tds_percent' => $first?->tds_percent,
            ],
            'vehicle_registration' => $first?->vehicle?->registration_number,
            'book_balance' => $amount($this->bookBalances->availableBalance($company, $branch, (string) $first?->transporter_party_id)),
            'hires' => $hires->values()->map(function (LorryHire $hire) use ($amount): array {
                $summary = $this->hireCalculations->summarize($hire);

                return [
                    'id' => $hire->id,
                    'hire_number' => $hire->hire_number,
                    'lr_number' => $hire->lorryReceipt?->lr_number,
                    'freight_total' => $amount($summary['freight_total']),
                    'paid_amount' => $amount($hire->paid_amount ?? '0'),
                    'active_voucher_amount' => $amount($summary['active_voucher_amount']),
                    'remaining_payable' => $amount($summary['remaining_payable']),
                    'shortage_damage_amount' => $amount($hire->adjustments
                        ->filter(fn ($row): bool => in_array($row->type, [BrokerAdjustmentType::Shortage, BrokerAdjustmentType::Damage], true))
                        ->sum(fn ($row): float => (float) $row->amount)),
                ];
            })->all(),
            'previous_payments' => $hires
                ->flatMap(fn (LorryHire $hire) => $hire->vouchers->map(fn (TransporterVoucher $voucher): array => [
                    'id' => $voucher->id,
                    'voucher_number' => $voucher->voucher_number,
                    'hire_number' => $hire->hire_number,
                    'lr_number' => $hire->lorryReceipt?->lr_number,
                    'voucher_date' => $voucher->voucher_date?->format('d-m-Y'),
                    'payment_type' => $voucher->payment_type->label(),
                    'payment_type_value' => $voucher->payment_type->value,
                    'payment_mode' => $voucher->payment_mode?->label(),
                    'payment_mode_value' => $voucher->payment_mode?->value,
                    'amount' => $amount($voucher->amount),
                    'status' => $voucher->status->value,
                    'bank_cash_account_name' => $voucher->bankCashAccount?->name,
                    'pump_reference' => $voucher->pump_reference,
                    'pump_details' => $voucher->pump_reference !== null
                        ? ['pump_name' => $voucher->pump_reference]
                        : null,
                    'linked_bilty_group_id' => $voucher->linked_bilty_group_id,
                    'is_combined' => $voucher->linked_bilty_group_id !== null,
                    'urls' => [
                        'show' => route('branch.broker.vouchers.show', [$voucher], absolute: false),
                    ],
                ]))
                ->sortByDesc('voucher_date')
                ->values()
                ->all(),
            'payment_type_options' => $this->enumOptions(VoucherPaymentType::cases()),
            'payment_mode_options' => $this->vouchers->paymentModeOptions(),
            'bank_cash_accounts' => $this->bankCashAccountOptions($company, $branch),
            'pump_vendors' => app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::PumpVendor),
            'today' => $this->vouchers->defaultVoucherDate($company),
            'bank_cash_store_url' => route('branch.bank-cash.store', absolute: false),
            'parties_options_url' => route('branch.parties.options', absolute: false),
            'parties_store_url' => $canCreateParty ? route('branch.parties.store', absolute: false) : null,
            'permissions' => [
                'can_bulk' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_VOUCHER_BULK, $company, $branch),
                'can_view_freight' => $maySeeFreight,
                'can_create_bank_cash' => $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
                'can_create_party' => $canCreateParty,
            ],
        ];
    }

    private function canCreateParty(User $actor, Company $company, Branch $branch): bool
    {
        return $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create']
            && app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES);
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(TransporterVoucher $voucher, bool $maySeeFreight): array
    {
        $hire = $voucher->lorryHire;
        $summary = $hire !== null ? $this->hireCalculations->summarize($hire) : null;
        $payeeName = $voucher->transporter?->name;
        if ($payeeName === null && $hire !== null) {
            $payeeName = $hire->transporter?->name;
        }

        return [
            'id' => $voucher->id,
            'voucher_number' => $voucher->voucher_number,
            'status' => $voucher->status->value,
            'status_label' => match ($voucher->status) {
                VoucherStatus::Pending => 'Pending',
                VoucherStatus::InProgress => 'In Progress',
                VoucherStatus::Paid => 'Paid',
            },
            'payment_mode' => $voucher->payment_mode?->value,
            'payment_mode_label' => $voucher->payment_mode?->label(),
            'payment_type' => $voucher->payment_type->value,
            'payment_type_label' => $voucher->payment_type->label(),
            'amount' => $this->freightPresentation->presentAmount($voucher->amount, $maySeeFreight),
            'voucher_date' => $voucher->voucher_date?->format('d-m-Y'),
            'bank_cash_account_id' => $voucher->bank_cash_account_id,
            'bank_cash_account_name' => $voucher->bankCashAccount?->name,
            'cash_reference' => $voucher->cash_reference,
            'pump_reference' => $voucher->pump_reference,
            'remark' => $voucher->remark,
            'payee_name' => $payeeName,
            'created_at' => $voucher->created_at?->format('d-m-Y H:i'),
            'lorry_hire' => $hire !== null && $summary !== null ? [
                'id' => $hire->id,
                'hire_number' => $hire->hire_number,
                'lr_number' => $hire->lorryReceipt?->lr_number,
                'transporter_name' => $hire->transporter?->name,
                'vehicle_registration' => $hire->vehicle?->registration_number,
                'freight_total' => $this->freightPresentation->presentAmount($summary['freight_total'], $maySeeFreight),
                'tds_amount' => $this->freightPresentation->presentAmount($summary['tds_amount'], $maySeeFreight),
                'tds_percent' => $hire->tds_percent
                    ?? ($hire->tdsSnapshot !== null
                        ? number_format((float) $hire->tdsSnapshot->applicable_rate, 3, '.', '')
                        : null),
                'net_payable' => $this->freightPresentation->presentAmount($summary['net_payable'], $maySeeFreight),
                'outstanding_amount' => $this->freightPresentation->presentAmount($summary['outstanding_amount'], $maySeeFreight),
                'balance_due' => $this->freightPresentation->presentAmount($summary['balance_due'], $maySeeFreight),
                'negative_adjusted_amount' => $this->freightPresentation->presentAmount($summary['negative_adjusted_amount'], $maySeeFreight),
                'active_voucher_amount' => $this->freightPresentation->presentAmount($summary['active_voucher_amount'], $maySeeFreight),
                'remaining_payable' => $this->freightPresentation->presentAmount($summary['remaining_payable'], $maySeeFreight),
                'paid_amount' => $this->freightPresentation->presentAmount($hire->paid_amount, $maySeeFreight),
                'adjustments' => $hire->relationLoaded('adjustments')
                    ? $hire->adjustments->map(fn ($row): array => [
                        'type' => $row->type->value,
                        'amount' => $this->freightPresentation->presentAmount($row->amount, $maySeeFreight),
                        'reason' => $row->reason,
                    ])->values()->all()
                    : [],
                'voucher_history' => $hire->relationLoaded('vouchers')
                ? $hire->vouchers->map(fn (TransporterVoucher $row): array => [
                    'id' => $row->id,
                    'voucher_number' => $row->voucher_number,
                    'payment_type' => $row->payment_type->label(),
                    'amount' => $this->freightPresentation->presentAmount($row->amount, $maySeeFreight),
                    'status' => $row->status->value,
                    'is_current' => $row->id === $voucher->id,
                    'urls' => [
                        'show' => route('branch.broker.vouchers.show', [$row], absolute: false),
                    ],
                ])->values()->all()
                : [],
                'paid_voucher_amount' => $this->freightPresentation->presentAmount($summary['paid_voucher_amount'], $maySeeFreight),
                'in_progress_voucher_amount' => $this->freightPresentation->presentAmount($summary['in_progress_voucher_amount'], $maySeeFreight),
            ] : null,
        ];
    }
}
