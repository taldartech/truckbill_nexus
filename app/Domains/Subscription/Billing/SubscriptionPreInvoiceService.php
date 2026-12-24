<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionPreInvoice;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Creates, finalizes, edits and cancels subscription pre-invoices.
 * Never initiates checkout or activates a subscription.
 */
final class SubscriptionPreInvoiceService
{
    public function __construct(
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
        private readonly PlatformBillingProfileService $billingProfiles = new PlatformBillingProfileService,
        private readonly SubscriptionPreInvoiceNumberingService $numbering = new SubscriptionPreInvoiceNumberingService,
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function quote(array $input, ?Company $company = null, ?string $customerStateId = null): array
    {
        $quoteInput = $this->quoteInput($input);
        $quote = $company !== null
            ? $this->purchase->quote($company, [...$quoteInput, 'skip_quote_persist' => true])
            : $this->purchase->quoteForProspect($quoteInput, $customerStateId);

        return $this->applyAuthorizedDiscount($quote, $input, $company, $customerStateId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(User $actor, array $input, bool $finalize = false): SubscriptionPreInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $input, $finalize): SubscriptionPreInvoice {
            $resolved = $this->resolveCustomer($input);
            $profile = $this->requireReceivingAccount((string) ($input['platform_billing_profile_id'] ?? ''));
            $preInvoiceDate = $this->businessDate((string) ($input['pre_invoice_date'] ?? ''), 'Pre-invoice date');
            $validUntil = filled($input['valid_until'] ?? null)
                ? $this->optionalDate((string) $input['valid_until'], 'Valid until')
                : null;
            $authorized = DecimalMath::of((string) ($input['authorized_discount_amount'] ?? '0'), 2);
            $remarks = $this->nullableTrim($input['remarks'] ?? null);
            if (DecimalMath::compare($authorized, '0', 2) > 0 && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('Remarks are required when applying an additional authorized discount.');
            }

            $quote = $this->quote($input, $resolved['company'], $resolved['state_id']);
            $this->assertPayableQuote($quote);

            $financialYear = $this->numbering->financialYear($preInvoiceDate);
            $number = $this->numbering->allocate($preInvoiceDate);
            $customerSnapshot = $this->customerSnapshot($resolved, $input);
            $supplierSnapshot = $profile->toImmutableSnapshot();
            $terms = $this->nullableTrim($input['terms'] ?? null) ?? ($supplierSnapshot['notes_terms'] ?? null);

            $preInvoice = SubscriptionPreInvoice::query()->create([
                'id' => (string) Str::uuid(),
                'pre_invoice_number' => $number,
                'financial_year' => $financialYear,
                'pre_invoice_date' => $preInvoiceDate->toDateString(),
                'valid_until' => $validUntil?->toDateString(),
                'status' => SubscriptionPreInvoice::STATUS_DRAFT,
                'email_status' => SubscriptionPreInvoice::EMAIL_NOT_SENT,
                'company_id' => $resolved['company']?->id,
                'lead_id' => $resolved['lead']?->id,
                'customer_name' => $customerSnapshot['legal_name'],
                'billing_address' => $customerSnapshot['registered_address'],
                'gstin' => $customerSnapshot['gstin'],
                'email' => $customerSnapshot['email'],
                'contact_number' => $customerSnapshot['contact_number'],
                'state_id' => $resolved['state_id'],
                'quote_input' => $this->quoteInput($input),
                'pricing_snapshot' => $quote,
                'customer_snapshot' => $customerSnapshot,
                'supplier_snapshot' => $supplierSnapshot,
                'billing_period' => (string) ($quote['tenure'] ?? ''),
                'plan_summary' => $this->planSummary($quote),
                ...$this->amountColumns($quote),
                'received_amount' => '0.00',
                'outstanding_amount' => DecimalMath::of((string) $quote['total_payable'], 2),
                'platform_billing_profile_id' => $profile->id,
                'terms' => is_string($terms) ? $terms : null,
                'remarks' => $remarks,
                'created_by_user_id' => $actor->id,
                'updated_by_user_id' => $actor->id,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: 'subscription_pre_invoice',
                subjectId: $preInvoice->id,
                remark: 'Subscription pre-invoice created',
                before: null,
                after: $preInvoice->toArray(),
            );

            if ($finalize) {
                return $this->finalizeLocked($actor, $preInvoice, $remarks);
            }

            return $preInvoice->fresh() ?? $preInvoice;
        }));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(User $actor, SubscriptionPreInvoice $preInvoice, array $input): SubscriptionPreInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $preInvoice, $input): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($preInvoice->id)->lockForUpdate()->firstOrFail();
            if (! $locked->canEditCommercials()) {
                throw new SubscriptionDomainException('This pre-invoice can no longer be edited.');
            }

