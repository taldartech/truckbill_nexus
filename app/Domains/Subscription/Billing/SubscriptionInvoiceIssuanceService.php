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
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Creates invoice-first subscription tax invoices in the existing invoice register.
 * Generating an invoice never activates paid access.
 */
final class SubscriptionInvoiceIssuanceService
{
    public function __construct(
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
        private readonly PlatformBillingProfileService $billingProfiles = new PlatformBillingProfileService,
        private readonly SubscriptionInvoiceService $invoices = new SubscriptionInvoiceService,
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
        $invoiceDate = $this->optionalBusinessDate((string) ($input['invoice_date'] ?? $input['pre_invoice_date'] ?? ''));
        if ($invoiceDate !== null) {
            $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
            $quoteInput['as_of_date'] = $invoiceDate->toDateString();
            $quoteInput['historical_as_of'] = $invoiceDate->lt($today);
            $quoteInput['skip_quote_persist'] = true;
        }

        $quote = $company !== null
            ? $this->purchase->quote($company, [...$quoteInput, 'skip_quote_persist' => true])
            : $this->purchase->quoteForProspect($quoteInput, $customerStateId);

        return $this->applyAuthorizedDiscount($quote, $input, $company, $customerStateId);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(User $actor, array $input): SubscriptionInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($input): SubscriptionInvoice {
            $resolved = $this->resolveCustomer($input);
            $profile = $this->requireReceivingAccount((string) ($input['platform_billing_profile_id'] ?? ''));
            $invoiceDate = $this->businessDate((string) ($input['invoice_date'] ?? $input['pre_invoice_date'] ?? ''), 'Invoice date');
            $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
            if ($invoiceDate->greaterThan($today)) {
                throw new SubscriptionDomainException('Invoice date cannot be in the future.');
            }
            $remarks = $this->nullableTrim($input['remarks'] ?? null);
            if ($invoiceDate->lt($today) && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('A remark is required when creating a backdated subscription invoice.');
            }

            $authorized = DecimalMath::of((string) ($input['authorized_discount_amount'] ?? '0'), 2);
            if (DecimalMath::compare($authorized, '0', 2) > 0 && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('Remarks are required when applying an additional authorized discount.');
            }

            $quote = $this->quote($input, $resolved['company'], $resolved['state_id']);
            $this->assertPayableQuote($quote);
            $this->assertContractDates($quote, $invoiceDate);
            $this->assertNoOverlappingOpenInvoice($resolved['company'], $resolved['lead'], $quote);

            $customerSnapshot = $this->customerSnapshot($resolved, $input);
            $gst = is_array($quote['gst'] ?? null) ? $quote['gst'] : [];
            $amount = DecimalMath::of((string) $quote['total_payable'], 2);
            $financialYear = $this->invoices->financialYear($invoiceDate);
            $periodStart = filled($quote['service_period_start'] ?? null)
                ? CarbonImmutable::parse((string) $quote['service_period_start'], 'Asia/Kolkata')->toDateString()
                : $invoiceDate->toDateString();
            $periodEnd = filled($quote['service_period_end'] ?? null)
                ? CarbonImmutable::parse((string) $quote['service_period_end'], 'Asia/Kolkata')->toDateString()
                : null;

            $invoice = SubscriptionInvoice::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $resolved['company']?->id,
                'lead_id' => $resolved['lead']?->id,
                'payment_intent_id' => null,
                'company_subscription_id' => null,
                'billing_profile_id' => $profile->id,
                'status' => SubscriptionInvoice::STATUS_PENDING_APPROVAL,
                'document_type' => 'tax_invoice',
                'financial_year' => $financialYear,
                'invoice_date' => $invoiceDate->toDateString(),
                'service_period_start' => $periodStart,
                'service_period_end' => $periodEnd,
                'purchase_type' => (string) ($quote['purchase_type'] ?? $quote['mode'] ?? 'initial'),
                'collection_mode' => SubscriptionInvoice::COLLECTION_INVOICE_FIRST,
                'payment_status' => SubscriptionInvoice::PAYMENT_UNPAID,
                'sac_code' => (string) config('subscription.billing.default_sac_code', '998315'),
                ...$this->amountColumns($quote),
                'received_amount' => '0.00',
                'outstanding_amount' => $amount,
                'currency' => 'INR',
                'line_items' => is_array($quote['line_items'] ?? null) ? array_values($quote['line_items']) : [],
                'supplier_snapshot' => $profile->toImmutableSnapshot(),
                'customer_snapshot' => $customerSnapshot,
                'pricing_snapshot' => $quote,
                'quote_input' => $this->quoteInput($input),
                'place_of_supply_state' => $gst['place_of_supply_state'] ?? null,
                'place_of_supply_code' => $gst['place_of_supply_code'] ?? null,
                'is_inter_state' => (bool) ($gst['is_inter_state'] ?? false),
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: 'subscription_invoice',
                subjectId: $invoice->id,
                remark: $invoiceDate->lt($today)
                    ? 'Invoice-first subscription tax invoice created for a backdated period: '.$remarks
                    : 'Invoice-first subscription tax invoice created pending approval',
                before: null,
                after: $invoice->toArray(),
            );

            return $invoice->fresh() ?? $invoice;
        }));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(User $actor, SubscriptionInvoice $invoice, array $input): SubscriptionInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($invoice, $input): SubscriptionInvoice {
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isInvoiceFirst() || ! $locked->canEditCommercials()) {
                throw new SubscriptionDomainException('This invoice can no longer be edited.');
            }

            $remarks = $this->nullableTrim($input['remarks'] ?? null);
            $resolved = $this->resolveCustomer([
                ...$input,
                'customer_company' => $input['customer_company'] ?? $locked->company_id,
                'crm_lead' => $input['crm_lead'] ?? $locked->lead_id,
            ]);
            $profile = $this->requireReceivingAccount((string) ($input['platform_billing_profile_id'] ?? $locked->billing_profile_id));
            $invoiceDate = $this->businessDate(
                (string) ($input['invoice_date'] ?? $locked->invoice_date?->toDateString() ?? ''),
                'Invoice date',
            );
            $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
            if ($invoiceDate->greaterThan($today)) {
                throw new SubscriptionDomainException('Invoice date cannot be in the future.');
            }
            if ($invoiceDate->lt($today) && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('A remark is required when creating a backdated subscription invoice.');
            }

            $authorized = DecimalMath::of((string) ($input['authorized_discount_amount'] ?? $locked->authorized_discount_amount), 2);
            if (DecimalMath::compare($authorized, '0', 2) > 0 && ($remarks === null || mb_strlen($remarks) < 5)) {
                throw new SubscriptionDomainException('Remarks are required when applying an additional authorized discount.');
            }

            $quote = $this->quote($input + ['authorized_discount_amount' => $authorized, 'invoice_date' => $invoiceDate->toDateString()], $resolved['company'], $resolved['state_id']);
            $this->assertPayableQuote($quote);
            $this->assertContractDates($quote, $invoiceDate);
            $this->assertNoOverlappingOpenInvoice($resolved['company'], $resolved['lead'], $quote, $locked->id);
            $customerSnapshot = $this->customerSnapshot($resolved, $input);
            $gst = is_array($quote['gst'] ?? null) ? $quote['gst'] : [];
            $before = $locked->toArray();
            $amount = DecimalMath::of((string) $quote['total_payable'], 2);

            $locked->forceFill([
                'invoice_date' => $invoiceDate->toDateString(),
                'financial_year' => $this->invoices->financialYear($invoiceDate),
                'company_id' => $resolved['company']?->id,
                'lead_id' => $resolved['lead']?->id,
                'billing_profile_id' => $profile->id,
                'service_period_start' => $quote['service_period_start'] ?? $invoiceDate->toDateString(),
                'service_period_end' => $quote['service_period_end'] ?? null,
                'purchase_type' => (string) ($quote['purchase_type'] ?? $quote['mode'] ?? 'initial'),
                'quote_input' => $this->quoteInput($input + (array) $locked->quote_input),
                'pricing_snapshot' => $quote,
                'customer_snapshot' => $customerSnapshot,
                'supplier_snapshot' => $profile->toImmutableSnapshot(),
                ...$this->amountColumns($quote),
                'outstanding_amount' => $amount,
                'place_of_supply_state' => $gst['place_of_supply_state'] ?? null,
                'place_of_supply_code' => $gst['place_of_supply_code'] ?? null,
                'is_inter_state' => (bool) ($gst['is_inter_state'] ?? false),
                'line_items' => is_array($quote['line_items'] ?? null) ? array_values($quote['line_items']) : [],
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_invoice',
                subjectId: $locked->id,
                remark: $remarks ?? 'Pending invoice-first subscription invoice updated',
                before: $before,
                after: $locked->fresh()?->toArray(),
            );

            return $locked->fresh() ?? $locked;
        }));
    }

    public function cancel(User $actor, SubscriptionInvoice $invoice, string $remark): SubscriptionInvoice
    {
        $this->assertInternal($actor);
        $remark = trim($remark);
        if (mb_strlen($remark) < 5) {
            throw new SubscriptionDomainException('A cancellation remark is required.');
        }

        return $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($actor, $invoice, $remark): SubscriptionInvoice {
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                return $locked;
            }
            if ($locked->isApprovedForCustomer()) {
                throw new SubscriptionDomainException('Approved invoices cannot be cancelled. Issue a Credit Note instead.');
            }
            if ($locked->isActivated() || $locked->payment_status === SubscriptionInvoice::PAYMENT_PAID) {
                throw new SubscriptionDomainException('Paid or activated invoices cannot be cancelled.');
            }

            $before = $locked->toArray();
            $locked->forceFill([
                'status' => SubscriptionInvoice::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by_user_id' => $actor->id,
                'cancellation_remark' => $remark,
            ])->save();

            $this->audit->write(
                action: AuditAction::Cancelled,
                subjectType: 'subscription_invoice',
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

    public function linkCompany(User $actor, SubscriptionInvoice $invoice, Company $company): SubscriptionInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($invoice, $company): SubscriptionInvoice {
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->isCancelled()) {
                throw new SubscriptionDomainException('Cancelled invoices cannot be linked to a company.');
            }
            if ($locked->company_id !== null && $locked->company_id !== $company->id) {
                throw new SubscriptionDomainException('This invoice is already linked to another company.');
            }

            $before = $locked->toArray();
            $locked->forceFill(['company_id' => $company->id])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_invoice',
                subjectId: $locked->id,
                remark: 'Invoice linked to customer company '.$company->name,
                before: $before,
                after: $locked->fresh()?->toArray(),
            );

            return $locked->fresh() ?? $locked;
        }));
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
     * @param  array<string, mixed>  $quote
     */
    private function assertNoOverlappingOpenInvoice(
        ?Company $company,
        ?Lead $lead,
        array $quote,
        ?string $ignoreInvoiceId = null,
    ): void {
        $start = filled($quote['service_period_start'] ?? null) ? (string) $quote['service_period_start'] : null;
        $end = filled($quote['service_period_end'] ?? null) ? (string) $quote['service_period_end'] : null;
        if ($start === null || $end === null || ($company === null && $lead === null)) {
            return;
        }

        $overlap = SubscriptionInvoice::query()
            ->where('document_type', 'tax_invoice')
            ->where('collection_mode', SubscriptionInvoice::COLLECTION_INVOICE_FIRST)
            ->where('status', '!=', SubscriptionInvoice::STATUS_CANCELLED)
            ->whereNull('cancelled_at')
            ->whereNull('activated_at')
            ->whereNotNull('service_period_start')
            ->whereNotNull('service_period_end')
            ->whereDate('service_period_start', '<=', $end)
            ->whereDate('service_period_end', '>=', $start)
            ->when($ignoreInvoiceId !== null, fn ($query) => $query->where('id', '!=', $ignoreInvoiceId))
            ->where(function ($query) use ($company, $lead): void {
                if ($company !== null) {
                    $query->where('company_id', $company->id);
                }
                if ($lead !== null) {
                    $company !== null
                        ? $query->orWhere('lead_id', $lead->id)
                        : $query->where('lead_id', $lead->id);
                }
            })
            ->exists();

        if ($overlap) {
            throw new SubscriptionDomainException(
                'An open tax invoice already covers this subscription period. Collect payment against that invoice or cancel the draft before issuing another.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function assertContractDates(array $quote, CarbonImmutable $invoiceDate): void
    {
        $mode = (string) ($quote['mode'] ?? $quote['purchase_type'] ?? 'initial');
        $start = filled($quote['service_period_start'] ?? null)
            ? CarbonImmutable::parse((string) $quote['service_period_start'], 'Asia/Kolkata')->toDateString()
            : null;
        if (in_array($mode, ['initial', 'subscription_activation'], true) && $start !== null && $start !== $invoiceDate->toDateString()) {
            throw new SubscriptionDomainException('The invoice date must match the subscription start date. Choose an invoice date that keeps the contracted period consistent.');
        }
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
            throw new SubscriptionDomainException('Subscription GST configuration is incomplete. Configure the Platform Billing Profile GSTIN and Subscription Tax Rate before issuing an invoice.');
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
            'amount' => DecimalMath::of((string) ($quote['total_payable'] ?? '0'), 2),
        ];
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

    private function optionalBusinessDate(string $value): ?CarbonImmutable
    {
        $raw = trim($value);
        if ($raw === '') {
            return null;
        }

        return $this->businessDate($raw, 'Invoice date');
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function assertInternal(User $actor): void
    {
        if (! $actor->isInternal() && ! $actor->isSuperAdmin()) {
            throw new SubscriptionDomainException('Only Internal Team members may manage subscription invoices.');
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
