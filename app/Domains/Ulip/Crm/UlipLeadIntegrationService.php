<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Crm;

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadAccess;
use App\Domains\Crm\LeadService;
use App\Domains\Ulip\Admin\UlipAdminContextFactory;
use App\Domains\Ulip\DTOs\UlipResult;
use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\UlipService;
use App\Models\Crm\Lead;
use App\Models\User;

final class UlipLeadIntegrationService
{
    public function __construct(
        private readonly UlipCrmGate $gate,
        private readonly UlipService $ulip,
        private readonly UlipAdminContextFactory $contextFactory,
        private readonly LeadService $leads,
        private readonly LeadAccess $leadAccess = new LeadAccess,
    ) {}

    public function findActiveLeadByCin(string $cin): ?Lead
    {
        $normalized = CinNormalizer::normalize($cin);
        if ($normalized === null) {
            return null;
        }

        return Lead::query()
            ->whereRaw('lower(cin) = ?', [strtolower($normalized)])
            ->first();
    }

    /**
     * @param  array{confirm: bool, cin: string, company_name?: string|null}  $payload
     * @return array{lead: Lead, created: bool, redirect_message: string}
     */
    public function addToLeadFromMca(User $actor, array $payload): array
    {
        $this->gate->assertProductionCrmAllowed();

        if (! $payload['confirm']) {
            throw new CrmDomainException('Confirm add to lead before creating or opening a CRM lead.');
        }

        $cin = CinNormalizer::normalize($payload['cin']);
        if ($cin === null || ! CinNormalizer::isValid($cin)) {
            throw new CrmDomainException('A valid CIN is required.');
        }

        $existing = $this->findActiveLeadByCin($cin);
        if ($existing !== null) {
            if (! $this->leadAccess->canView($actor, $existing)) {
                throw new CrmDomainException('A lead with this CIN already exists.');
            }

            return [
                'lead' => $existing,
                'created' => false,
                'redirect_message' => 'An existing lead with this CIN was opened.',
            ];
        }

        $companyName = trim((string) ($payload['company_name'] ?? ''));
        if ($companyName === '') {
            throw new CrmDomainException('Company name from MCA is required to create a lead.');
        }

        $lead = $this->leads->create($actor, [
            'contact_name' => $companyName,
            'company_name' => $companyName,
            'cin' => $cin,
            'source' => LeadSource::UlipMca,
            'source_channel' => 'ULIP-MCA',
            'interested_product' => InterestedProduct::Broker,
            'remarks' => 'Lead created from ULIP MCA company search.',
        ]);

        return [
            'lead' => $lead,
            'created' => true,
            'redirect_message' => 'Lead created from MCA company data.',
        ];
    }

    public function verifyLeadCin(User $actor, Lead $lead, ?string $cinOverride = null): UlipResult
    {
        $cin = CinNormalizer::normalize($cinOverride ?? $lead->cin);
        if ($cin === null || ! CinNormalizer::isValid($cin)) {
            throw new CrmDomainException('Enter a valid CIN on the lead or in the verification form.');
        }

        $context = $this->contextFactory->forCrm($actor, $lead->id);

        return $this->ulip->mca03($context, $cin);
    }

    /**
     * @param  list<string>  $fields
     */
    public function applyVerifiedFields(User $actor, Lead $lead, array $fields, UlipResult $mcaResult): Lead
    {
        $this->gate->assertProductionCrmAllowed();

        if (! $mcaResult->isSuccessful()) {
            throw new CrmDomainException('MCA verification must succeed before applying field updates.');
        }

        $company = is_array($mcaResult->data['company'] ?? null) ? $mcaResult->data['company'] : null;
        if ($company === null) {
            throw new CrmDomainException('No company data available from MCA to apply.');
        }

        $allowed = array_flip(['company_name', 'city', 'state', 'cin']);
        $updates = [];
        foreach ($fields as $field) {
            if (! isset($allowed[$field])) {
                continue;
            }
            match ($field) {
                'company_name' => $updates['company_name'] = $company['COMPANY_NAME'] ?? $company['company_name'] ?? null,
                'city' => $updates['city'] = $company['REGISTERED_CITY'] ?? $company['CITY'] ?? $company['city'] ?? null,
                'state' => $updates['state'] = $company['REGISTERED_STATE'] ?? $company['STATE'] ?? $company['state'] ?? null,
                'cin' => $updates['cin'] = CinNormalizer::normalize($company['CIN'] ?? $company['cin'] ?? null),
            };
        }

        if ($updates === []) {
            throw new CrmDomainException('Select at least one field to update.');
        }

        return $this->leads->update($actor, $lead, $updates);
    }
}