            $remarks = $this->nullableTrim($input['remarks'] ?? $locked->remarks);
            if (! $locked->isDraft() && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('Remarks are required when changing a finalized pre-invoice.');
            }

            $resolved = $this->resolveCustomer([
                ...$input,
                'customer_company' => $input['customer_company'] ?? $locked->company_id,
                'crm_lead' => $input['crm_lead'] ?? $locked->lead_id,
            ]);
            $profile = $this->requireReceivingAccount((string) ($input['platform_billing_profile_id'] ?? $locked->platform_billing_profile_id));
            $preInvoiceDate = $this->businessDate((string) ($input['pre_invoice_date'] ?? $locked->pre_invoice_date->toDateString()), 'Pre-invoice date');
            $validUntil = array_key_exists('valid_until', $input)
                ? (filled($input['valid_until'] ?? null) ? $this->optionalDate((string) $input['valid_until'], 'Valid until') : null)
                : ($locked->valid_until !== null ? CarbonImmutable::parse($locked->valid_until->toDateString(), 'Asia/Kolkata') : null);
            $authorized = DecimalMath::of((string) ($input['authorized_discount_amount'] ?? $locked->authorized_discount_amount), 2);
            if (DecimalMath::compare($authorized, '0', 2) > 0 && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('Remarks are required when applying an additional authorized discount.');
            }

            $quote = $this->quote($input + ['authorized_discount_amount' => $authorized], $resolved['company'], $resolved['state_id']);
            $this->assertPayableQuote($quote);
            $customerSnapshot = $this->customerSnapshot($resolved, $input);
            $before = $locked->toArray();

