<?php

namespace App\Domains\Crm;

use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\DirectPaymentReceipt;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * CRM lead workspace payloads: company, subscription, and billing summaries for Internal CRM.
 */
final class CrmLeadWorkspacePresenter
{
    public function __construct(
        private readonly SubscriptionStatusEvaluator $subscriptions = new SubscriptionStatusEvaluator,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
    ) {}

    /**
     * @param  Collection<int, Company>  $companies
     * @return array<string, array{
     *     subscription_status: string,
     *     subscription_plan: string|null,
     *     renewal_date: string|null,
     *     display_date_label: string|null,
     *     display_date: string|null
     * }>
     */
    public function indexSubscriptionSummariesByCompanyId(Collection $companies): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        $batch = $this->subscriptions->evaluateBatch($companies);
        $summaries = [];

        foreach ($companies as $company) {
            $entry = $batch[$company->id] ?? null;
            $lifecycle = $entry['lifecycle'] ?? $this->subscriptions->evaluate($company);
            /** @var CompanySubscription|null $active */
            $active = $entry['active_subscription'] ?? null;

            $summaries[$company->id] = [
                'subscription_status' => $lifecycle['status']->value,
                'subscription_plan' => $this->planLabelFromSubscription($active),
                'renewal_date' => $lifecycle['display_date'] ?? $active?->common_renewal_date?->toDateString(),
                'display_date_label' => $lifecycle['display_date_label'] ?? null,
                'display_date' => $lifecycle['display_date'] ?? null,
            ];
        }

