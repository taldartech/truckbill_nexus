<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Crm\LeadAccess;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\DirectSubscriptionPaymentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\DirectPaymentReceipt;
use App\Models\PlatformBillingProfile;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\Exceptions\FileValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Internal CRM: record, verify, and activate subscriptions from offline bank transfers.
 */
class DirectSubscriptionPaymentController extends Controller
{
    public function __construct(
        private readonly DirectSubscriptionPaymentService $directPayments = new DirectSubscriptionPaymentService,
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
        private readonly CoreModuleEntitlementResolver $modules = new CoreModuleEntitlementResolver,
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeView($request);

        $status = trim((string) $request->query('status', 'all'));
        $source = trim((string) $request->query('source', 'all'));
        $search = trim((string) $request->query('q', ''));
        $companyId = trim((string) $request->query('company_id', ''));

        $query = DirectPaymentReceipt::query()
            ->with([
                'company:id,name',
                'receivingAccount:id,legal_name,bank_name,bank_account_number',
                'recordedBy:id,name',
                'verifiedBy:id,name',
                'paymentIntent:id,purpose,amount,status,verification_status,gateway,currency',
            ])
            ->orderByDesc('payment_date')
            ->orderByDesc('created_at');

        if ($status !== '' && $status !== 'all') {
            $query->where('verification_status', $status);
        }
        if ($companyId !== '') {
            $query->where('company_id', $companyId);
        }
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like): void {
                $q->whereRaw('LOWER(COALESCE(transaction_reference, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(cheque_number, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(payer_name, \'\')) LIKE ?', [$like])
                    ->orWhereHas('company', fn ($c) => $c->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $receipts = $query->paginate(25)->withQueryString();

        return Inertia::render('admin/direct-payments/index', [
            'filters' => [
                'status' => $status,
                'source' => $source,
                'q' => $search,
                'company_id' => $companyId,
            ],
            'receipts' => $receipts->through(fn (DirectPaymentReceipt $r): array => $this->receiptSummary($r)),
            'can_record' => $this->canRecord($request),
            'can_verify' => $this->canVerify($request),
            'urls' => [
                'create' => route('admin.direct-payments.create'),
                'index' => route('admin.direct-payments.index'),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorizeRecord($request);

        // Use customer_company / crm_lead — never company_id (RejectClientTenantIdentifiers).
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

        return Inertia::render('admin/direct-payments/create', $this->formPayload($request, $company, $lead));
    }

    public function quote(Request $request): JsonResponse
    {
        $this->authorizeRecord($request);

        $validated = $request->validate([
            'customer_company' => ['required', 'uuid', 'exists:companies,id'],
            'plan_ids' => ['array'],
            'plan_ids.*' => ['uuid'],
            'addon_ids' => ['array'],
            'addon_ids.*' => ['uuid'],
            'addon_quantities' => ['array'],
            'tenure' => ['nullable', 'string'],
            'mode' => ['nullable', 'string'],
            'promo_code' => ['nullable', 'string', 'max:64'],
            'subscription_start_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $company = Company::query()->whereKey($validated['customer_company'])->firstOrFail();
        $today = now('Asia/Kolkata')->toDateString();
        $startDate = $validated['subscription_start_date'] ?? $today;
        if ($startDate > $today) {
            return response()->json(['message' => 'Subscription start date cannot be in the future.'], 422);
        }

        try {
            $quote = $this->purchase->quote($company, [
                'plan_ids' => $validated['plan_ids'] ?? [],
                'addon_ids' => $validated['addon_ids'] ?? [],
                'addon_quantities' => $validated['addon_quantities'] ?? [],
                'tenure' => $validated['tenure'] ?? null,
                'mode' => $validated['mode'] ?? null,
                'promo_code' => $validated['promo_code'] ?? null,
                'as_of_date' => $startDate,
                'historical_as_of' => $startDate < $today,
                'skip_quote_persist' => true,
            ]);
        } catch (SubscriptionDomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['quote' => $quote]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeRecord($request);

        $modes = array_keys($this->directPayments->enabledModes());
        $validated = $request->validate([
            'customer_company' => ['required', 'uuid', 'exists:companies,id'],
            'crm_lead' => ['nullable', 'uuid', 'exists:crm_leads,id'],
            'plan_ids' => ['array'],
            'plan_ids.*' => ['uuid'],
            'addon_ids' => ['array'],
            'addon_ids.*' => ['uuid'],
            'addon_quantities' => ['array'],
            'tenure' => ['nullable', 'string'],
            'mode' => ['nullable', 'string'],
            'promo_code' => ['nullable', 'string', 'max:64'],
            'payment_mode' => ['required', 'string', Rule::in($modes)],
            'platform_billing_profile_id' => ['required', 'uuid', 'exists:platform_billing_profiles,id'],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'subscription_start_date' => ['nullable', 'date_format:Y-m-d'],
            'invoice_date' => ['nullable', 'date_format:Y-m-d'],
            'transaction_reference' => ['nullable', 'string', 'max:120'],
            'cheque_number' => ['nullable', 'string', 'max:80'],
            'cheque_cleared_on' => ['nullable', 'date'],
            'payer_name' => ['nullable', 'string', 'max:160'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'proof' => ['nullable', 'file', 'max:2048', 'mimes:jpg,jpeg,png,webp,pdf'],
            'activate_immediately' => ['sometimes', 'boolean'],
            'confirm_funds_received' => ['sometimes', 'boolean'],
        ]);

        $company = Company::query()->whereKey($validated['customer_company'])->firstOrFail();
        $actor = $request->user();
        if ($actor === null) {
            abort(403);
        }

        try {
            $result = $this->directPayments->record(
                actor: $actor,
                company: $company,
                quoteInput: [
                    'plan_ids' => $validated['plan_ids'] ?? [],
                    'addon_ids' => $validated['addon_ids'] ?? [],
                    'addon_quantities' => $validated['addon_quantities'] ?? [],
                    'tenure' => $validated['tenure'] ?? null,
                    'mode' => $validated['mode'] ?? null,
                    'promo_code' => $validated['promo_code'] ?? null,
                ],
                paymentInput: [
                    'payment_mode' => $validated['payment_mode'],
                    'platform_billing_profile_id' => $validated['platform_billing_profile_id'],
                    'payment_date' => $validated['payment_date'],
                    'subscription_start_date' => $validated['subscription_start_date'] ?? null,
                    'invoice_date' => $validated['invoice_date'] ?? null,
                    'transaction_reference' => $validated['transaction_reference'] ?? null,
                    'cheque_number' => $validated['cheque_number'] ?? null,
                    'cheque_cleared_on' => $validated['cheque_cleared_on'] ?? null,
                    'payer_name' => $validated['payer_name'] ?? null,
                    'remark' => $validated['remark'] ?? null,
                    'lead_id' => $validated['crm_lead'] ?? null,
                    'activate_immediately' => (bool) ($validated['activate_immediately'] ?? false),
                    'confirm_funds_received' => (bool) ($validated['confirm_funds_received'] ?? false),
                ],
                proof: $request->file('proof'),
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['direct_payment' => $e->getMessage()])->withInput();
        } catch (FileValidationException|FileNotAvailableException $e) {
            return back()->withErrors(['proof' => $e->getMessage()])->withInput();
        }

        $message = $result['activated']
            ? 'Direct payment verified and subscription activated.'
            : 'Direct payment recorded pending verification.';

        return redirect()
            ->route('admin.direct-payments.show', $result['receipt'])
            ->with('success', $message);
    }

    public function show(Request $request, DirectPaymentReceipt $receipt): Response
    {
        $this->authorizeView($request);
        $receipt->load([
            'company.owner:id,name,email',
            'receivingAccount',
            'recordedBy:id,name,email',
            'verifiedBy:id,name,email',
            'paymentIntent',
        ]);

        return Inertia::render('admin/direct-payments/show', [
            'receipt' => $this->receiptDetail($receipt),
            'can_verify' => $this->canVerify($request)
                && in_array($receipt->verification_status, [
                    DirectPaymentReceipt::STATUS_RECORDED,
                    DirectPaymentReceipt::STATUS_PENDING_VERIFICATION,
                    DirectPaymentReceipt::STATUS_VERIFIED,
                ], true),
            'can_reject' => $this->canVerify($request)
                && ! in_array($receipt->verification_status, [
                    DirectPaymentReceipt::STATUS_APPLIED,
                    DirectPaymentReceipt::STATUS_REJECTED,
                    DirectPaymentReceipt::STATUS_CANCELLED,
                ], true),
            'urls' => [
                'index' => route('admin.direct-payments.index'),
                'verify' => route('admin.direct-payments.verify', $receipt),
                'reject' => route('admin.direct-payments.reject', $receipt),
                'proof' => $receipt->proof_stored_file_id
                    ? route('admin.direct-payments.proof', $receipt)
                    : null,
            ],
        ]);
    }

    public function verify(Request $request, DirectPaymentReceipt $receipt): RedirectResponse
    {
        $this->authorizeVerify($request);
        $validated = $request->validate([
            'confirm_funds_received' => ['accepted'],
        ]);

        $actor = $request->user();
        if ($actor === null) {
            abort(403);
        }

        try {
            $result = $this->directPayments->verifyAndActivate(
                $actor,
                $receipt,
                confirmFundsReceived: (bool) $validated['confirm_funds_received'],
            );
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['verify' => $e->getMessage()]);
        }

        $message = $result['activated']
            ? 'Payment verified and subscription activated.'
            : 'Payment verified. Subscription was not activated (underpayment or pending settlement).';

        return redirect()
            ->route('admin.direct-payments.show', $result['receipt'])
            ->with('success', $message);
    }

    public function reject(Request $request, DirectPaymentReceipt $receipt): RedirectResponse
    {
        $this->authorizeVerify($request);
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $actor = $request->user();
        if ($actor === null) {
            abort(403);
        }

        try {
            $this->directPayments->reject($actor, $receipt, $validated['rejection_reason']);
        } catch (SubscriptionDomainException $e) {
            return back()->withErrors(['reject' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.direct-payments.show', $receipt)
            ->with('success', 'Direct payment rejected.');
    }

    public function proof(Request $request, DirectPaymentReceipt $receipt): StreamedResponse
    {
        $this->authorizeView($request);

        return $this->directPayments->downloadProof($receipt);
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(Request $request, ?Company $company, ?Lead $lead): array
    {
        $catalogue = app(EffectiveCatalogueResolver::class)->resolveLive();
        $plans = SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue?->id)
            ->where('is_active', true)
            ->orderBy('module')
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name', 'module', 'annual_price', 'capacity_units']);
        $addons = SubscriptionAddon::query()
            ->where('catalogue_version_id', $catalogue?->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name', 'annual_price', 'addon_type', 'parent_mode', 'required_parent_modules', 'required_parent_addon_codes']);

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

        $subscription = $company
            ? CompanySubscription::query()
                ->where('company_id', $company->id)
                ->whereIn('status', ['active', 'pending_payment', 'grace'])
                ->latest('created_at')
                ->with('items')
                ->first()
            : null;

        $receivingAccounts = PlatformBillingProfile::query()
            ->where('is_active', true)
            ->orderBy('legal_name')
            ->get()
            ->map(fn (PlatformBillingProfile $p): array => [
                'id' => $p->id,
                'label' => trim($p->legal_name.' · '.($p->bank_name ?? '').' · '.($p->bank_account_number ?? '')),
                'bank_name' => $p->bank_name,
                'bank_account_number' => $p->bank_account_number,
                'bank_ifsc' => $p->bank_ifsc,
            ])
            ->values()
            ->all();

        $companies = Company::query()
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name'])
            ->map(fn (Company $c): array => ['id' => $c->id, 'name' => $c->name])
            ->all();

        return [
            'company' => $company ? [
                'id' => $company->id,
                'name' => $company->name,
                'status' => $company->isActive() ? 'active' : 'deactivated',
                'owner' => $company->owner ? [
                    'id' => $company->owner->id,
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
                'status' => $lead->status,
            ] : null,
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'status' => $subscription->status,
                'tenure' => $subscription->tenure,
                'common_renewal_date' => $subscription->common_renewal_date?->toDateString(),
                'items' => $subscription->items->map(fn ($i): array => [
                    'code' => $i->code,
                    'name' => $i->name,
                    'item_type' => $i->item_type,
                ])->values()->all(),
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
            'payment_modes' => $this->directPayments->enabledModes(),
            'receiving_accounts' => $receivingAccounts,
            'companies' => $companies,
            'tenures' => [
                ['value' => 'yearly', 'label' => 'Yearly (12 months)'],
                ['value' => 'half_yearly', 'label' => 'Half-yearly'],
                ['value' => 'quarterly', 'label' => 'Quarterly'],
                ['value' => 'monthly', 'label' => 'Monthly'],
            ],
            'can_verify' => $this->canVerify($request),
            'today' => now('Asia/Kolkata')->toDateString(),
            'urls' => [
                'store' => route('admin.direct-payments.store'),
                'quote' => route('admin.direct-payments.quote'),
                'index' => route('admin.direct-payments.index'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptSummary(DirectPaymentReceipt $r): array
    {
        return [
            'id' => $r->id,
            'payment_date' => $r->payment_date->toDateString(),
            'company' => $r->company?->name,
            'company_id' => $r->company_id,
            'purpose' => $r->paymentIntent?->purpose,
            'source' => 'direct_payment',
            'payment_mode' => $r->payment_mode,
            'amount_received' => (string) $r->amount_received,
            'allocated_amount' => (string) $r->allocated_amount,
            'unallocated_amount' => (string) $r->unallocated_amount,
            'verification_status' => $r->verification_status,
            'activation_status' => $r->verification_status === DirectPaymentReceipt::STATUS_APPLIED ? 'activated' : 'not_activated',
            'transaction_reference' => $r->transaction_reference,
            'recorded_by' => $r->recordedBy?->name,
            'verified_by' => $r->verifiedBy?->name,
            'show_url' => route('admin.direct-payments.show', $r),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receiptDetail(DirectPaymentReceipt $r): array
    {
        return array_merge($this->receiptSummary($r), [
            'remark' => $r->remark,
            'subscription_start_date' => is_array($r->meta) ? ($r->meta['subscription_start_date'] ?? null) : null,
            'invoice_date' => is_array($r->meta) ? ($r->meta['invoice_date'] ?? null) : null,
            'service_period_start' => is_array($r->meta) ? ($r->meta['service_period_start'] ?? null) : null,
            'service_period_end' => is_array($r->meta) ? ($r->meta['service_period_end'] ?? null) : null,
            'catalogue_name' => is_array($r->meta) ? ($r->meta['catalogue_name'] ?? null) : null,
            'payer_name' => $r->payer_name,
            'cheque_number' => $r->cheque_number,
            'cheque_cleared_on' => $r->cheque_cleared_on?->toDateString(),
            'rejection_reason' => $r->rejection_reason,
            'receiving_account' => $r->receivingAccount ? [
                'id' => $r->receivingAccount->id,
                'legal_name' => $r->receivingAccount->legal_name,
                'bank_name' => $r->receivingAccount->bank_name,
                'bank_account_number' => $r->receivingAccount->bank_account_number,
                'bank_ifsc' => $r->receivingAccount->bank_ifsc,
            ] : null,
            'intent' => $r->paymentIntent ? [
                'id' => $r->paymentIntent->id,
                'amount' => (string) $r->paymentIntent->amount,
                'status' => $r->paymentIntent->status,
                'verification_status' => $r->paymentIntent->verification_status,
                'gateway' => $r->paymentIntent->gateway,
                'purpose' => $r->paymentIntent->purpose,
            ] : null,
            'owner' => $r->company?->owner ? [
                'name' => $r->company->owner->name,
                'email' => $r->company->owner->email,
            ] : null,
            'meta' => $r->meta,
            'verified_at' => $r->verified_at?->toIso8601String(),
            'applied_at' => $r->applied_at?->toIso8601String(),
            'created_at' => $r->created_at?->toIso8601String(),
        ]);
    }

    private function authorizeView(Request $request): void
    {
        $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_VIEW,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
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

    private function canRecord(Request $request): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }

        return $this->internalAuth->allowsAny($user, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_RECORD,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);
    }

    private function canVerify(Request $request): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }

        return $this->internalAuth->allowsAny($user, [
            PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY,
            PermissionCodes::INTERNAL_SUBSCRIPTION_BILLING_MANAGE,
        ]);
    }
}
