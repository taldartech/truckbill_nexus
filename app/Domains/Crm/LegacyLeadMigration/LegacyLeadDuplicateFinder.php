<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

use App\Models\Crm\Lead;
use App\Models\Crm\LegacyLeadMap;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Detects already-migrated leads and ambiguous Nexus matches.
 */
final class LegacyLeadDuplicateFinder
{
    public function existingMap(int $legacyLeadId): ?LegacyLeadMap
    {
        return LegacyLeadMap::query()
            ->where('source_application', (string) config('crm_legacy_lead_migration.source_application', 'truckbill_admin'))
            ->where('legacy_lead_id', $legacyLeadId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{action: 'import'|'review', nexus_lead_id: string|null, code: string|null, reason: string|null, weak: list<array{nexus_lead_id: string, code: string}>}
     */
    public function inspect(array $payload): array
    {
        $email = isset($payload['email_normalized']) ? (string) $payload['email_normalized'] : '';
        $mobile = isset($payload['mobile']) ? trim((string) $payload['mobile']) : '';
        $company = $this->normalizeCompany($payload['company_name'] ?? null);

        $emailMatches = Lead::withTrashed()
            ->where('email_normalized', $email)
            ->when($email === '', fn ($query) => $query->whereRaw('1 = 0'))
            ->get(['id']);

        if ($emailMatches->count() === 1) {
            return [
                'action' => 'review',
                'nexus_lead_id' => $this->firstLeadId($emailMatches),
                'code' => 'duplicate_email',
                'reason' => 'An existing Nexus lead has the same email. Manual review is required.',
                'weak' => [],
            ];
        }

        if ($emailMatches->count() > 1) {
            return [
                'action' => 'review',
                'nexus_lead_id' => $this->firstLeadId($emailMatches),
                'code' => 'ambiguous_email',
                'reason' => 'Multiple Nexus leads share this email. Manual review is required.',
                'weak' => [],
            ];
        }

        if ($mobile !== '' && $company !== null) {
            $combined = Lead::withTrashed()
                ->where('mobile', $mobile)
                ->whereRaw('lower(company_name) = ?', [$company])
                ->get(['id']);

            if ($combined->isNotEmpty()) {
                return [
                    'action' => 'review',
                    'nexus_lead_id' => $this->firstLeadId($combined),
                    'code' => 'duplicate_mobile_company',
                    'reason' => 'An existing Nexus lead has the same mobile and company name. Manual review is required.',
                    'weak' => [],
                ];
            }
        }

        $weak = [];
        if ($mobile !== '') {
            foreach (Lead::withTrashed()->where('mobile', $mobile)->get(['id']) as $lead) {
                $weak[] = ['nexus_lead_id' => (string) $lead->id, 'code' => 'weak_mobile_match'];
            }
        }
        if ($company !== null) {
            foreach (Lead::withTrashed()->whereRaw('lower(company_name) = ?', [$company])->get(['id']) as $lead) {
                $weak[] = ['nexus_lead_id' => (string) $lead->id, 'code' => 'weak_company_match'];
            }
        }

        return [
            'action' => 'import',
            'nexus_lead_id' => null,
            'code' => null,
            'reason' => null,
            'weak' => $weak,
        ];
    }

    /**
     * @param  Collection<int, Lead>  $leads
     */
    private function firstLeadId(Collection $leads): ?string
    {
        foreach ($leads as $lead) {
            return $lead->id;
        }

        return null;
    }

    private function normalizeCompany(mixed $company): ?string
    {
        if ($company === null) {
            return null;
        }

        $normalized = Str::lower(trim((string) $company));

        return $normalized === '' ? null : $normalized;
    }
}