        return $summaries;
    }

    /**
     * @return list<string>
     */
    public function companyIdsMatchingSubscriptionFilter(string $filter): array
    {
        if ($filter === '' || $filter === 'all') {
            return [];
        }

        $status = SubscriptionLifecycleStatus::tryFrom($filter);
        if ($status === null) {
            return [];
        }

        $companyIds = Company::query()
            ->whereIn(
                'id',
                Lead::query()
                    ->whereNotNull('converted_company_id')
                    ->select('converted_company_id'),
            )
            ->whereNull('deleted_at')
            ->get();

        if ($companyIds->isEmpty()) {
            return [];
        }

        $batch = $this->subscriptions->evaluateBatch($companyIds);

        return array_values($companyIds
            ->filter(function (Company $company) use ($batch, $status): bool {
                $lifecycle = $batch[$company->id]['lifecycle'] ?? $this->subscriptions->evaluate($company);

                return $lifecycle['status'] === $status;
            })
            ->pluck('id')
            ->all());
    }

    /**
     * @return array{
     *     owner: array{id: int, name: string, email: string}|null,
     *     companies: list<array<string, mixed>>,
     *     has_workspace: bool
     * }
     */
    public function ownerAndCompaniesPayload(Lead $lead, bool $canRecordDirectPayment): array
    {
        $owner = $this->resolveOwner($lead);
        if ($owner === null) {
            return [
                'owner' => null,
                'companies' => [],
                'has_workspace' => false,
            ];
        }

        $companies = Company::query()
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();

        if ($companies->isEmpty()) {
            return [
                'owner' => [
                    'id' => $owner->id,
                    'name' => $owner->name,
                    'email' => $owner->email,
                ],
                'companies' => [],
                'has_workspace' => false,
            ];
        }

        $batch = $this->subscriptions->evaluateBatch($companies);
        $convertedCompanyId = $lead->converted_company_id;
        $companyIds = $companies->pluck('id')->all();

        $recentByCompany = CompanySubscription::query()
            ->whereIn('company_id', $companyIds)
            ->whereNull('deleted_at')
            ->with('items')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('company_id');

        $rows = [];
        foreach ($companies as $company) {
            $entry = $batch[$company->id] ?? null;
            $lifecycle = $entry['lifecycle'] ?? $this->subscriptions->evaluate($company);
            /** @var CompanySubscription|null $active */
            $active = $entry['active_subscription'] ?? null;
            $capability = $this->capabilities->resolve($company);

            /** @var Collection<int, CompanySubscription> $subscriptions */
            $subscriptions = $recentByCompany->get($company->id, collect())->take(5);

            $rows[] = [
                'id' => $company->id,
                'name' => $company->name,
                'gstin' => $company->gstin,
                'pan' => $company->pan,
                'is_active' => $company->isActive(),
                'is_converted_from_lead' => $convertedCompanyId !== null && $convertedCompanyId === $company->id,
                'admin_company_url' => route('admin.companies.show', $company),
                'direct_payment_url' => $canRecordDirectPayment
                    ? route('admin.direct-payments.create', [
                        'customer_company' => $company->id,
                        'crm_lead' => $lead->id,
                    ])
                    : null,
                'lifecycle_status' => $lifecycle['status']->value,
                'trial_ends_at' => $lifecycle['status'] === SubscriptionLifecycleStatus::Trial
                    ? $lifecycle['trial_ends_at']
                    : null,
                'paid_through_date' => $lifecycle['paid_through_date'],
                'plan_summary' => $this->planLabelFromSubscription($active),
                'renewal_date' => $lifecycle['display_date'] ?? $active?->common_renewal_date?->toDateString(),
                'display_date_label' => $lifecycle['display_date_label'] ?? null,
                'display_date' => $lifecycle['display_date'] ?? null,
                'active_subscription' => $active === null ? null : [
                    'id' => $active->id,
                    'status' => $active->status,
                    'tenure' => $active->tenure,
                    'activated_at' => $active->activated_at?->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
                    'common_renewal_date' => $active->common_renewal_date?->toDateString(),
                    'items' => $active->items->map(fn ($item): array => [
                        'item_type' => $item->item_type,
                        'module' => $item->module,
                        'code' => $item->code,
                        'name' => $item->name,
                        'quantity' => (int) ($item->quantity ?? 1),
                    ])->values()->all(),
                ],
                'recent_subscriptions' => $subscriptions->map(fn (CompanySubscription $subscription): array => [
                    'id' => $subscription->id,
                    'status' => $subscription->status,
                    'tenure' => $subscription->tenure,
                    'plan_summary' => $this->planLabelFromSubscription($subscription),
                    'common_renewal_date' => $subscription->common_renewal_date?->toDateString(),
                ])->values()->all(),
                'entitlements' => [
                    'active_modules' => $capability['active_modules'],
                    'mutations_allowed' => $capability['mutations_allowed'],
                ],
            ];
        }

        return [
            'owner' => [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
            ],
            'companies' => $rows,
            'has_workspace' => true,
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @return array{
     *     payments: list<array<string, mixed>>,
     *     invoices: list<array<string, mixed>>
     * }
     */
    public function paymentAndInvoiceSummary(array $companyIds, Lead $lead): array
    {
        $payments = DirectPaymentReceipt::query()
            ->with(['company:id,name'])
            ->when(
                $companyIds !== [],
                fn ($query) => $query->where(function ($builder) use ($companyIds, $lead): void {
                    $builder->whereIn('company_id', $companyIds);
                    if ($lead->id !== '') {
                        $builder->orWhere('lead_id', $lead->id);
                    }
                }),
                fn ($query) => $query->where('lead_id', $lead->id),
            )
            ->orderByDesc('payment_date')
            ->limit(10)
            ->get()
            ->map(fn (DirectPaymentReceipt $receipt): array => [
                'id' => $receipt->id,
                'company_name' => $receipt->company?->name,
                'payment_date' => $receipt->payment_date->toDateString(),
                'payment_mode' => $receipt->payment_mode,
                'amount_received' => (string) $receipt->amount_received,
                'verification_status' => $receipt->verification_status,
                'show_url' => route('admin.direct-payments.show', $receipt),
            ])
            ->values()
            ->all();

        $invoices = $companyIds === []
            ? []
            : SubscriptionInvoice::query()
                ->with('company:id,name')
                ->whereIn('company_id', $companyIds)
                ->orderByDesc('created_at')
                ->limit(10)
                ->get(['id', 'company_id', 'status', 'invoice_number', 'approved_number', 'proposed_number', 'amount', 'currency', 'invoice_date', 'created_at'])
                ->map(fn (SubscriptionInvoice $invoice): array => [
                    'id' => $invoice->id,
                    'company_name' => $invoice->company?->name,
                    'status' => $invoice->status,
                    'invoice_number' => $invoice->invoice_number ?? $invoice->approved_number ?? $invoice->proposed_number,
                    'amount' => (string) $invoice->amount,
                    'currency' => $invoice->currency,
                    'invoice_date' => $invoice->invoice_date?->toDateString(),
                    'show_url' => route('admin.subscription-invoices.show', $invoice),
                ])
                ->values()
                ->all();

        $invoiceFirst = SubscriptionInvoice::query()
            ->with(['company:id,name', 'subscription:id,status'])
            ->where('collection_mode', SubscriptionInvoice::COLLECTION_INVOICE_FIRST)
            ->where(function ($query) use ($companyIds, $lead): void {
                $query->where('lead_id', $lead->id);
                if ($companyIds !== []) {
                    $query->orWhereIn('company_id', $companyIds);
                }
            })
            ->orderByDesc('invoice_date')
            ->limit(10)
            ->get()
            ->map(function (SubscriptionInvoice $invoice): array {
                $customer = is_array($invoice->customer_snapshot) ? $invoice->customer_snapshot : [];
                $companyName = $invoice->company instanceof Company
                    ? (string) $invoice->company->name
                    : '';

                return [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number ?? $invoice->approved_number,
                    'invoice_date' => $invoice->invoice_date?->toDateString(),
                    'customer_name' => (string) ($customer['legal_name'] ?? $companyName),
                    'status' => $invoice->status,
                    'payment_status' => $invoice->payment_status,
                    'total_amount' => (string) $invoice->amount,
                    'received_amount' => (string) $invoice->received_amount,
                    'outstanding_amount' => (string) $invoice->outstanding_amount,
                    'subscription_status' => $invoice->subscription?->status,
                    'show_url' => route('admin.subscription-invoices.show', $invoice),
                ];
            })
            ->values()
            ->all();

        return [
            'payments' => array_values($payments),
            'invoices' => array_values($invoices),
            'invoice_first' => $invoiceFirst,
        ];
    }

    private function resolveOwner(Lead $lead): ?User
    {
        if ($lead->relationLoaded('convertedUser') && $lead->getRelation('convertedUser') instanceof User) {
            return $lead->getRelation('convertedUser');
        }

        if ($lead->converted_user_id !== null) {
            return User::query()->whereKey($lead->converted_user_id)->first(['id', 'name', 'email']);
        }

        if ($lead->relationLoaded('convertedCompany') && $lead->convertedCompany !== null) {
            $company = $lead->convertedCompany;
            if (! $company->relationLoaded('owner')) {
                $company->load('owner:id,name,email');
            }

            return $company->owner;
        }

        if ($lead->converted_company_id !== null) {
            $company = Company::query()
                ->with('owner:id,name,email')
                ->find($lead->converted_company_id);

            return $company?->owner;
        }

        return null;
    }

    private function planLabelFromSubscription(?CompanySubscription $subscription): ?string
    {
        if ($subscription === null) {
            return null;
        }

        if (! $subscription->relationLoaded('items')) {
            $subscription->load('items');
        }

        $plans = $subscription->items
            ->filter(fn ($item): bool => $item->item_type === 'plan' || $item->plan_id !== null)
            ->pluck('name')
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->unique()
            ->values();

        if ($plans->isEmpty()) {
            $modules = $subscription->items
                ->pluck('module')
                ->filter(fn (mixed $module): bool => is_string($module) && $module !== '')
                ->unique()
                ->values();

            return $modules->isEmpty() ? null : $modules->implode(', ');
        }

        return $plans->implode(', ');
    }
}
