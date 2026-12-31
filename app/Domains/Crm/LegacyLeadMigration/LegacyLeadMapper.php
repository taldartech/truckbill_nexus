<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Maps a legacy lead onto Nexus CRM fields without writing data.
 */
final class LegacyLeadMapper
{
    /**
     * @return array{
     *     ok: true,
     *     payload: array<string, mixed>,
     *     warnings: list<array{code: string, reason: string}>,
     *     original_status: string,
     *     mapped_status: string,
     *     executive: array{legacy_id: int|null, email: string|null, nexus_user_id: int|null, unmapped: bool}
     * }|array{ok: false, code: string, reason: string}
     */
    public function map(LegacyLeadRecord $record, ?User $fallbackAssignee): array
    {
        $lead = $record->lead;
        $contactName = trim((string) ($lead['name'] ?? ''));
        $email = trim((string) ($lead['email'] ?? ''));

        if ($contactName === '') {
            return ['ok' => false, 'code' => 'validation_failed', 'reason' => 'Contact name is required.'];
        }

        if ($email === '') {
            return ['ok' => false, 'code' => 'validation_failed', 'reason' => 'Email is required.'];
        }

        $originalStatus = Str::lower(trim((string) ($lead['status'] ?? '')));
        $mappedStatus = $this->mapStatus($originalStatus);
        if ($mappedStatus === null) {
            return [
                'ok' => false,
                'code' => 'unmapped_status',
                'reason' => 'Legacy status is empty or not mapped to a Nexus status.',
            ];
        }

        $warnings = [];
        $source = $this->mapSource((string) ($lead['source'] ?? ''));
        if ($source['unmapped']) {
            $warnings[] = [
                'code' => 'unmapped_source',
                'reason' => 'Legacy source was stored as other with the original channel preserved.',
            ];
        }

        $product = $this->mapProduct($lead['product'] ?? null);
        if ($product['unknown']) {
            $warnings[] = [
                'code' => 'unmapped_product',
                'reason' => 'Legacy product was stored as undecided and preserved in history.',
            ];
        }

        $executive = $this->mapExecutive($record->assignee, $fallbackAssignee);
        if ($executive['unmapped']) {
            $warnings[] = [
                'code' => 'unmapped_executive',
                'reason' => 'Assigned sales executive was not matched to an active Nexus internal user.',
            ];
        }

        $mobile = $this->nullableTrim($lead['mobile'] ?? null);
        if ($mobile !== null && preg_match('/^[6-9][0-9]{9}$/', $mobile) !== 1) {
            $warnings[] = [
                'code' => 'historical_mobile_format',
                'reason' => 'Historical mobile does not match the current 10-digit Nexus rule and was preserved.',
            ];
        }

        $remarks = $this->nullableTrim($lead['remarks'] ?? null);
        $rejection = $this->nullableTrim($lead['rejection_reason'] ?? null);
        if ($rejection !== null) {
            $remarks = trim(($remarks !== null ? $remarks."\n\n" : '').'Legacy rejection: '.$rejection);
        }

        $sourceChannel = $source['channel'];
        if ($sourceChannel !== null && Str::length($sourceChannel) > 100) {
            $warnings[] = [
                'code' => 'truncated_source_channel',
                'reason' => 'Original source exceeded Nexus source_channel length and was also stored in history.',
            ];
            $sourceChannel = Str::substr($sourceChannel, 0, 100);
        }

        return [
            'ok' => true,
            'payload' => [
                'contact_name' => $contactName,
                'email' => $email,
                'email_normalized' => Str::lower($email),
                'mobile' => $mobile,
                'company_name' => $this->nullableTrim($lead['company_name'] ?? null),
                'city' => $this->nullableTrim($lead['city'] ?? null),
                'state' => $this->nullableTrim($lead['state'] ?? null),
                'source' => $source['source'],
                'source_channel' => $sourceChannel,
                'interested_product' => $product['product'],
                'interested_products' => $product['products'],
                'status' => $mappedStatus,
                'assigned_to_user_id' => $executive['nexus_user_id'],
                'remarks' => $remarks,
                'utm_source' => $this->nullableTrim($lead['utm_source'] ?? null),
                'utm_medium' => $this->nullableTrim($lead['utm_medium'] ?? null),
                'utm_campaign' => $this->nullableTrim($lead['utm_campaign'] ?? null),
                'landing_url' => $this->nullableTrim($lead['landing_url'] ?? null),
                'referrer' => $this->nullableTrim($lead['referrer'] ?? null),
                'ip_address' => $this->nullableTrim($lead['ip_address'] ?? null),
                'idempotency_key' => $this->idempotencyKey($record->legacyId()),
                'converted_at' => $this->parseTimestamp($lead['converted_at'] ?? null),
                'created_at' => $this->parseTimestamp($lead['created_at'] ?? null) ?? now('UTC'),
                'updated_at' => $this->parseTimestamp($lead['updated_at'] ?? null) ?? now('UTC'),
                'deleted_at' => $this->parseTimestamp($lead['deleted_at'] ?? null),
                'next_follow_up_at' => $this->parseDate($lead['next_follow_up_at'] ?? null),
                'original_source' => $this->nullableTrim($lead['source'] ?? null),
                'original_product' => $this->nullableTrim(is_scalar($lead['product'] ?? null) ? (string) $lead['product'] : null),
            ],
            'warnings' => $warnings,
            'original_status' => $originalStatus,
            'mapped_status' => $mappedStatus->value,
            'executive' => $executive,
        ];
    }

