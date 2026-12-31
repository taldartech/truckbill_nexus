<?php

declare(strict_types=1);

namespace App\Domains\Crm\LegacyLeadMigration;

use App\Domains\Crm\Enums\LeadStatus;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadFollowUp;
use App\Models\Crm\LegacyLeadMap;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes one mapped lead and its history without CRM capture side effects.
 */
final class LegacyLeadWriter
{
    public function __construct(
        private readonly LegacyLeadMapper $mapper,
    ) {}

    /**
     * @param  array<string, mixed>  $mapped
     */
    public function write(LegacyLeadRecord $record, array $mapped, User $actor): Lead
    {
        /** @var array<string, mixed> $payload */
        $payload = $mapped['payload'];

        return DB::transaction(function () use ($record, $mapped, $payload, $actor): Lead {
            $lead = new Lead;
            $lead->timestamps = false;
            $lead->fill([
                'contact_name' => $payload['contact_name'],
                'email' => $payload['email'],
                'mobile' => $payload['mobile'],
                'company_name' => $payload['company_name'],
                'city' => $payload['city'],
                'state' => $payload['state'],
                'source' => $payload['source'],
                'source_channel' => $payload['source_channel'],
                'interested_product' => $payload['interested_product'],
                'interested_products' => $payload['interested_products'],
                'status' => $payload['status'],
                'assigned_to_user_id' => $payload['assigned_to_user_id'],
                'created_by_user_id' => $actor->id,
                'remarks' => $payload['remarks'],
                'utm_source' => $payload['utm_source'],
                'utm_medium' => $payload['utm_medium'],
                'utm_campaign' => $payload['utm_campaign'],
                'landing_url' => $payload['landing_url'],
                'referrer' => $payload['referrer'],
                'ip_address' => $payload['ip_address'],
                'idempotency_key' => $payload['idempotency_key'],
                'email_normalized' => $payload['email_normalized'],
                'duplicate_override' => false,
                'converted_at' => $payload['converted_at'],
            ]);
            $lead->created_at = $payload['created_at'];
            $lead->updated_at = $payload['updated_at'];
            $lead->deleted_at = $payload['deleted_at'];
            $lead->save();

            $this->writeActivity($lead, $actor, 'legacy_import', 'Imported from truckbill_admin', [
                'source_application' => config('crm_legacy_lead_migration.source_application'),
                'legacy_lead_id' => $record->legacyId(),
                'original_status' => $mapped['original_status'],
                'original_source' => $payload['original_source'],
                'original_product' => $payload['original_product'],
                'legacy_executive_id' => $mapped['executive']['legacy_id'],
                'legacy_executive_email' => $mapped['executive']['email'],
            ], $payload['created_at']);

            $rejection = trim((string) ($record->lead['rejection_reason'] ?? ''));
            if ($rejection !== '') {
                $this->writeActivity($lead, $actor, 'legacy_rejection', $rejection, [
                    'legacy_lead_id' => $record->legacyId(),
                ], $payload['updated_at']);
            }

            foreach ($record->notes as $note) {
                $this->writeNote($lead, $note, $actor);
            }

            foreach ($record->activities as $activity) {
                $this->writeLegacyActivity($lead, $activity, $actor);
            }

            foreach ($record->invitations as $invitation) {
                $this->writeInvitation($lead, $invitation, $actor);
            }

            $this->writeFollowUp($lead, $payload, $actor);

            LegacyLeadMap::query()->create([
                'source_application' => (string) config('crm_legacy_lead_migration.source_application', 'truckbill_admin'),
                'legacy_lead_id' => $record->legacyId(),
                'nexus_lead_id' => $lead->id,
                'imported_at' => now('UTC'),
            ]);

            return $lead;
        });
    }