            $locked->forceFill([
                'pre_invoice_date' => $preInvoiceDate->toDateString(),
                'valid_until' => $validUntil?->toDateString(),
                'company_id' => $resolved['company']?->id,
                'lead_id' => $resolved['lead']?->id,
                'customer_name' => $customerSnapshot['legal_name'],
                'billing_address' => $customerSnapshot['registered_address'],
                'gstin' => $customerSnapshot['gstin'],
                'email' => $customerSnapshot['email'],
                'contact_number' => $customerSnapshot['contact_number'],
                'state_id' => $resolved['state_id'],
                'quote_input' => $this->quoteInput($input + (array) $locked->quote_input),
                'pricing_snapshot' => $quote,
                'customer_snapshot' => $customerSnapshot,
                'supplier_snapshot' => $profile->toImmutableSnapshot(),
                'billing_period' => (string) ($quote['tenure'] ?? ''),
                'plan_summary' => $this->planSummary($quote),
                ...$this->amountColumns($quote),
                'outstanding_amount' => DecimalMath::of((string) $quote['total_payable'], 2),
                'platform_billing_profile_id' => $profile->id,
                'terms' => $this->nullableTrim($input['terms'] ?? $locked->terms),
                'remarks' => $remarks,
                'updated_by_user_id' => $actor->id,
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_pre_invoice',
                subjectId: $locked->id,
                remark: $remarks ?? 'Subscription pre-invoice updated',
                before: $before,
                after: $locked->fresh()?->toArray(),
            );

            return $locked->fresh() ?? $locked;
        }));
    }

    public function finalize(User $actor, SubscriptionPreInvoice $preInvoice, ?string $remarks = null): SubscriptionPreInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $preInvoice, $remarks): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($preInvoice->id)->lockForUpdate()->firstOrFail();

            return $this->finalizeLocked($actor, $locked, $remarks);
        }));
    }

    public function cancel(User $actor, SubscriptionPreInvoice $preInvoice, string $remark): SubscriptionPreInvoice
    {
        $this->assertInternal($actor);
        $remark = trim($remark);
        if (mb_strlen($remark) < 5) {
            throw new SubscriptionDomainException('A cancellation remark is required.');
        }

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $preInvoice, $remark): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($preInvoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                return $locked;
            }
            if ($locked->isActivated() || $locked->status === SubscriptionPreInvoice::STATUS_PAID) {
                throw new SubscriptionDomainException('Paid or activated pre-invoices cannot be cancelled.');
            }

            $before = $locked->toArray();
            $locked->forceFill([
                'status' => SubscriptionPreInvoice::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $actor->id,
                'cancellation_remark' => $remark,
                'updated_by_user_id' => $actor->id,
            ])->save();

            $this->audit->write(
                action: AuditAction::Cancelled,
                subjectType: 'subscription_pre_invoice',
                subjectId: $locked->id,
                remark: $remark,
                before: $before,
                after: $locked->fresh()?->toArray(),
                cancellationReason: $remark,
                cancellationAt: now(),
            );

            return $locked->fresh() ?? $locked;
        }));
    }

    public function linkCompany(User $actor, SubscriptionPreInvoice $preInvoice, Company $company): SubscriptionPreInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $preInvoice, $company): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($preInvoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                throw new SubscriptionDomainException('Cancelled pre-invoices cannot be linked to a company.');
            }
            if ($locked->company_id !== null && $locked->company_id !== $company->id) {
                throw new SubscriptionDomainException('This pre-invoice is already linked to another company.');
            }

            $before = $locked->toArray();
            $locked->forceFill([
                'company_id' => $company->id,
                'updated_by_user_id' => $actor->id,
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_pre_invoice',
                subjectId: $locked->id,
                remark: 'Pre-invoice linked to customer company '.$company->name,
                before: $before,
                after: $locked->fresh()?->toArray(),
            );

            return $locked->fresh() ?? $locked;
        }));
    }

    private function finalizeLocked(User $actor, SubscriptionPreInvoice $locked, ?string $remarks): SubscriptionPreInvoice
    {
        if ($locked->isCancelled()) {
            throw new SubscriptionDomainException('Cancelled pre-invoices cannot be finalized.');
        }
        if (! $locked->isDraft() && $locked->finalized_at !== null) {
            return $locked;
        }

        $profile = $this->requireReceivingAccount((string) $locked->platform_billing_profile_id);
        $company = $locked->company_id !== null
            ? Company::query()->whereKey($locked->company_id)->first()
            : null;
        $quote = $this->quote(
            [...(array) $locked->quote_input, 'authorized_discount_amount' => $locked->authorized_discount_amount],
            $company,
            $locked->state_id,
        );
        $this->assertPayableQuote($quote);

        $before = $locked->toArray();
        $locked->forceFill([
            'status' => SubscriptionPreInvoice::STATUS_AWAITING_PAYMENT,
            'pricing_snapshot' => $quote,
            'customer_snapshot' => $locked->customer_snapshot,
            'supplier_snapshot' => $profile->toImmutableSnapshot(),
            'billing_period' => (string) ($quote['tenure'] ?? $locked->billing_period),
            'plan_summary' => $this->planSummary($quote),
            ...$this->amountColumns($quote),
            'received_amount' => '0.00',
            'outstanding_amount' => DecimalMath::of((string) $quote['total_payable'], 2),
            'finalized_at' => now(),
            'remarks' => $this->nullableTrim($remarks) ?? $locked->remarks,
            'updated_by_user_id' => $actor->id,
        ])->save();

        $this->audit->write(
            action: AuditAction::Updated,
            subjectType: 'subscription_pre_invoice',
            subjectId: $locked->id,
            remark: 'Subscription pre-invoice finalized; pricing snapshot locked',
            before: $before,
            after: $locked->fresh()?->toArray(),
        );

        return $locked->fresh() ?? $locked;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{company: ?Company, lead: ?Lead, state_id: ?string}
     */
    public function resolveCustomer(array $input): array
    {
        $companyId = trim((string) ($input['customer_company'] ?? ''));
        $leadId = trim((string) ($input['crm_lead'] ?? ''));
        $company = $companyId !== '' ? Company::query()->whereKey($companyId)->first() : null;
        $lead = $leadId !== '' ? Lead::query()->whereKey($leadId)->first() : null;

        if ($companyId !== '' && $company === null) {
            throw new SubscriptionDomainException('Customer company was not found.');
        }
        if ($leadId !== '' && $lead === null) {
            throw new SubscriptionDomainException('CRM lead was not found.');
        }
        if ($company === null && $lead?->converted_company_id) {
            $company = Company::query()->whereKey($lead->converted_company_id)->first();
        }
        if ($company === null && $lead === null && trim((string) ($input['customer_name'] ?? '')) === '') {
            throw new SubscriptionDomainException('Select a customer company or CRM lead, or enter a prospective customer name.');
        }

        $stateId = filled($input['state_id'] ?? null) ? (string) $input['state_id'] : ($company?->state_id);
        if ($stateId === null && $lead !== null && filled($lead->state)) {
            $matched = State::query()
                ->whereRaw('LOWER(name) = ?', [strtolower((string) $lead->state)])
                ->orWhereRaw('LOWER(code) = ?', [strtolower((string) $lead->state)])
                ->first();
            $stateId = $matched?->id;
        }

        return [
            'company' => $company,
            'lead' => $lead,
            'state_id' => $stateId,
        ];
    }

    /**
     * @param  array<string, mixed>  $quote
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function applyAuthorizedDiscount(
        array $quote,
        array $input,
        ?Company $company,
        ?string $customerStateId,
    ): array {
        $authorized = DecimalMath::of((string) ($input['authorized_discount_amount'] ?? '0'), 2);
        if (DecimalMath::compare($authorized, '0', 2) <= 0) {
            $quote['authorized_discount_amount'] = '0.00';

            return $quote;
        }

        $taxable = DecimalMath::of((string) ($quote['taxable_amount'] ?? '0'), 2);
        if (DecimalMath::compare($authorized, $taxable, 2) >= 0) {
            throw new SubscriptionDomainException('Additional authorized discount must be less than the taxable amount.');
        }

        $newTaxable = DecimalMath::sub($taxable, $authorized, 2);
        $taxCompany = $company ?? new Company;
        if ($company === null && $customerStateId !== null) {
            $taxCompany->state_id = $customerStateId;
        }
        $tax = $this->billingProfiles->computeTaxForCompany($taxCompany, $newTaxable);
        $discount = DecimalMath::add(DecimalMath::of((string) ($quote['discount_amount'] ?? '0'), 2), $authorized, 2);

        $quote['authorized_discount_amount'] = $authorized;
        $quote['discount_amount'] = $discount;
        $quote['taxable_amount'] = $newTaxable;
        $quote['gst'] = $tax;
        $quote['total_payable'] = $tax['grand_total'];
        $quote['billing_profile_configured'] = (bool) $tax['configured'];

        return $quote;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function quoteInput(array $input): array
    {
        return [
            'plan_ids' => array_values(array_map('strval', $input['plan_ids'] ?? [])),
            'addon_ids' => array_values(array_map('strval', $input['addon_ids'] ?? [])),
            'addon_quantities' => is_array($input['addon_quantities'] ?? null) ? $input['addon_quantities'] : [],
            'tenure' => $input['tenure'] ?? ($input['billing_period'] ?? null),
            'mode' => $input['mode'] ?? null,
            'promo_code' => $input['promo_code'] ?? null,
        ];
    }

    /**
     * @param  array{company: ?Company, lead: ?Lead, state_id: ?string}  $resolved
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function customerSnapshot(array $resolved, array $input): array
    {
        $company = $resolved['company'];
        $lead = $resolved['lead'];
        if ($company !== null) {
            $base = $this->billingProfiles->customerSnapshot($company);
        } else {
            $base = [
                'company_id' => null,
                'legal_name' => $lead !== null ? ($lead->company_name ?: $lead->contact_name) : '',
                'registered_address' => $lead !== null ? trim(implode(', ', array_filter([$lead->city, $lead->state]))) : '',
                'state' => $lead?->state,
                'state_code' => null,
                'city' => $lead?->city,
                'pin_code' => null,
                'gstin' => null,
                'pan' => null,
                'contact_person' => $lead?->contact_name,
                'contact_number' => $lead?->mobile,
                'email' => $lead?->email,
                'gst_registration_type' => null,
            ];
        }

        $name = $this->nullableTrim($input['customer_name'] ?? null) ?? (string) ($base['legal_name'] ?? '');
        if ($name === '') {
            throw new SubscriptionDomainException('Customer / company name is required.');
        }

        return [
            ...$base,
            'legal_name' => $name,
            'registered_address' => $this->nullableTrim($input['billing_address'] ?? null) ?? ($base['registered_address'] ?? null),
            'gstin' => $this->nullableTrim($input['gstin'] ?? null) ?? ($base['gstin'] ?? null),
            'email' => $this->nullableTrim($input['email'] ?? null) ?? ($base['email'] ?? null),
            'contact_number' => $this->nullableTrim($input['contact_number'] ?? null) ?? ($base['contact_number'] ?? null),
            'contact_person' => $this->nullableTrim($input['contact_person'] ?? null) ?? ($base['contact_person'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function assertPayableQuote(array $quote): void
    {
        if (! ($quote['payable'] ?? false) || DecimalMath::compare((string) ($quote['total_payable'] ?? '0'), '0', 2) <= 0) {
            throw new SubscriptionDomainException((string) ($quote['validation_message'] ?? 'Select modules or add-ons with a positive payable total to continue.'));
        }
        if (! (bool) ($quote['billing_profile_configured'] ?? false)) {
            throw new SubscriptionDomainException('Subscription GST configuration is incomplete. Configure the Platform Billing Profile GSTIN and Subscription Tax Rate before issuing a pre-invoice.');
        }
    }

    /**
     * @param  array<string, mixed>  $quote
     * @return array<string, string>
     */
    private function amountColumns(array $quote): array
    {
        $gst = is_array($quote['gst'] ?? null) ? $quote['gst'] : [];

        return [
            'subtotal_amount' => DecimalMath::of((string) ($quote['subtotal_amount'] ?? '0'), 2),
            'discount_amount' => DecimalMath::of((string) ($quote['discount_amount'] ?? '0'), 2),
            'authorized_discount_amount' => DecimalMath::of((string) ($quote['authorized_discount_amount'] ?? '0'), 2),
            'taxable_amount' => DecimalMath::of((string) ($quote['taxable_amount'] ?? '0'), 2),
            'gst_rate_percent' => DecimalMath::of((string) ($gst['gst_rate_percent'] ?? '0'), 2),
            'cgst_amount' => DecimalMath::of((string) ($gst['cgst_amount'] ?? '0'), 2),
            'sgst_amount' => DecimalMath::of((string) ($gst['sgst_amount'] ?? '0'), 2),
            'igst_amount' => DecimalMath::of((string) ($gst['igst_amount'] ?? '0'), 2),
            'total_tax_amount' => DecimalMath::of((string) ($gst['total_tax_amount'] ?? '0'), 2),
            'total_amount' => DecimalMath::of((string) ($quote['total_payable'] ?? '0'), 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function planSummary(array $quote): string
    {
        $names = [];
        foreach (($quote['line_items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? $item['description'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode(', ', array_unique($names));
    }

    private function requireReceivingAccount(string $profileId): PlatformBillingProfile
    {
        $profile = PlatformBillingProfile::query()->whereKey($profileId)->first();
        if ($profile === null || ! $profile->is_active) {
            throw new SubscriptionDomainException('Select an active TruckBill receiving bank account.');
        }

        return $profile;
    }

    private function businessDate(string $value, string $label): CarbonImmutable
    {
        $raw = trim($value);
        if ($raw === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            throw new SubscriptionDomainException($label.' must be a valid YYYY-MM-DD date.');
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw, 'Asia/Kolkata');
        if (! $date instanceof CarbonImmutable || $date->toDateString() !== $raw) {
            throw new SubscriptionDomainException($label.' must be a valid YYYY-MM-DD date.');
        }

        return $date->startOfDay();
    }

    private function optionalDate(string $value, string $label): CarbonImmutable
    {
        return $this->businessDate($value, $label);
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function assertInternal(User $actor): void
    {
        if (! $actor->isInternal() && ! $actor->isSuperAdmin()) {
            throw new SubscriptionDomainException('Only Internal Team members may manage subscription pre-invoices.');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: null,
            branchId: null,
            ownerId: null,
            isInternal: true,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
