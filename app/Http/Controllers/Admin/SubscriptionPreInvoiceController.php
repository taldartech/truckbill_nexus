<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\SubscriptionPreInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionPreInvoicePaymentService;
use App\Domains\Subscription\Billing\SubscriptionPreInvoiceService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPreInvoice;
use App\Models\SubscriptionPreInvoicePayment;
use App\Models\User;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\Exceptions\FileValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubscriptionPreInvoiceController extends Controller
{
    public function __construct(
        private readonly SubscriptionPreInvoiceService $preInvoices = new SubscriptionPreInvoiceService,
        private readonly SubscriptionPreInvoicePaymentService $payments = new SubscriptionPreInvoicePaymentService,
        private readonly SubscriptionPreInvoiceDocumentService $documents = new SubscriptionPreInvoiceDocumentService,
        private readonly CoreModuleEntitlementResolver $modules = new CoreModuleEntitlementResolver,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeView($request);

        $status = trim((string) $request->query('status', 'all'));
        $search = trim((string) $request->query('q', ''));

        $query = SubscriptionPreInvoice::query()
            ->with([
                'company:id,name',
                'lead:id,company_name,contact_name',
                'payments:id,pre_invoice_id,verification_status',
            ])
            ->orderByDesc('pre_invoice_date')
            ->orderByDesc('created_at');

        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(pre_invoice_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(customer_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(plan_summary, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(email, \'\')) LIKE ?', [$like]);
            });
        }

        $rows = $query->paginate(25)->withQueryString();

        return Inertia::render('admin/pre-invoices/index', [
            'filters' => [
                'status' => $status,
                'q' => $search,
            ],
            'pre_invoices' => $rows->through(fn (SubscriptionPreInvoice $row): array => $this->summary($row)),
            'can_manage' => $this->canManage($request),
            'can_record' => $this->canRecord($request),
            'urls' => [
                'create' => route('admin.pre-invoices.create'),
                'index' => route('admin.pre-invoices.index'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeManage($request);

        $companyId = trim((string) $request->query('customer_company', ''));
        $leadId = trim((string) $request->query('crm_lead', ''));
        $company = $companyId !== '' ? Company::query()->with('owner:id,name,email')->find($companyId) : null;
        $lead = $leadId !== '' ? Lead::query()->find($leadId) : null;
        if ($company === null && $lead?->converted_company_id) {
            $company = Company::query()->with('owner:id,name,email')->find($lead->converted_company_id);
        }

        return Inertia::render('admin/pre-invoices/create', $this->formPayload($request, $company, $lead));
    }

    public function quote(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $validated = $request->validate([
            'customer_company' => ['nullable', 'uuid', 'exists:companies,id'],
            'crm_lead' => ['nullable', 'uuid', 'exists:crm_leads,id'],
            'state_id' => ['nullable', 'uuid', 'exists:states,id'],
            'plan_ids' => ['array'],
            'plan_ids.*' => ['uuid'],
            'addon_ids' => ['array'],
            'addon_ids.*' => ['uuid'],
            'addon_quantities' => ['array'],
            'tenure' => ['nullable', 'string'],
            'mode' => ['nullable', 'string'],
            'promo_code' => ['nullable', 'string', 'max:64'],
            'authorized_discount_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $resolved = $this->preInvoices->resolveCustomer($validated);
            $quote = $this->preInvoices->quote(
                $validated,
                $resolved['company'],
                $validated['state_id'] ?? $resolved['state_id'],
            );
        } catch (SubscriptionDomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['quote' => $quote]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $validated = $this->validateDocument($request);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $preInvoice = $this->preInvoices->create(
                $actor,
                $validated,
                finalize: (bool) ($validated['finalize'] ?? false),
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()])->withInput();
        }

        return redirect()
            ->route('admin.pre-invoices.show', $preInvoice)
            ->with('success', $preInvoice->isDraft() ? 'Pre-invoice saved as draft.' : 'Pre-invoice finalized and awaiting payment.');
    }

    public function show(Request $request, SubscriptionPreInvoice $preInvoice): Response
    {
        $this->authorizeView($request);
        $preInvoice->load([
            'company:id,name',
            'lead:id,company_name,contact_name,status,converted_company_id',
            'receivingAccount',
            'payments.recordedBy:id,name',
            'payments.verifiedBy:id,name',
            'finalInvoice:id,invoice_number,approved_number,proposed_number,status',
            'subscription:id,status,common_renewal_date,paid_through_date',
        ]);

        return Inertia::render('admin/pre-invoices/show', [
            'pre_invoice' => $this->detail($preInvoice),
            'document' => $this->documents->presentation($preInvoice),
            'payment_modes' => $this->payments->enabledModes(),
            'receiving_accounts' => $this->receivingAccounts(),
            'can_manage' => $this->canManage($request),
            'can_record' => $this->canRecord($request),
            'can_verify' => $this->canVerify($request),
            'today' => now('Asia/Kolkata')->toDateString(),
            'urls' => $this->actionUrls($preInvoice),
        ]);
    }

    public function edit(Request $request, SubscriptionPreInvoice $preInvoice): Response|RedirectResponse
    {
        $this->authorizeManage($request);
        if (! $preInvoice->canEditCommercials()) {
            return redirect()
                ->route('admin.pre-invoices.show', $preInvoice)
                ->withErrors(['pre_invoice' => 'This pre-invoice can no longer be edited.']);
        }

        $company = $preInvoice->company_id
            ? Company::query()->with('owner:id,name,email')->find($preInvoice->company_id)
            : null;
        $lead = $preInvoice->lead_id ? Lead::query()->find($preInvoice->lead_id) : null;

        return Inertia::render('admin/pre-invoices/create', [
            ...$this->formPayload($request, $company, $lead),
            'pre_invoice' => $this->detail($preInvoice->load(['payments'])),
            'urls' => [
                ...$this->formPayload($request, $company, $lead)['urls'],
                'store' => route('admin.pre-invoices.update', $preInvoice),
                'update' => route('admin.pre-invoices.update', $preInvoice),
            ],
        ]);
    }

    public function update(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeManage($request);
        $validated = $this->validateDocument($request, updating: true);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $updated = $this->preInvoices->update($actor, $preInvoice, $validated);
            if ((bool) ($validated['finalize'] ?? false) && $updated->isDraft()) {
                $updated = $this->preInvoices->finalize($actor, $updated, $validated['remarks'] ?? null);
            }
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()])->withInput();
        }

        return redirect()
            ->route('admin.pre-invoices.show', $updated)
            ->with('success', 'Pre-invoice updated.');
    }

    public function finalize(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeManage($request);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $this->preInvoices->finalize($actor, $preInvoice, $request->string('remarks')->toString() ?: null);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()]);
        }

        return back()->with('success', 'Pre-invoice finalized and awaiting payment.');
    }

    public function cancel(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeManage($request);
        $validated = $request->validate([
            'remark' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $this->preInvoices->cancel($actor, $preInvoice, $validated['remark']);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()]);
        }

        return back()->with('success', 'Pre-invoice cancelled.');
    }

    public function print(Request $request, SubscriptionPreInvoice $preInvoice): HttpResponse
    {
        $this->authorizeView($request);

        return response($this->documents->renderHtml($preInvoice, $request->boolean('print', true)), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    public function download(Request $request, SubscriptionPreInvoice $preInvoice): HttpResponse
    {
        $this->authorizeView($request);

        try {
            $pdf = $this->documents->renderPdf($preInvoice);
        } catch (DocumentPrintException $exception) {
            return response($exception->getMessage(), $exception->reasonCode === 'pdf_renderer_unavailable' ? 503 : 422, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        return response($pdf['bytes'], 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$pdf['filename'].'"',
        ]);
    }

    public function email(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeManage($request);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $updated = $this->documents->dispatchEmail($actor, $preInvoice);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()]);
        }

        $message = $updated->email_status === SubscriptionPreInvoice::EMAIL_SENT
            ? 'Pre-invoice emailed.'
            : 'Pre-invoice email could not be sent.';

        return back()->with($updated->email_status === SubscriptionPreInvoice::EMAIL_SENT ? 'success' : 'error', $message);
    }

    public function recordPayment(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeRecord($request);
        $modes = array_keys($this->payments->enabledModes());
        $validated = $request->validate([
            'payment_mode' => ['required', 'string', Rule::in($modes)],
            'platform_billing_profile_id' => ['required', 'uuid', 'exists:platform_billing_profiles,id'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'transaction_reference' => ['nullable', 'string', 'max:120'],
            'cheque_number' => ['nullable', 'string', 'max:80'],
            'cheque_cleared_on' => ['nullable', 'date_format:Y-m-d'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'proof' => ['nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $this->payments->record($actor, $preInvoice, $validated, $request->file('proof'));
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['payment' => $e->getMessage()])->withInput();
        } catch (FileValidationException|FileNotAvailableException $e) {
            return back()->withErrors(['proof' => $e->getMessage()])->withInput();
        }

        return back()->with('success', 'Payment recorded pending verification.');
    }

    public function verifyPayment(Request $request, SubscriptionPreInvoice $preInvoice, SubscriptionPreInvoicePayment $payment): RedirectResponse
    {
        $this->authorizeVerify($request);
        abort_unless($payment->pre_invoice_id === $preInvoice->id, 404);
        $validated = $request->validate([
            'confirm_funds_received' => ['accepted'],
            'cheque_cleared_on' => ['nullable', 'date_format:Y-m-d'],
            'subscription_start_date' => ['nullable', 'date_format:Y-m-d'],
            'activation_remark' => ['nullable', 'string', 'max:2000'],
        ]);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $updated = $this->payments->verify(
                $actor,
                $payment,
                confirmFundsReceived: true,
                chequeClearedOn: $validated['cheque_cleared_on'] ?? null,
                subscriptionStartDate: $validated['subscription_start_date'] ?? null,
                activationRemark: $validated['activation_remark'] ?? null,
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        $message = $updated->isActivated()
            ? 'Payment verified and subscription activated.'
            : ($updated->status === SubscriptionPreInvoice::STATUS_PAID
                ? 'Payment verified. Link a customer company to activate the subscription.'
                : 'Payment verified.');

        return back()->with('success', $message);
    }

    public function rejectPayment(Request $request, SubscriptionPreInvoice $preInvoice, SubscriptionPreInvoicePayment $payment): RedirectResponse
    {
        $this->authorizeVerify($request);
        abort_unless($payment->pre_invoice_id === $preInvoice->id, 404);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $this->payments->reject($actor, $payment, $validated['reason']);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        return back()->with('success', 'Payment rejected.');
    }

    public function proof(Request $request, SubscriptionPreInvoice $preInvoice, SubscriptionPreInvoicePayment $payment): StreamedResponse
    {
        $this->authorizeView($request);
        abort_unless($payment->pre_invoice_id === $preInvoice->id, 404);

        return $this->payments->downloadProof($payment);
    }

    public function linkCompany(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeManage($request);
        $validated = $request->validate([
            'customer_company' => ['required', 'uuid', 'exists:companies,id'],
        ]);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $company = Company::query()->whereKey($validated['customer_company'])->firstOrFail();
            $linked = $this->preInvoices->linkCompany($actor, $preInvoice, $company);
            $this->payments->activateIfReady($actor, $linked);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()]);
        }

        return back()->with('success', 'Customer company linked.');
    }

    public function activate(Request $request, SubscriptionPreInvoice $preInvoice): RedirectResponse
    {
        $this->authorizeVerify($request);
        $validated = $request->validate([
            'subscription_start_date' => ['nullable', 'date_format:Y-m-d'],
            'activation_remark' => ['nullable', 'string', 'max:2000'],
        ]);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $updated = $this->payments->activateIfReady(
                $actor,
                $preInvoice,
                $validated['subscription_start_date'] ?? null,
                $validated['activation_remark'] ?? null,
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['pre_invoice' => $e->getMessage()]);
        }

        return back()->with(
            'success',
            $updated->isActivated()
                ? 'Subscription activated from verified payment.'
                : 'Pre-invoice is not ready for activation.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validateDocument(Request $request, bool $updating = false): array
    {
        return $request->validate([
            'customer_company' => ['nullable', 'uuid', 'exists:companies,id'],
            'crm_lead' => ['nullable', 'uuid', 'exists:crm_leads,id'],
            'customer_name' => [$updating ? 'nullable' : 'required', 'string', 'max:180'],
            'billing_address' => ['nullable', 'string', 'max:2000'],
            'gstin' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:180'],
            'contact_number' => ['nullable', 'string', 'max:32'],
            'state_id' => ['nullable', 'uuid', 'exists:states,id'],
            'plan_ids' => ['array'],
            'plan_ids.*' => ['uuid'],
            'addon_ids' => ['array'],
            'addon_ids.*' => ['uuid'],
            'addon_quantities' => ['array'],
            'tenure' => ['nullable', 'string'],
            'mode' => ['nullable', 'string'],
            'promo_code' => ['nullable', 'string', 'max:64'],
            'authorized_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'pre_invoice_date' => ['required', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'platform_billing_profile_id' => ['required', 'uuid', 'exists:platform_billing_profiles,id'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'finalize' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(Request $request, ?Company $company, ?Lead $lead): array
    {
        $catalogue = app(EffectiveCatalogueResolver::class)->resolveLive();
        $plans = $catalogue === null
            ? collect()
            : SubscriptionPlan::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get();
        $addons = $catalogue === null
            ? collect()
            : SubscriptionAddon::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get();

        $modules = [];
        foreach ($plans as $plan) {
            $modules[$plan->module]['value'] = $plan->module;
            $modules[$plan->module]['label'] = ucfirst((string) $plan->module);
            $modules[$plan->module]['plans'][] = [
                'id' => $plan->id,
                'code' => $plan->code,
                'name' => $plan->name,
                'annual_price' => (string) $plan->annual_price,
                'capacity_units' => (int) $plan->capacity_units,
            ];
        }

        return [
            'company' => $company ? [
                'id' => $company->id,
                'name' => $company->name,
                'gstin' => $company->gstin,
                'registered_address' => $company->registered_address,
                'email' => $company->email,
                'mobile' => $company->mobile,
                'state_id' => $company->state_id,
                'owner' => $company->owner ? [
                    'name' => $company->owner->name,
                    'email' => $company->owner->email,
                ] : null,
                'active_modules' => $this->modules->entitledModules($company),
                'active_addons' => $this->modules->activeAddonCodes($company),
            ] : null,
            'lead' => $lead ? [
                'id' => $lead->id,
                'contact_name' => $lead->contact_name,
                'email' => $lead->email,
                'mobile' => $lead->mobile,
                'company_name' => $lead->company_name,
                'state' => $lead->state,
                'city' => $lead->city,
                'status' => $lead->status->value,
            ] : null,
            'modules' => array_values($modules),
            'addons' => $addons->map(fn (SubscriptionAddon $a): array => [
                'id' => $a->id,
                'code' => $a->code,
                'name' => $a->name,
                'annual_price' => (string) $a->annual_price,
                'addon_type' => $a->addon_type,
                'parent_mode' => $a->parent_mode,
                'required_parent_modules' => $a->required_parent_modules ?? [],
                'required_parent_addon_codes' => $a->required_parent_addon_codes ?? [],
            ])->values()->all(),
            'receiving_accounts' => $this->receivingAccounts(),
            'companies' => Company::query()
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name'])
                ->map(fn (Company $c): array => ['id' => $c->id, 'name' => $c->name])
                ->all(),
            'leads' => Lead::query()
                ->orderByDesc('created_at')
                ->limit(100)
                ->get(['id', 'company_name', 'contact_name', 'email'])
                ->map(fn (Lead $row): array => [
                    'id' => $row->id,
                    'label' => trim(($row->company_name ?: $row->contact_name).' · '.$row->email),
                ])
                ->all(),
            'states' => State::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'code'])
                ->map(fn (State $state): array => [
                    'id' => $state->id,
                    'name' => $state->name,
                    'code' => $state->code,
                ])
                ->all(),
            'tenures' => [
                ['value' => 'yearly', 'label' => 'Yearly (12 months)'],
                ['value' => 'half_yearly', 'label' => 'Half-yearly'],
                ['value' => 'quarterly', 'label' => 'Quarterly'],
                ['value' => 'monthly', 'label' => 'Monthly'],
            ],
            'today' => now('Asia/Kolkata')->toDateString(),
            'urls' => [
                'store' => route('admin.pre-invoices.store'),
                'quote' => route('admin.pre-invoices.quote'),
                'index' => route('admin.pre-invoices.index'),
            ],
        ];
    }

    /**
     * @return list<array{id: string, label: string, bank_name: string|null, bank_account_number: string|null, bank_ifsc: string|null, notes_terms: string|null}>
     */
    private function receivingAccounts(): array
    {
        return array_values(PlatformBillingProfile::query()
            ->where('is_active', true)
            ->orderBy('legal_name')
            ->get()
            ->map(fn (PlatformBillingProfile $p): array => [
                'id' => $p->id,
                'label' => trim($p->legal_name.' · '.($p->bank_name ?? '').' · '.($p->bank_account_number ?? '')),
                'bank_name' => $p->bank_name,
                'bank_account_number' => $p->bank_account_number,
                'bank_ifsc' => $p->bank_ifsc,
                'notes_terms' => $p->notes_terms,
            ])
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(SubscriptionPreInvoice $row): array
    {
        return [
            'id' => $row->id,
            'pre_invoice_number' => $row->pre_invoice_number,
            'pre_invoice_date' => $row->pre_invoice_date->toDateString(),
            'customer_name' => $row->customer_name,
            'company_name' => $row->company?->name,
            'plan_summary' => $row->plan_summary,
            'billing_period' => $row->billing_period,
            'total_amount' => (string) $row->total_amount,
            'received_amount' => (string) $row->received_amount,
            'outstanding_amount' => (string) $row->outstanding_amount,
            'status' => $row->status,
            'email_status' => $row->email_status,
            'can_edit' => $row->canEditCommercials(),
            'show_url' => route('admin.pre-invoices.show', $row),
            'edit_url' => route('admin.pre-invoices.edit', $row),
            'print_url' => route('admin.pre-invoices.print', $row),
            'download_url' => route('admin.pre-invoices.download', $row),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(SubscriptionPreInvoice $row): array
    {
        return [
            ...$this->summary($row),
            'valid_until' => $row->valid_until?->toDateString(),
            'billing_address' => $row->billing_address,
            'gstin' => $row->gstin,
            'email' => $row->email,
            'contact_number' => $row->contact_number,
            'state_id' => $row->state_id,
            'company_id' => $row->company_id,
            'lead_id' => $row->lead_id,
            'lead_status' => $row->lead?->status?->value,
            'quote_input' => $row->quote_input,
            'authorized_discount_amount' => (string) $row->authorized_discount_amount,
            'platform_billing_profile_id' => $row->platform_billing_profile_id,
            'terms' => $row->terms,
            'remarks' => $row->remarks,
            'cancellation_remark' => $row->cancellation_remark,
            'final_invoice' => $row->finalInvoice ? [
                'id' => $row->finalInvoice->id,
                'invoice_number' => $row->finalInvoice->invoice_number
                    ?? $row->finalInvoice->approved_number
                    ?? $row->finalInvoice->proposed_number,
                'status' => $row->finalInvoice->status,
                'show_url' => route('admin.subscription-invoices.show', $row->finalInvoice),
            ] : null,
            'subscription' => $row->subscription ? [
                'id' => $row->subscription->id,
                'status' => $row->subscription->status,
                'paid_through_date' => $row->subscription->paid_through_date?->toDateString(),
                'common_renewal_date' => $row->subscription->common_renewal_date?->toDateString(),
            ] : null,
            'activated_at' => $row->activated_at?->toIso8601String(),
            'payments' => $row->payments->map(fn (SubscriptionPreInvoicePayment $payment): array => [
                'id' => $payment->id,
                'payment_mode' => $payment->payment_mode,
                'payment_date' => $payment->payment_date->toDateString(),
                'amount' => (string) $payment->amount,
                'transaction_reference' => $payment->transaction_reference,
                'cheque_number' => $payment->cheque_number,
                'cheque_cleared_on' => $payment->cheque_cleared_on?->toDateString(),
                'verification_status' => $payment->verification_status,
                'remarks' => $payment->remarks,
                'recorded_by' => $payment->recordedBy?->name,
                'verified_by' => $payment->verifiedBy?->name,
                'proof_url' => $payment->proof_stored_file_id
                    ? route('admin.pre-invoices.payments.proof', [$row, $payment])
                    : null,
                'verify_url' => route('admin.pre-invoices.payments.verify', [$row, $payment]),
                'reject_url' => route('admin.pre-invoices.payments.reject', [$row, $payment]),
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function actionUrls(SubscriptionPreInvoice $preInvoice): array
    {
        return [
            'index' => route('admin.pre-invoices.index'),
            'edit' => route('admin.pre-invoices.edit', $preInvoice),
            'print' => route('admin.pre-invoices.print', ['pre_invoice' => $preInvoice, 'print' => 1]),
            'download' => route('admin.pre-invoices.download', $preInvoice),
            'email' => route('admin.pre-invoices.email', $preInvoice),
            'finalize' => route('admin.pre-invoices.finalize', $preInvoice),
            'cancel' => route('admin.pre-invoices.cancel', $preInvoice),
            'record_payment' => route('admin.pre-invoices.payments.store', $preInvoice),
            'link_company' => route('admin.pre-invoices.link-company', $preInvoice),
            'activate' => route('admin.pre-invoices.activate', $preInvoice),
        ];
    }

    private function authorizeView(Request $request): void
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY,
        ]);
    }

    private function authorizeManage(Request $request): void
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
        ]);
    }

    private function authorizeRecord(Request $request): void
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);
    }

    private function authorizeVerify(Request $request): void
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);
    }

    private function canManage(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $this->internalAuth->allowsAny($user, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
        ]);
    }

    private function canRecord(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $this->internalAuth->allowsAny($user, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);
    }

    private function canVerify(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $this->internalAuth->allowsAny($user, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);
    }
}