    /**
     * @param  array<string, mixed>  $note
     */
    private function writeNote(Lead $lead, array $note, User $actor): void
    {
        $author = $this->mapRelatedUser($note['user_id'] ?? null);
        $deleted = $this->mapper->parseTimestamp($note['deleted_at'] ?? null);
        $body = trim((string) ($note['body'] ?? ''));
        $prefix = $deleted !== null ? '[Legacy note soft-deleted] ' : '';

        $this->writeActivity(
            $lead,
            $author ?? $actor,
            'note',
            $prefix.$body,
            [
                'legacy_note_id' => $note['id'] ?? null,
                'legacy_note_deleted_at' => $deleted?->toIso8601String(),
            ],
            $this->mapper->parseTimestamp($note['created_at'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $activity
     */
    private function writeLegacyActivity(Lead $lead, array $activity, User $actor): void
    {
        $causer = null;
        if (($activity['causer_type'] ?? null) === 'App\\Models\\User') {
            $causer = $this->mapRelatedUser($activity['causer_id'] ?? null);
        }

        $this->writeActivity(
            $lead,
            $causer ?? $actor,
            'legacy_activity',
            trim((string) ($activity['description'] ?? 'Legacy activity')),
            [
                'legacy_activity_id' => $activity['id'] ?? null,
                'legacy_event' => $activity['event'] ?? null,
                'legacy_log_name' => $activity['log_name'] ?? null,
                'legacy_properties' => $this->decodeJson($activity['properties'] ?? null),
            ],
            $this->mapper->parseTimestamp($activity['created_at'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $invitation
     */
    private function writeInvitation(Lead $lead, array $invitation, User $actor): void
    {
        $this->writeActivity(
            $lead,
            $this->mapRelatedUser($invitation['created_by'] ?? null) ?? $actor,
            'legacy_invitation',
            'Legacy onboarding invitation preserved. No Nexus invitation, trial, or subscription was created.',
            [
                'legacy_invitation_id' => $invitation['id'] ?? null,
                'product' => $invitation['product'] ?? null,
                'email' => $invitation['email'] ?? null,
                'used_at' => $invitation['used_at'] ?? null,
                'expires_at' => $invitation['expires_at'] ?? null,
                'deleted_at' => $invitation['deleted_at'] ?? null,
            ],
            $this->mapper->parseTimestamp($invitation['created_at'] ?? null),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeFollowUp(Lead $lead, array $payload, User $actor): void
    {
        $dueAt = $payload['next_follow_up_at'] ?? null;
        if (! $dueAt instanceof Carbon) {
            return;
        }

        $assigneeId = $payload['assigned_to_user_id'] ?? $actor->id;
        $status = $payload['status'];
        $closed = $status instanceof LeadStatus
            ? in_array($status, [LeadStatus::Lost, LeadStatus::Converted], true)
            : in_array((string) $status, [LeadStatus::Lost->value, LeadStatus::Converted->value], true);

        $followUp = new LeadFollowUp;
        $followUp->timestamps = false;
        $followUp->fill([
            'lead_id' => $lead->id,
            'assigned_to_user_id' => $assigneeId,
            'created_by_user_id' => $actor->id,
            'due_at' => $dueAt,
            'notes' => 'Imported legacy next follow-up date.',
            'completed_at' => $closed ? ($payload['converted_at'] ?? $payload['updated_at']) : null,
            'completion_notes' => $closed ? 'Closed with the imported legacy lead status.' : null,
        ]);
        $followUp->created_at = $payload['created_at'];
        $followUp->updated_at = $payload['updated_at'];
        $followUp->deleted_at = $payload['deleted_at'];
        $followUp->save();
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function writeActivity(
        Lead $lead,
        User $actor,
        string $type,
        string $body,
        ?array $meta,
        mixed $createdAt,
    ): void {
        $activity = new LeadActivity;
        $activity->fill([
            'lead_id' => $lead->id,
            'actor_user_id' => $actor->id,
            'activity_type' => $type,
            'body' => $body,
            'meta' => $meta,
            'created_at' => $createdAt instanceof Carbon ? $createdAt : now('UTC'),
            'updated_at' => $createdAt instanceof Carbon ? $createdAt : now('UTC'),
        ]);
        $activity->save();
    }

    private function mapRelatedUser(mixed $legacyUserId): ?User
    {
        $id = (int) $legacyUserId;
        if ($id <= 0) {
            return null;
        }

        $mapped = $this->mapper->findNexusExecutive($id, null);
        if ($mapped instanceof User) {
            return $mapped;
        }

        $connection = (string) config('crm_legacy_lead_migration.connection', 'legacy');
        $email = DB::connection($connection)->table('users')->where('id', $id)->value('email');

        return $this->mapper->findNexusExecutive($id, is_string($email) ? $email : null);
    }

    private function decodeJson(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }
}
