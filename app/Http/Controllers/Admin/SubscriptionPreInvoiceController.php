<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Crm\LeadAccess;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\SubscriptionInvoiceCollectionService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceIssuanceService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionInvoicePayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\Exceptions\FileValidationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Invoice-first subscription tax invoice issuance, kept on dedicated create/payment endpoints
 * while the Subscription Invoice Register remains the single register.
 */
class SubscriptionPreInvoiceController extends Controller
{
    public function __construct(
        private readonly SubscriptionInvoiceIssuanceService $issuance = new SubscriptionInvoiceIssuanceService,
        private readonly SubscriptionInvoiceCollectionService $payments = new SubscriptionInvoiceCollectionService,
        private readonly SubscriptionInvoiceDocumentService $documents = new SubscriptionInvoiceDocumentService,
        private readonly CoreModuleEntitlementResolver $modules = new CoreModuleEntitlementResolver,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
    ) {}

    public function index(Request $request): RedirectResponse
    {
        $this->authorizeView($request);

        return redirect()->route('admin.subscription-invoices', $request->query());
    }

    public function create(Request $request): Response
    {
        $this->authorizeManage($request);

        $companyId = trim((string) $request->query('customer_company', ''));
        $leadId = trim((string) $request->query('crm_lead', ''));
        $company = $companyId !== '' ? Company::query()->with('owner:id,name,email')->find($companyId) : null;
        $lead = $leadId !== '' ? Lead::query()->find($leadId) : null;
        $actor = $request->user();
        if ($lead instanceof Lead && $actor instanceof User && ! app(LeadAccess::class)->canView($actor, $lead)) {
            $lead = null;
        }
        if ($company === null && $lead?->converted_company_id) {
            $company = Company::query()->with('owner:id,name,email')->find($lead->converted_company_id);
        }

        return Inertia::render('admin/subscription-invoice-create', $this->formPayload($request, $company, $lead));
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
            'invoice_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        try {
            $resolved = $this->issuance->resolveCustomer($validated);
            $quote = $this->issuance->quote(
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
            $invoice = $this->issuance->create($actor, $validated);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()])->withInput();
        }

        return redirect()
            ->route('admin.subscription-invoices.show', $invoice)
            ->with('success', 'Tax invoice created pending approval. Paid access starts only after complete payment verification.');
    }

    public function show(Request $request, string $pre_invoice): RedirectResponse
    {
        $this->authorizeView($request);
        $invoice = $this->resolveInvoice($pre_invoice);

        return redirect()->route('admin.subscription-invoices.show', $invoice);
    }

    public function edit(Request $request, SubscriptionInvoice $invoice): Response|RedirectResponse
    {
        $this->authorizeManage($request);
        if (! $invoice->canEditCommercials()) {
            return redirect()
                ->route('admin.subscription-invoices.show', $invoice)
                ->withErrors(['invoice' => 'This invoice can no longer be edited.']);
        }

        $company = $invoice->company_id
            ? Company::query()->with('owner:id,name,email')->find($invoice->company_id)
            : null;
        $lead = $invoice->lead_id ? Lead::query()->find($invoice->lead_id) : null;
        $actor = $request->user();
        if ($lead instanceof Lead && $actor instanceof User && ! app(LeadAccess::class)->canView($actor, $lead)) {
            $lead = null;
        }
        $payload = $this->formPayload($request, $company, $lead);

        return Inertia::render('admin/subscription-invoice-create', [
            ...$payload,
            'invoice' => $this->editPayload($invoice),
            'urls' => [
                ...$payload['urls'],
                'store' => route('admin.subscription-invoices.update', $invoice),
                'update' => route('admin.subscription-invoices.update', $invoice),
            ],
        ]);
    }

    public function update(Request $request, SubscriptionInvoice $invoice): RedirectResponse
    {
        $this->authorizeManage($request);
        $validated = $this->validateDocument($request, updating: true);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $updated = $this->issuance->update($actor, $invoice, $validated);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()])->withInput();
        }

        return redirect()
            ->route('admin.subscription-invoices.show', $updated)
            ->with('success', 'Pending tax invoice updated.');
    }

    public function cancel(Request $request, SubscriptionInvoice $invoice): RedirectResponse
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
            $this->issuance->cancel($actor, $invoice, $validated['remark']);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', 'Draft invoice cancelled.');
    }

    public function email(Request $request, SubscriptionInvoice $invoice): RedirectResponse
    {
        $this->authorizeManage($request);

        try {
            $updated = $this->documents->dispatchEmail($invoice);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        $message = $updated->email_status === 'sent'
            ? 'Invoice emailed.'
            : 'Invoice email could not be sent.';

        return back()->with($updated->email_status === 'sent' ? 'success' : 'error', $message);
    }

    public function recordPayment(Request $request, SubscriptionInvoice $invoice): RedirectResponse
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
            $this->payments->record($actor, $invoice, $validated, $request->file('proof'));
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['payment' => $e->getMessage()])->withInput();
        } catch (FileValidationException|FileNotAvailableException $e) {
            return back()->withErrors(['proof' => $e->getMessage()])->withInput();
        }

        return back()->with('success', 'Payment recorded pending verification.');
    }

    public function verifyPayment(Request $request, SubscriptionInvoice $invoice, SubscriptionInvoicePayment $payment): RedirectResponse
    {
        $this->authorizeVerify($request);
        abort_unless($payment->subscription_invoice_id === $invoice->id, 404);
        $validated = $request->validate([
            'confirm_funds_received' => ['accepted'],
            'cheque_cleared_on' => ['nullable', 'date_format:Y-m-d'],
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
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        $message = $updated->isActivated()
            ? 'Payment verified and subscription activated.'
            : ($updated->payment_status === SubscriptionInvoice::PAYMENT_PAID
                ? 'Payment verified. Paid access was not granted because the invoiced period has expired or a customer company is still required.'
                : 'Payment verified.');

        return back()->with('success', $message);
    }

    public function rejectPayment(Request $request, SubscriptionInvoice $invoice, SubscriptionInvoicePayment $payment): RedirectResponse
    {
        $this->authorizeVerify($request);
        abort_unless($payment->subscription_invoice_id === $invoice->id, 404);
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

    public function proof(Request $request, SubscriptionInvoice $invoice, SubscriptionInvoicePayment $payment): StreamedResponse
    {
        $this->authorizeView($request);
        abort_unless($payment->subscription_invoice_id === $invoice->id, 404);

        return $this->payments->downloadProof($payment);
    }

    public function linkCompany(Request $request, SubscriptionInvoice $invoice): RedirectResponse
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
            $linked = $this->issuance->linkCompany($actor, $invoice, $company);
            $this->payments->activateIfReady($actor, $linked);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with('success', 'Customer company linked.');
    }

    public function activate(Request $request, SubscriptionInvoice $invoice): RedirectResponse
    {
        $this->authorizeVerify($request);
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        try {
            $updated = $this->payments->activateIfReady($actor, $invoice);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['invoice' => $e->getMessage()]);
        }

        return back()->with(
            'success',
            $updated->isActivated()
                ? 'Subscription activated from verified payment.'
                : 'Invoice is not ready for activation.',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function collectionPayload(SubscriptionInvoice $invoice): array
    {
        $invoice->loadMissing(['payments.recordedBy:id,name', 'payments.verifiedBy:id,name', 'lead:id,company_name,contact_name,converted_company_id']);

        return [
            'payment_status' => $invoice->payment_status,
            'collection_mode' => $invoice->collection_mode,
            'received_amount' => (string) $invoice->received_amount,
            'outstanding_amount' => (string) $invoice->outstanding_amount,
            'email_status' => $invoice->email_status,
            'activated_at' => $invoice->activated_at?->toIso8601String(),
            'company_id' => $invoice->company_id,
            'lead_id' => $invoice->lead_id,
            'can_collect' => $invoice->isInvoiceFirst()
                && ! $invoice->isCancelled()
                && $invoice->payment_status !== SubscriptionInvoice::PAYMENT_PAID,
            'can_activate' => $invoice->isInvoiceFirst()
                && $invoice->isApprovedForCustomer()
                && $invoice->payment_status === SubscriptionInvoice::PAYMENT_PAID
                && ! $invoice->isActivated(),
            'can_cancel' => $invoice->isInvoiceFirst() && ! $invoice->isApprovedForCustomer() && ! $invoice->isCancelled() && $invoice->payment_status === SubscriptionInvoice::PAYMENT_UNPAID,
            'can_edit' => $invoice->canEditCommercials(),
            'payments' => $invoice->payments->map(fn (SubscriptionInvoicePayment $payment): array => [
                'id' => $payment->id,
                'payment_mode' => $payment->payment_mode,
                'payment_date' => $payment->payment_date->toDateString(),
                'amount' => (string) $payment->amount,
                'transaction_reference' => $payment->transaction_reference,
                'cheque_number' => $payment->cheque_number,
                'cheque_cleared_on' => $payment->cheque_cleared_on?->toDateString(),
                'verification_status' => $payment->verification_status,
                'recorded_by' => $payment->recordedBy?->name,
                'verified_by' => $payment->verifiedBy?->name,
                'proof_url' => $payment->proof_stored_file_id
                    ? route('admin.subscription-invoices.payments.proof', [$invoice, $payment])
                    : null,
                'verify_url' => route('admin.subscription-invoices.payments.verify', [$invoice, $payment]),
                'reject_url' => route('admin.subscription-invoices.payments.reject', [$invoice, $payment]),
            ])->values()->all(),
            'payment_modes' => $this->payments->enabledModes(),
            'receiving_accounts' => $this->receivingAccounts(),
            'companies' => Company::query()->whereNull('deleted_at')->orderBy('name')->limit(200)->get(['id', 'name'])
                ->map(fn (Company $c): array => ['id' => $c->id, 'name' => $c->name])->all(),
        ];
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
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'platform_billing_profile_id' => ['required', 'uuid', 'exists:platform_billing_profiles,id'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:2000'],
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
            'leads' => $this->visibleLeadsQuery($request)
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
                'store' => route('admin.subscription-invoices.store'),
                'quote' => route('admin.subscription-invoices.quote'),
                'index' => route('admin.subscription-invoices'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function editPayload(SubscriptionInvoice $invoice): array
    {
        $customer = is_array($invoice->customer_snapshot) ? $invoice->customer_snapshot : [];

        return [
            'id' => $invoice->id,
            'customer_name' => (string) ($customer['legal_name'] ?? ''),
            'billing_address' => $customer['registered_address'] ?? null,
            'gstin' => $customer['gstin'] ?? null,
            'email' => $customer['email'] ?? null,
            'contact_number' => $customer['contact_number'] ?? null,
            'state_id' => null,
            'company_id' => $invoice->company_id,
            'lead_id' => $invoice->lead_id,
            'quote_input' => $invoice->quote_input ?? [],
            'authorized_discount_amount' => (string) $invoice->authorized_discount_amount,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'platform_billing_profile_id' => $invoice->billing_profile_id,
            'terms' => null,
            'remarks' => null,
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

    private function resolveInvoice(string $id): SubscriptionInvoice
    {
        $invoice = SubscriptionInvoice::query()->whereKey($id)->first()
            ?? SubscriptionInvoice::query()->where('legacy_pre_invoice_id', $id)->first();
        abort_if($invoice === null, 404);

        return $invoice;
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

    /**
     * @return Builder<Lead>
     */
    private function visibleLeadsQuery(Request $request)
    {
        $query = Lead::query();
        $actor = $request->user();
        if ($actor instanceof User) {
            app(LeadAccess::class)->scopeVisible($query, $actor);
        }

        return $query;
    }
}