    public function idempotencyKey(int $legacyId): string
    {
        return (string) config('crm_legacy_lead_migration.source_application', 'truckbill_admin').':'.$legacyId;
    }

    public function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $timezone = (string) config('crm_legacy_lead_migration.timestamp_timezone', 'Asia/Kolkata');

        return Carbon::parse((string) $value, $timezone)->utc();
    }

    public function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $timezone = (string) config('crm_legacy_lead_migration.timestamp_timezone', 'Asia/Kolkata');

        return Carbon::parse((string) $value, $timezone)->startOfDay()->utc();
    }

    private function mapStatus(string $status): ?LeadStatus
    {
        return match ($status) {
            'new' => LeadStatus::New,
            'contacted' => LeadStatus::Contacted,
            'qualified', 'demo_scheduled', 'proposal_sent' => LeadStatus::Qualified,
            'trial' => LeadStatus::Trial,
            'converted' => LeadStatus::Converted,
            'lost' => LeadStatus::Lost,
            default => null,
        };
    }

    /**
     * @return array{source: LeadSource, channel: string|null, unmapped: bool}
     */
    private function mapSource(string $source): array
    {
        $original = trim($source);
        $normalized = Str::lower($original);

        $mapped = match (true) {
            $normalized === '' || $normalized === 'manual' => LeadSource::Other,
            $normalized === 'referral' => LeadSource::Referral,
            $normalized === 'cold_call' => LeadSource::ColdCall,
            $normalized === 'event' => LeadSource::Event,
            $normalized === 'partner' || $normalized === 'website_partner' => LeadSource::Partner,
            $normalized === 'website' || str_starts_with($normalized, 'website_') => LeadSource::Website,
            str_starts_with($normalized, 'fleetmores_') || str_starts_with($normalized, 'fleetezee_') => LeadSource::Website,
            default => LeadSource::Other,
        };

        $known = in_array($normalized, [
            '',
            'manual',
            'referral',
            'cold_call',
            'event',
            'partner',
            'website',
            'website_demo',
            'website_contact',
            'website_partner',
            'website_other',
            'fleetmores_com_demo',
            'fleetmores_in_demo',
            'fleetezee_com_demo',
            'fleetezee_in_demo',
        ], true) || str_starts_with($normalized, 'website_')
            || str_starts_with($normalized, 'fleetmores_')
            || str_starts_with($normalized, 'fleetezee_');

        return [
            'source' => $mapped,
            'channel' => $original !== '' ? $original : 'manual',
            'unmapped' => ! $known,
        ];
    }

    /**
     * @return array{product: InterestedProduct, products: list<string>, unknown: bool}
     */
    private function mapProduct(mixed $product): array
    {
        $value = Str::lower(trim((string) ($product ?? '')));

        return match ($value) {
            'broker' => ['product' => InterestedProduct::Broker, 'products' => ['broker'], 'unknown' => false],
            'ownfleet' => ['product' => InterestedProduct::OwnFleet, 'products' => ['ownfleet'], 'unknown' => false],
            'parchun', 'partload' => ['product' => InterestedProduct::Partload, 'products' => ['partload'], 'unknown' => false],
            '' => ['product' => InterestedProduct::Undecided, 'products' => [], 'unknown' => false],
            default => ['product' => InterestedProduct::Undecided, 'products' => [], 'unknown' => true],
        };
    }

    /**
     * @param  array<string, mixed>|null  $assignee
     * @return array{legacy_id: int|null, email: string|null, nexus_user_id: int|null, unmapped: bool}
     */
    private function mapExecutive(?array $assignee, ?User $fallbackAssignee): array
    {
        if ($assignee === null) {
            return [
                'legacy_id' => null,
                'email' => null,
                'nexus_user_id' => $fallbackAssignee?->id,
                'unmapped' => false,
            ];
        }

        $legacyId = (int) ($assignee['id'] ?? 0);
        $email = $this->nullableTrim($assignee['email'] ?? null);
        $mapped = $this->findNexusExecutive($legacyId, $email);

        if ($mapped instanceof User) {
            return [
                'legacy_id' => $legacyId > 0 ? $legacyId : null,
                'email' => $email,
                'nexus_user_id' => $mapped->id,
                'unmapped' => false,
            ];
        }

        return [
            'legacy_id' => $legacyId > 0 ? $legacyId : null,
            'email' => $email,
            'nexus_user_id' => $fallbackAssignee?->id,
            'unmapped' => true,
        ];
    }

    public function findNexusExecutive(int $legacyId, ?string $email): ?User
    {
        /** @var array<int|string, string> $map */
        $map = config('crm_legacy_lead_migration.executive_map', []);

        $candidates = [];
        if ($legacyId > 0 && array_key_exists($legacyId, $map)) {
            $candidates[] = $map[$legacyId];
        } elseif ($legacyId > 0 && array_key_exists((string) $legacyId, $map)) {
            $candidates[] = $map[(string) $legacyId];
        }
        if ($email !== null) {
            foreach ($map as $legacyKey => $nexusEmail) {
                if (Str::lower((string) $legacyKey) === Str::lower($email)) {
                    $candidates[] = $nexusEmail;
                }
            }
        }
        if ($email !== null) {
            $candidates[] = $email;
        }

        foreach ($candidates as $candidate) {
            $user = User::query()
                ->internal()
                ->whereNull('deactivated_at')
                ->whereRaw('lower(email) = ?', [Str::lower($candidate)])
                ->first();

            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
