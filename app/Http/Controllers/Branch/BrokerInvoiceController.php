<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Exceptions\BrokerAuthorizationException;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\Exceptions\BrokerDomainException;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\CustomerInvoiceTaxFooting;
use App\Domains\CustomerInvoice\Enums\CustomerInvoiceSource;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentEntryKind;
use App\Domains\CustomerInvoice\UnifiedCustomerInvoiceReadFacade;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\InvoicePrintTerms;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Tax\CustomerInvoiceGstPrintPolicy;
use App\Domains\Tax\CustomerTaxInvoicePresentation;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceCharge;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\Party;
use App\Models\User;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class BrokerInvoiceController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly BrokerInvoiceService $invoices,
        private readonly FreightAmountPresentation $freightPresentation,
        private readonly CustomerTaxInvoicePresentation $taxInvoicePresentation,
        private readonly CustomerInvoiceTaxFooting $taxFooting = new CustomerInvoiceTaxFooting,
        private readonly CustomerInvoiceGstPrintPolicy $gstPrintPolicy = new CustomerInvoiceGstPrintPolicy,
        private readonly InvoicePrintTerms $invoicePrintTerms = new InvoicePrintTerms,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_VIEW);

        return redirect()->route('branch.invoices.index', array_merge(
            $request->query(),
            ['source' => 'broker'],
        ));
    }

    /**
     * Broker Bilties are invoiced on the unified FTL invoice screen together with OwnFleet Bilties.
     */
    public function create(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_CREATE);

        return redirect()->route('branch.ftl-invoices.create', array_filter([
            'customer_id' => $request->string('billing_customer_party_id')->toString() ?: null,
        ]));
    }

    public function createCustom(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_CREATE);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $customers = Party::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereHas('roles', fn ($q) => $q->where('role', 'customer')->whereNull('deactivated_at'))
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name'])
            ->map(fn (Party $party): array => ['id' => $party->id, 'name' => $party->name])
            ->values()
            ->all();

        return Inertia::render('broker/invoices/custom-create', [
            'billingCustomers' => $customers,
            'creditDays' => BrokerInvoice::DEFAULT_CREDIT_DAYS,
            'typeOptions' => [
                ['value' => 'rate_difference', 'label' => 'Rate Difference'],
                ['value' => 'shortage_damage', 'label' => 'Shortage / Damage'],
            ],
            'permissions' => $this->invoicePermissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'index' => route('branch.invoices.index', ['source' => 'broker'], absolute: false),
                'store' => route('branch.broker.custom-invoices.store', absolute: false),
                'lr_lookup' => route('branch.broker.custom-invoices.lr-by-number', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
        ]);
    }

    public function lrByNumber(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_CREATE);

        $validated = $request->validate([
            'lr_number' => ['required', 'string', 'max:64'],
        ]);

        $lr = $this->invoices->lookupByLrNumber($company, $branch, (string) $validated['lr_number']);
        if ($lr === null) {
            return response()->json([
                'success' => false,
                'message' => 'Lorry Receipt not found in this branch.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'lr' => [
                'id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'lr_date' => $lr->lr_date?->toDateString(),
                'from_text' => $lr->from_text,
                'to_text' => $lr->to_text,
            ],
            'customer' => [
                'id' => $lr->billingCustomer->id,
                'name' => $lr->billingCustomer->name,
            ],
        ]);
    }

    public function storeCustom(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_CREATE);

        $validated = $request->validate([
            'custom_invoice_type' => ['required', 'string', 'in:rate_difference,shortage_damage'],
            'lr_number' => ['required', 'string', 'max:64'],
            'billing_customer_party_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999.99'],
            'manual_invoice_number' => ['nullable', 'string', 'max:64'],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'portal_rate' => ['nullable', 'numeric', 'min:0'],
            'diff' => ['nullable', 'numeric'],
            'damage_qty' => ['nullable', 'numeric', 'min:0'],
            'damage_rate' => ['nullable', 'numeric', 'min:0'],
            'shortage_qty' => ['nullable', 'numeric', 'min:0'],
            'remark' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $invoice = $this->invoices->createCustomInvoice($company, $branch, $actor, $validated);
        } catch (BrokerAuthorizationException|ValidationException $e) {
            throw $e;
        } catch (BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['custom_invoice_type' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.invoices.index', ['source' => 'broker'])
            ->with('success', 'Custom invoice '.$invoice->invoice_number.' created.');
    }

    public function show(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): Response|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'view');

        $brokerInvoice->load([
            'lines.lorryReceipt.vehicle',
            'lines.lorryReceipt.fromStation',
            'lines.lorryReceipt.toStation',
            'lines.lorryReceipt.goodsRows',
            'lines.lorryHire',
            'payments',
            'billingCustomer',
            'branch',
        ]);

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $payload = $this->detailPayload($brokerInvoice, $maySeeFreight);
        $permissions = $this->invoicePermissions($actor, $company, $branch, $maySeeFreight, $brokerInvoice);

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json($payload);
        }

        return Inertia::render('broker/invoices/show', [
            'invoice' => $payload,
            'permissions' => $permissions,
            'bankCashAccounts' => BankCashAccount::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'account_kind'])
                ->map(fn (BankCashAccount $row): array => [
                    'id' => $row->id,
                    'label' => $row->name.' ('.$row->account_kind.')',
                ])
                ->values()
                ->all(),
            'urls' => [
                'index' => route('branch.invoices.index', absolute: false),
                'edit' => $brokerInvoice->custom_invoice_type === null
                    ? route('branch.ftl-invoices.edit', [$brokerInvoice], absolute: false)
                    : route('branch.broker.invoices.edit', [$brokerInvoice], absolute: false),
                'destroy' => $permissions['can_delete']
                    ? route('branch.broker.invoices.destroy', [$brokerInvoice], absolute: false)
                    : null,
                'cancel' => route('branch.broker.invoices.cancel', [$brokerInvoice], absolute: false),
                'payment' => route('branch.broker.invoices.payments.store', [$brokerInvoice], absolute: false),
                'print' => route('branch.broker.invoices.print', [$brokerInvoice], absolute: false),
            ],
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'broker_invoice',
                subjectId: $brokerInvoice->id,
                documentLabel: 'Invoice '.$brokerInvoice->invoice_number,
                eventCode: 'broker.invoice.issued',
                candidateRecipients: [
                    ['role' => 'customer', 'label' => 'Billing Customer', 'party' => $brokerInvoice->billingCustomer],
                ],
            ),
        ]);
    }

    public function archivedShow(Request $request, string $brokerInvoice, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::BROKER_INVOICE_VIEW);

        if (! Str::isUuid($brokerInvoice)) {
            abort(404);
        }

        $invoice = BrokerInvoice::onlyTrashed()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereKey($brokerInvoice)
            ->with([
                'lines' => fn ($q) => $q->withTrashed()->with([
                    'lorryReceipt' => fn ($lr) => $lr->withTrashed(),
                    'lorryHire' => fn ($lh) => $lh->withTrashed(),
                ]),
                'payments' => fn ($q) => $q->withTrashed(),
                'billingCustomer' => fn ($q) => $q->withTrashed(),
                'branch',
            ])
            ->firstOrFail();

        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $timezone = CompanyBusinessClock::timezone($company);
        $auditMeta = app(ArchivedAuditLookup::class)->forDeletedSubjects($company->id, [
            BrokerInvoice::class => [$invoice->id],
        ]);
        $audit = $auditMeta[BrokerInvoice::class.':'.$invoice->id] ?? null;

        return Inertia::render('broker/invoices/show', [
            'invoice' => $this->detailPayload($invoice, $maySeeFreight),
            'permissions' => [
                'can_view' => true,
                'can_create' => false,
                'can_edit' => false,
                'can_delete' => false,
                'can_cancel' => false,
                'can_record_payment' => false,
                'can_reverse_payment' => false,
                'can_print' => false,
                'can_view_freight' => $maySeeFreight,
            ],
            'bankCashAccounts' => [],
            'urls' => [
                'index' => route('branch.invoices.archived', absolute: false),
                'edit' => null,
                'destroy' => null,
                'cancel' => null,
                'payment' => null,
                'print' => null,
            ],
            'communication' => null,
            'is_archived' => true,
            'archived_info' => [
                'deleted_at' => $invoice->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
                'deleted_by_name' => $audit['deleted_by_name'] ?? null,
                'remark' => $audit['remark'] ?? null,
            ],
        ]);
    }

    public function edit(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'edit');

        if ($brokerInvoice->custom_invoice_type === null) {
            return redirect()->route('branch.ftl-invoices.edit', [$brokerInvoice]);
        }

        $brokerInvoice->load(['billingCustomer', 'payments']);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        return Inertia::render('broker/invoices/edit', [
            'invoice' => $this->detailPayload($brokerInvoice, $maySeeFreight),
            'permissions' => $this->invoicePermissions($actor, $company, $branch, $maySeeFreight, $brokerInvoice),
            'urls' => [
                'show' => route('branch.broker.invoices.show', [$brokerInvoice], absolute: false),
                'index' => route('branch.broker.invoices.index', absolute: false),
                'update' => route('branch.broker.invoices.update', [$brokerInvoice], absolute: false),
                'destroy' => route('branch.broker.invoices.destroy', [$brokerInvoice], absolute: false),
            ],
        ]);
    }

    public function update(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'edit');

        $validated = $request->validate([
            'manual_invoice_number' => ['nullable', 'string', 'max:64'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date'],
            'lorry_receipt_ids' => ['sometimes', 'array', 'min:1'],
            'lorry_receipt_ids.*' => ['uuid'],
            'memo_numbers' => ['sometimes', 'array', 'min:1'],
            'memo_numbers.*' => ['string', 'max:64'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->invoices->updateInvoice($brokerInvoice, $actor, $validated);
        } catch (BrokerAuthorizationException|ValidationException $e) {
            throw $e;
        } catch (BrokerConflictException|BrokerDomainException $e) {
            return redirect()
                ->back()
                ->with('error', $e->getMessage())
                ->withErrors(['invoice' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.broker.invoices.show', [$brokerInvoice])
            ->with('success', 'Invoice updated successfully.');
    }

    public function destroy(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'delete');

        $validated = $request->validate([
            'delete_remark' => ['required', 'string', 'max:500'],
        ]);

        if (! app(UnifiedCustomerInvoiceReadFacade::class)->isLatestAcrossModules(
            $company,
            $branch,
            (string) $brokerInvoice->id,
        )) {
            $message = 'Only the latest unpaid invoice across all modules can be deleted.';

            return redirect()
                ->back()
                ->with('error', $message)
                ->withErrors(['delete_remark' => $message]);
        }

        try {
            $this->invoices->softDelete($brokerInvoice, $actor, $validated['delete_remark']);
        } catch (BrokerAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (ValidationException $e) {
            throw $e;
        } catch (BrokerConflictException|BrokerDomainException $e) {
            return redirect()
                ->back()
                ->with('error', $e->getMessage())
                ->withErrors(['delete_remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.invoices.index', ['source' => 'broker'])
            ->with('success', 'Invoice deleted.');
    }

    public function print(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'print');

        $brokerInvoice->load([
            'lines.lorryReceipt.vehicle',
            'lines.lorryReceipt.fromStation',
            'lines.lorryReceipt.toStation',
            'lines.lorryReceipt.goodsRows.goodsType',
            'payments',
            'billingCustomer',
            'branch',
        ]);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $snapshot = is_array($brokerInvoice->gst_rate_snapshot) ? $brokerInvoice->gst_rate_snapshot : [];
        $hideGstDetails = $this->gstPrintPolicy->hidesGstDetails($snapshot);
        $snapshotGstin = $this->gstPrintPolicy->snapshotSupplierGstin($snapshot);
        $snapshotName = data_get($brokerInvoice->gst_rate_snapshot, 'supplier_name');
        $snapshotPan = data_get($brokerInvoice->gst_rate_snapshot, 'supplier_pan');
        $snapshotAddress = data_get($brokerInvoice->gst_rate_snapshot, 'supplier_address');
        $printInvoice = $this->detailPayload($brokerInvoice, $maySeeFreight, $hideGstDetails);
        $printInvoice['show_gst_details'] = ! $hideGstDetails;
        $printInvoice['invoice_terms'] = $this->invoicePrintTerms->textForInvoice($brokerInvoice);
        $printContact = $this->invoicePrintTerms->contactForInvoice($brokerInvoice);
        $printInvoice['invoice_print_phone'] = $printContact['phone'];
        $printInvoice['invoice_print_email'] = $printContact['email'];
        $headerContact = $this->invoicePrintTerms->headerContactForInvoice($brokerInvoice, $company, $branch);
        $printInvoice['header_phone'] = $headerContact['phone'];
        $printInvoice['header_email'] = $headerContact['email'];
        $company->loadMissing(['branches']);
        $defaultBank = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', 'bank')
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first(['id', 'name', 'account_holder_name', 'bank_name', 'account_number', 'ifsc']);

        return $this->renderPrintPage(
            'broker/invoices/print',
            $company,
            $branch,
            PrintDocumentType::CustomerInvoice,
            [
                'invoice' => $printInvoice,
                'company' => [
                    'name' => filled($snapshotName) ? (string) $snapshotName : $company->name,
                    // Prefer issued snapshot details so later Company/Branch updates never rewrite prints.
                    'gstin' => $hideGstDetails ? null : $snapshotGstin,
                    'pan' => filled($snapshotPan) ? (string) $snapshotPan : $company->pan,
                    'registered_address' => filled($snapshotAddress) ? (string) $snapshotAddress : $company->registered_address,
                    'city' => $company->city,
                    'state' => $company->state,
                    'pin' => $company->pin,
                    'mobile' => $company->mobile,
                    'email' => $company->email,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                    'bank_details' => $defaultBank !== null ? [
                        'account_name' => $defaultBank->account_holder_name ?: $defaultBank->name,
                        'bank_name' => $defaultBank->bank_name,
                        'account_number' => $defaultBank->account_number,
                        'ifsc' => $defaultBank->ifsc,
                    ] : null,
                ],
                'branch' => [
                    'name' => $branch->name,
                    'address' => $branch->address,
                    'contact_number' => $branch->contact_number,
                    'gstin' => $hideGstDetails ? null : $branch->gstin,
                ],
                'urls' => [
                    'show' => route('branch.broker.invoices.show', [$brokerInvoice], absolute: false),
                    'index' => route('branch.invoices.index', ['source' => 'broker'], absolute: false),
                    'pdf' => route('branch.documents.pdf', ['broker_invoice', $brokerInvoice->id], absolute: false),
                ],
                'sampleBanner' => $this->taxInvoicePresentation->printBanner(
                    $company,
                    $branch,
                    isPreview: false,
                    documentStatus: $brokerInvoice->status->value,
                    gstRateSnapshot: is_array($brokerInvoice->gst_rate_snapshot) ? $brokerInvoice->gst_rate_snapshot : null,
                ),
            ],
        );
    }

    public function cancel(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'cancel');

        $validated = $request->validate([
            'cancellation_remark' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->invoices->cancel($brokerInvoice, $actor, $validated['cancellation_remark']);
        } catch (BrokerAuthorizationException|ValidationException $e) {
            throw $e;
        } catch (BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['cancellation_remark' => $e->getMessage()]);
        }

        return redirect()->route('branch.broker.invoices.show', [$brokerInvoice]);
    }

    public function storePayment(Request $request, BrokerInvoice $brokerInvoice, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'pay');

        $validated = $request->validate([
            'amount_received' => ['required', 'numeric', 'min:0'],
            'tds_amount' => ['nullable', 'numeric', 'min:0'],
            'deduction_amount' => ['nullable', 'numeric', 'min:0'],
            // Zero deduction must not require a reason (required_with treats "0" as present).
            'deduction_reason' => [
                'nullable',
                'string',
                'max:255',
                Rule::requiredIf(fn (): bool => (float) $request->input('deduction_amount', 0) > 0),
            ],
            'payment_mode' => ['nullable', 'string', 'max:32'],
            'payment_date' => ['nullable', 'date'],
            'reference' => ['nullable', 'string', 'max:128'],
            'remark' => ['nullable', 'string', 'max:500'],
            'bank_cash_account_id' => ['nullable', 'uuid'],
        ]);

        $wantsJson = $request->wantsJson() && ! $request->header('X-Inertia');

        try {
            $payment = $this->invoices->recordPayment($brokerInvoice, $actor, $validated);
        } catch (BrokerAuthorizationException|ValidationException $e) {
            throw $e;
        } catch (BrokerConflictException|BrokerDomainException $e) {
            if ($wantsJson) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            throw ValidationException::withMessages(['amount_received' => $e->getMessage()]);
        }

        if ($wantsJson) {
            $fresh = $brokerInvoice->fresh(['payments']) ?? $brokerInvoice;

            return response()->json([
                'success' => true,
                'payment' => $payment->toArray(),
                'paid_amount' => $fresh->settledTotal(),
                'remaining_amount' => DecimalMoney::normalize($fresh->balance_due, 2),
                'payment_status' => $fresh->payment_status->value,
            ]);
        }

        return redirect()->route('branch.broker.invoices.show', [$brokerInvoice]);
    }

    public function reversePayment(
        Request $request,
        BrokerInvoice $brokerInvoice,
        BrokerInvoicePayment $payment,
        Company $company,
        Branch $branch,
    ): RedirectResponse|JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'pay');

        if ($payment->broker_invoice_id !== $brokerInvoice->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reversal_remark' => ['required', 'string', 'max:500'],
        ]);

        try {
            $this->invoices->reversePayment($brokerInvoice, $payment, $actor, $validated['reversal_remark']);
        } catch (BrokerAuthorizationException|ValidationException $e) {
            throw $e;
        } catch (BrokerConflictException|BrokerDomainException $e) {
            throw ValidationException::withMessages(['reversal_remark' => $e->getMessage()]);
        }

        return redirect()->route('branch.broker.invoices.show', [$brokerInvoice]);
    }

    public function printPaymentReceipt(
        Request $request,
        BrokerInvoice $brokerInvoice,
        BrokerInvoicePayment $payment,
        Company $company,
        Branch $branch,
    ): Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertInvoiceTenant($brokerInvoice, $company, $branch);
        $this->assertSourceWorkflowPermission($actor, $company, $branch, $brokerInvoice, 'print');

        if ($payment->broker_invoice_id !== $brokerInvoice->id) {
            abort(404);
        }

        $brokerInvoice->load(['billingCustomer', 'lines.lorryReceipt']);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $isOwnFleet = $brokerInvoice->lines->contains(
            fn ($line): bool => $line->lorryReceipt?->workflow_context?->value === 'own_fleet',
        );

        return $this->renderPrintPage(
            'broker/invoices/payment-receipt-print',
            $company,
            $branch,
            PrintDocumentType::PaymentReceipt,
            [
                'invoice' => [
                    'id' => $brokerInvoice->id,
                    'invoice_number' => $brokerInvoice->invoice_number,
                    'invoice_date' => $brokerInvoice->invoice_date?->format('d-m-Y'),
                    'billing_customer_name' => $brokerInvoice->billingCustomer?->name,
                    'invoice_total' => $this->freightPresentation->presentAmount($brokerInvoice->invoice_total, $maySeeFreight),
                    'balance_due' => $this->freightPresentation->presentAmount($brokerInvoice->balance_due, $maySeeFreight),
                    'payment_status' => $brokerInvoice->payment_status->value,
                    'source_label' => $isOwnFleet ? 'Own Fleet' : 'Broker',
                ],
                'payment' => [
                    'id' => $payment->id,
                    'receipt_number' => $payment->receipt_number,
                    'payment_date' => $payment->payment_date?->format('d-m-Y'),
                    'payment_mode' => $payment->payment_mode ?? '—',
                    'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                    'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                    'deduction_amount' => $this->freightPresentation->presentAmount($payment->deduction_amount, $maySeeFreight),
                    'deduction_reason' => $payment->deduction_reason,
                    'settled_amount' => $this->freightPresentation->presentAmount(
                        bcadd(
                            number_format((float) $payment->amount_received, 2, '.', ''),
                            bcadd(number_format((float) $payment->tds_amount, 2, '.', ''), number_format((float) $payment->deduction_amount, 2, '.', ''), 2),
                            2,
                        ),
                        $maySeeFreight,
                    ),
                    'reference_number' => $payment->reference_number,
                    'remark' => $payment->remark,
                ],
                'company' => [
                    'name' => $company->name,
                    'gstin' => $company->gstin,
                    'registered_address' => $company->registered_address,
                    'mobile' => $company->mobile,
                    'branch_name' => $branch->name,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                ],
                'urls' => [
                    'invoice' => route('branch.broker.invoices.show', [$brokerInvoice], absolute: false),
                    'payments' => route('branch.payments.index', absolute: false),
                    'pdf' => route('branch.documents.pdf', ['broker_invoice_payment', $payment->id], absolute: false),
                ],
            ],
            preserveFallbackPage: true,
        );
    }

    /**
     * @return array{rows: list<array<string, mixed>>, reconciles: bool, grand_total: string|null}
     */
    private function presentTaxFooting(BrokerInvoice $invoice, bool $maySeeFreight, bool $hideGstDetails = false): array
    {
        $footing = $this->taxFooting->build($invoice, $invoice->charges, $hideGstDetails);
        $footing['grand_total'] = $this->freightPresentation->presentAmount($footing['grand_total'], $maySeeFreight);
        $footing['rows'] = array_map(function (array $row) use ($maySeeFreight): array {
            $row['amount'] = $this->freightPresentation->presentAmount($row['amount'], $maySeeFreight);

            return $row;
        }, $footing['rows']);

        return $footing;
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(BrokerInvoice $invoice, bool $maySeeFreight, bool $hideGstDetails = false): array
    {
        $invoice->loadMissing('charges');
        $cgstAmount = DecimalMoney::normalize(data_get($invoice->gst_rate_snapshot, 'cgst_amount') ?? '0.00', 2);
        $sgstAmount = DecimalMoney::normalize(data_get($invoice->gst_rate_snapshot, 'sgst_amount') ?? '0.00', 2);
        $igstAmount = DecimalMoney::normalize(data_get($invoice->gst_rate_snapshot, 'igst_amount') ?? '0.00', 2);

        $taxableDecimal = DecimalMoney::normalize($invoice->taxable_total, 2);
        $cgstRate = data_get($invoice->gst_rate_snapshot, 'cgst_rate');
        $sgstRate = data_get($invoice->gst_rate_snapshot, 'sgst_rate');
        $igstRate = data_get($invoice->gst_rate_snapshot, 'igst_rate');

        if (bccomp($taxableDecimal, '0.00', 2) === 1) {
            if ($cgstRate === null && bccomp($cgstAmount, '0.00', 2) === 1) {
                $cgstRate = DecimalMoney::roundHalfUp(bcdiv(bcmul($cgstAmount, '100', 6), $taxableDecimal, 6), 4);
            }
            if ($sgstRate === null && bccomp($sgstAmount, '0.00', 2) === 1) {
                $sgstRate = DecimalMoney::roundHalfUp(bcdiv(bcmul($sgstAmount, '100', 6), $taxableDecimal, 6), 4);
            }
            if ($igstRate === null && bccomp($igstAmount, '0.00', 2) === 1) {
                $igstRate = DecimalMoney::roundHalfUp(bcdiv(bcmul($igstAmount, '100', 6), $taxableDecimal, 6), 4);
            }
        }

        $deductionTotal = DecimalMoney::sum(
            $invoice->payments->whereNull('deleted_at')->pluck('deduction_amount'),
            2,
        );

        $activeLines = $invoice->lines->whereNull('deleted_at');
        $partloadInvoiceOnly = $activeLines->isNotEmpty() && $activeLines->every(
            static fn ($line): bool => $line->lorryReceipt?->workflow_context === LrWorkflowContext::Partload,
        );

        return [
            'id' => $invoice->id,
            'partload_invoice_only' => $partloadInvoiceOnly,
            'invoice_number' => $invoice->invoice_number,
            'manual_invoice_number' => $invoice->manual_invoice_number,
            'status' => $invoice->status->value,
            'payment_status' => $invoice->payment_status->value,
            'custom_invoice_type' => $invoice->custom_invoice_type,
            'custom_invoice_details' => $invoice->custom_invoice_details,
            'remark' => $invoice->remark,
            'invoice_date' => $invoice->invoice_date?->format('d-m-Y'),
            'invoice_date_iso' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->format('d-m-Y'),
            'due_date_iso' => $invoice->due_date?->toDateString(),
            'effective_due_date' => $invoice->effectiveDueDate()?->format('d-m-Y'),
            'effective_due_date_iso' => $invoice->effectiveDueDate()?->toDateString(),
            'billing_customer_party_id' => $invoice->billing_customer_party_id,
            'billing_customer_name' => $invoice->billingCustomer?->name,
            'branch_name' => $invoice->branch?->name,
            'billing_customer' => $invoice->billingCustomer ? [
                'name' => $invoice->billingCustomer->name,
                'gstin' => $invoice->billingCustomer->gstin,
                'pan' => $invoice->billingCustomer->pan,
                'address' => $invoice->billingCustomer->address,
                'city' => $invoice->billingCustomer->city,
                'state' => $invoice->billingCustomer->state,
                'contact_number' => $invoice->billingCustomer->contact_number,
            ] : null,
            'taxable_total' => $this->freightPresentation->presentAmount($invoice->taxable_total, $maySeeFreight),
            'additional_charges_total' => $this->freightPresentation->presentAmount($invoice->additional_charges_total ?? '0.00', $maySeeFreight),
            'invoice_deductions_total' => $this->freightPresentation->presentAmount($invoice->invoice_deductions_total ?? '0.00', $maySeeFreight),
            'invoice_charges' => $invoice->charges
                ->filter(fn (BrokerInvoiceCharge $charge): bool => $charge->entry_kind !== InvoiceAdjustmentEntryKind::Deduction)
                ->map(fn (BrokerInvoiceCharge $charge): array => [
                    'id' => $charge->id,
                    'charge_type' => $charge->charge_type->value,
                    'description' => $charge->description,
                    'amount' => $this->freightPresentation->presentAmount($charge->amount, $maySeeFreight),
                    'tax_treatment' => $charge->tax_treatment->value,
                ])
                ->values()
                ->all(),
            'invoice_deductions' => $invoice->charges
                ->filter(fn (BrokerInvoiceCharge $deduction): bool => $deduction->entry_kind === InvoiceAdjustmentEntryKind::Deduction)
                ->map(fn (BrokerInvoiceCharge $deduction): array => [
                    'id' => $deduction->id,
                    'description' => $deduction->description,
                    'amount' => $this->freightPresentation->presentAmount($deduction->amount, $maySeeFreight),
                    'tax_treatment' => $deduction->tax_treatment->value,
                ])
                ->values()
                ->all(),
            'tax_footing' => $this->presentTaxFooting($invoice, $maySeeFreight, $hideGstDetails),
            'gst_amount' => $this->freightPresentation->presentAmount($invoice->gst_amount, $maySeeFreight),
            'cgst_amount' => $this->freightPresentation->presentAmount($cgstAmount, $maySeeFreight),
            'sgst_amount' => $this->freightPresentation->presentAmount($sgstAmount, $maySeeFreight),
            'igst_amount' => $this->freightPresentation->presentAmount($igstAmount, $maySeeFreight),
            'cgst_rate' => $cgstRate,
            'sgst_rate' => $sgstRate,
            'igst_rate' => $igstRate,
            'supply_type' => data_get($invoice->gst_rate_snapshot, 'supply_type'),
            'tax_liability' => data_get($invoice->gst_rate_snapshot, 'tax_liability'),
            'invoice_total' => $this->freightPresentation->presentAmount($invoice->invoice_total, $maySeeFreight),
            'tds_basis_freight' => $this->freightPresentation->presentAmount($invoice->tds_basis_freight ?? $invoice->taxable_total, $maySeeFreight),
            'amount_received' => $this->freightPresentation->presentAmount($invoice->amount_received, $maySeeFreight),
            'customer_tds_amount' => $this->freightPresentation->presentAmount($invoice->customer_tds_amount, $maySeeFreight),
            'deduction_total' => $this->freightPresentation->presentAmount($deductionTotal, $maySeeFreight),
            'settled_total' => $this->freightPresentation->presentAmount($invoice->settledTotal(), $maySeeFreight),
            'balance_due' => $this->freightPresentation->presentAmount($invoice->balance_due, $maySeeFreight),
            'cancellation_remark' => $invoice->cancellation_remark,
            'lines' => $invoice->lines->map(function ($line) use ($maySeeFreight): array {
                $lr = $line->lorryReceipt;
                $firstGoods = $lr?->goodsRows->first();
                $chargedKg = $lr?->goodsRows->sum(fn ($row): float => (float) ($row->charged_weight ?? 0));
                $packagesTotal = $lr?->goodsRows->sum(fn ($row): int => (int) ($row->package_count ?? 0));

                return [
                    'id' => $line->id,
                    'lorry_receipt_id' => $line->lorry_receipt_id,
                    'lr_number' => $lr?->lr_number ?: $line->description,
                    'lr_date' => $lr?->lr_date?->format('d-m-Y'),
                    'vehicle_registration' => $lr?->vehicle?->registration_number,
                    'from_station_name' => $lr?->fromStation?->name ?: $lr?->from_text,
                    'to_station_name' => $lr?->toStation?->name ?: $lr?->to_text,
                    'destination' => $lr?->toStation?->name ?: $lr?->to_text,
                    'goods_label' => filled($firstGoods?->goods_description)
                        ? (string) $firstGoods->goods_description
                        : (string) (($firstGoods !== null ? $firstGoods->goodsType?->name : null) ?? ($line->description ?: 'Freight')),
                    'client_invoice_number' => $lr?->client_invoice_number,
                    'lc_number' => $line->lc_number,
                    'lc_date' => $line->lc_date?->format('d-m-Y'),
                    'client_reference_number' => $line->client_reference_number,
                    'packages' => $packagesTotal > 0 ? $packagesTotal : null,
                    'weight_kg' => $chargedKg > 0 ? number_format($chargedKg, 3, '.', '') : null,
                    'weight_mt' => $chargedKg > 0 ? number_format($chargedKg / 1000, 2, '.', '') : null,
                    'rate' => $firstGoods !== null
                        ? $this->freightPresentation->presentAmount($firstGoods->freight_rate, $maySeeFreight)
                        : null,
                    'memo_number' => $line->memo_number,
                    'pod_number' => $line->pod_number,
                    'freight_amount' => $this->freightPresentation->presentAmount($line->freight_amount, $maySeeFreight),
                    'charges_amount' => $this->freightPresentation->presentAmount($line->charges_amount, $maySeeFreight),
                    'shortage_damage_amount' => $this->freightPresentation->presentAmount($line->shortage_damage_amount, $maySeeFreight),
                    'line_total' => $this->freightPresentation->presentAmount($line->line_total, $maySeeFreight),
                ];
            })->values()->all(),
            'payments' => $invoice->payments->map(fn (BrokerInvoicePayment $payment): array => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'payment_date' => $payment->payment_date?->format('d-m-Y'),
                'payment_mode' => $payment->payment_mode,
                'amount_received' => $this->freightPresentation->presentAmount($payment->amount_received, $maySeeFreight),
                'tds_amount' => $this->freightPresentation->presentAmount($payment->tds_amount, $maySeeFreight),
                'deduction_amount' => $this->freightPresentation->presentAmount($payment->deduction_amount, $maySeeFreight),
                'deduction_reason' => $payment->deduction_reason,
                'reference_number' => $payment->reference_number,
                'remark' => $payment->remark,
                'print_url' => route('branch.broker.invoices.payments.print', [$invoice->id, $payment->id], absolute: false),
                'reverse_url' => route('branch.broker.invoices.payments.reverse', [$invoice->id, $payment->id], absolute: false),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function invoicePermissions(
        User $actor,
        Company $company,
        Branch $branch,
        bool $maySeeFreight,
        ?BrokerInvoice $invoice = null,
    ): array {
        $unpaidActive = $invoice !== null
            && $invoice->status !== BrokerInvoiceStatus::Cancelled
            && $invoice->payment_status === BrokerInvoicePaymentStatus::Unpaid
            && ! $invoice->payments()->whereNull('deleted_at')->exists();

        $deletableTarget = $unpaidActive
            ? app(UnifiedCustomerInvoiceReadFacade::class)->latestDeletableInvoiceTarget($actor, $company, $branch)
            : null;
        $canDeleteLatest = $invoice !== null
            && $deletableTarget !== null
            && $deletableTarget['source'] === CustomerInvoiceSource::Broker->value
            && $deletableTarget['id'] === (string) $invoice->id;

        return [
            'can_view' => $invoice !== null
                ? $this->allowsSourceWorkflow($actor, $company, $branch, $invoice, 'view')
                : $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch),
            'can_create' => $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_CREATE, $company, $branch),
            'can_edit' => $unpaidActive && $this->allowsSourceWorkflow($actor, $company, $branch, $invoice, 'edit'),
            'can_delete' => $canDeleteLatest,
            'can_cancel' => $unpaidActive && $this->allowsSourceWorkflow($actor, $company, $branch, $invoice, 'cancel'),
            'can_record_payment' => $invoice !== null
                && $invoice->status !== BrokerInvoiceStatus::Cancelled
                && $this->allowsSourceWorkflow($actor, $company, $branch, $invoice, 'pay'),
            'can_reverse_payment' => $invoice !== null
                && $invoice->status !== BrokerInvoiceStatus::Cancelled
                && $this->allowsSourceWorkflow($actor, $company, $branch, $invoice, 'pay'),
            'can_print' => $invoice !== null
                ? $this->allowsSourceWorkflow($actor, $company, $branch, $invoice, 'print')
                : $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_PRINT, $company, $branch),
            'can_view_freight' => $maySeeFreight,
        ];
    }

    /**
     * @param  'edit'|'pay'|'cancel'|'delete'|'print'|'view'  $operation
     */
    private function allowsSourceWorkflow(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        string $operation,
    ): bool {
        try {
            $this->invoices->assertAuthorizedForInvoice($actor, $company, $branch, $invoice, $operation);

            return true;
        } catch (BrokerAuthorizationException|BrokerDomainException) {
            return false;
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403, 'Not authorized for Broker invoice operation.');
        }
    }

    /**
     * @param  'edit'|'pay'|'cancel'|'delete'|'print'|'view'  $operation
     */
    private function assertSourceWorkflowPermission(
        User $actor,
        Company $company,
        Branch $branch,
        BrokerInvoice $invoice,
        string $operation,
    ): void {
        try {
            $this->invoices->assertAuthorizedForInvoice($actor, $company, $branch, $invoice, $operation);
        } catch (BrokerAuthorizationException|BrokerDomainException $e) {
            abort(403, $e->getMessage());
        }
    }

    private function assertInvoiceTenant(BrokerInvoice $invoice, Company $company, Branch $branch): void
    {
        if ($invoice->company_id !== $company->id || $invoice->branch_id !== $branch->id) {
            abort(404);
        }
    }
}
