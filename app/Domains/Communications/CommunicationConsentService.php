<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationChannel;
use App\Models\CommunicationConsent;
use App\Models\CommunicationEvent;
use App\Models\Company;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\DB;

final class CommunicationConsentService
{
    public function __construct(
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * Record that a recipient agreed to be contacted on a channel.
     */
    public function grant(Company $company, CommunicationChannel $channel, string $subjectType, string $subjectId, string $remark): void
    {
        $this->change($company, $channel, $subjectType, $subjectId, [
            'status' => 'granted',
            'consented_at' => now(),
            'revoked_at' => null,
        ], $remark);
    }

    /**
     * Record that a recipient no longer wants to be contacted. Queued messages are
     * cancelled because consent is checked again before dispatch.
     */
    public function withdraw(Company $company, CommunicationChannel $channel, string $subjectType, string $subjectId, string $remark): void
    {
        $this->change($company, $channel, $subjectType, $subjectId, [
            'status' => 'revoked',
            'revoked_at' => now(),
        ], $remark);
    }

    public function allowsExternalDelivery(
        Company $company,
        CommunicationChannel $channel,
        string $subjectType,
        string $subjectId,
        string $eventCode,
    ): bool {
        if (! $channel->isChargeable()) {
            return true;
        }

        // Meta requires the recipient's opt-in for every WhatsApp message, including mandatory notices.
        if ($channel !== CommunicationChannel::WhatsApp) {
            $event = CommunicationEvent::query()->where('code', $eventCode)->first();
            if ($event?->mandatory) {
                return true;
            }
        }

        $consent = CommunicationConsent::query()
            ->where('company_id', $company->id)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('channel', $channel->value)
            ->first();

        if ($consent === null) {
            return false;
        }

        if ($consent->status !== 'granted') {
            return false;
        }

        return $consent->revoked_at === null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function change(Company $company, CommunicationChannel $channel, string $subjectType, string $subjectId, array $values, string $remark): void
    {
        DB::transaction(function () use ($company, $channel, $subjectType, $subjectId, $values, $remark): void {
            $consent = CommunicationConsent::query()->firstOrNew([
                'company_id' => $company->id,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'channel' => $channel->value,
            ]);
            $before = $consent->exists ? ['status' => $consent->status] : null;
            $consent->fill($values)->save();

            $this->audit->write(
                $before === null ? AuditAction::Created : AuditAction::Updated,
                CommunicationConsent::class,
                $consent->id,
                remark: $remark,
                before: $before,
                after: ['status' => $consent->status, 'channel' => $channel->value, 'subject_type' => $subjectType, 'subject_id' => $subjectId],
            );
        });
    }
}
