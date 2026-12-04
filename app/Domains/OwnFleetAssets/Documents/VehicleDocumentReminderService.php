<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Documents;

use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Company;
use App\Models\VehicleDocument;
use App\Models\VehicleDocumentReminderLog;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VehicleDocumentReminderService
{
    /**
     * Evaluate and record due expiry reminders for a Company on its authoritative business date.
     * Deduplicated via unique constraint `(vehicle_document_id, lead_days, scheduled_for_date)`.
     *
     * @return list<array{document: VehicleDocument, lead_days: int, days_until_expiry: int, scheduled_for_date: string}>
     */
    public function dispatchDueForCompany(Company $company, ?CarbonInterface $asOf = null): array
    {
        $resolver = app(CompanyCapabilityResolver::class);
        if (! $resolver->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)) {
            return [];
        }

        $today = $asOf !== null
            ? CarbonImmutable::instance($asOf)->startOfDay()
            : CompanyBusinessClock::now($company)->startOfDay();

        $docs = VehicleDocument::query()
            ->with(['vehicle', 'documentType'])
            ->where('company_id', $company->id)
            ->where('is_current', true)
            ->whereNotNull('expiry_date')
            ->whereNull('deleted_at')
            ->get();

        $dispatched = [];
        foreach ($docs as $doc) {
            $type = $doc->documentType;
            if ($type === null || ! $type->is_active || ! $type->is_expiry_applicable || $doc->expiry_date === null) {
                continue;
            }

            $daysUntil = (int) $today->diffInDays($doc->expiry_date->startOfDay(), false);
            $thresholds = $doc->effectiveReminderDays();

            // Trigger exact matching configured reminder lead day (e.g. 30, 15, 7, 1, 0),
            // or if overdue and 0 was configured (on-expiry/expired check).
            $matchedLead = null;
            if (in_array($daysUntil, $thresholds, true)) {
                $matchedLead = $daysUntil;
            } elseif ($daysUntil < 0 && in_array(0, $thresholds, true)) {
                $matchedLead = 0;
            }

            if ($matchedLead === null) {
                continue;
            }

            $scheduledDate = $today->toDateString();

            try {
                DB::transaction(static function () use ($company, $doc, $matchedLead, $scheduledDate): void {
                    VehicleDocumentReminderLog::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'vehicle_document_id' => $doc->id,
                        'lead_days' => $matchedLead,
                        'scheduled_for_date' => $scheduledDate,
                        'channel' => 'in_app',
                        'recipient_key' => 'company_default',
                        'sent_at' => now(),
                    ]);
                });
            } catch (UniqueConstraintViolationException) {
                continue;
            }

            $dispatched[] = [
                'document' => $doc,
                'lead_days' => $matchedLead,
                'days_until_expiry' => $daysUntil,
                'scheduled_for_date' => $scheduledDate,
            ];
        }

        return $dispatched;
    }

    /**
     * Upcoming scheduled reminder dates for a current expiring document (§17, §19).
     *
     * @return list<array{lead_days: int, scheduled_date: string, already_sent: bool}>
     */
    public function previewSchedule(VehicleDocument $document, ?CarbonInterface $today = null): array
    {
        $type = $document->documentType;
        if (! $document->is_current
            || $document->expiry_date === null
            || ($type !== null && ! $type->is_expiry_applicable)) {
            return [];
        }

        $businessToday = $today !== null
            ? CarbonImmutable::instance($today)->startOfDay()
            : CompanyBusinessClock::now($document->company()->firstOrFail())->startOfDay();

        $sentLeads = VehicleDocumentReminderLog::query()
            ->where('vehicle_document_id', $document->id)
            ->pluck('lead_days')
            ->map(static fn (mixed $v): int => (int) $v)
            ->all();

        $schedule = [];
        foreach ($document->effectiveReminderDays() as $leadDays) {
            $triggerDate = $document->expiry_date->subDays($leadDays);
            if ($triggerDate->lessThan($businessToday) && ! in_array($leadDays, $sentLeads, true)) {
                continue;
            }
            $schedule[] = [
                'lead_days' => $leadDays,
                'scheduled_date' => $triggerDate->toDateString(),
                'already_sent' => in_array($leadDays, $sentLeads, true),
            ];
        }

        return $schedule;
    }
}
