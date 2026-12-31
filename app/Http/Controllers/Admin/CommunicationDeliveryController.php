<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\CommunicationRecoveryService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\WhatsApp\WhatsAppFeatureAvailability;
use App\Http\Controllers\Controller;
use App\Models\CommunicationDeliveryRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

final class CommunicationDeliveryController extends Controller
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth,
        private readonly CommunicationProviderRegistry $registry = new CommunicationProviderRegistry,
        private readonly CommunicationRecoveryService $recovery = new CommunicationRecoveryService,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->internalAuth->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_SETTINGS_MANAGE,
            PermissionCodes::INTERNAL_SETTINGS_VIEW,
        ]);

        $canManage = $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_SETTINGS_MANAGE);
        $statusFilter = trim((string) $request->query('status', ''));
        $channelFilter = trim((string) $request->query('channel', ''));

        $query = CommunicationDeliveryRequest::query()
            ->with(['company:id,name', 'attempts' => fn ($q) => $q->orderByDesc('attempt_number')])
            ->orderByDesc('created_at');

        if ($statusFilter !== '') {
            $query->where('status', $statusFilter);
        }
        if ($channelFilter !== '') {
            $query->where('channel', $channelFilter);
        }

        $deliveries = $query->limit(60)->get();

        $summaryCounts = CommunicationDeliveryRequest::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $creditUsageByChannel = DB::table('communication_credit_ledger_entries')
            ->selectRaw('channel, SUM(CASE WHEN amount_micros > 0 THEN amount_micros ELSE 0 END) as granted_micros, SUM(CASE WHEN amount_micros < 0 THEN ABS(amount_micros) ELSE 0 END) as consumed_micros')
            ->groupBy('channel')
            ->get()
            ->keyBy('channel');

        $channelStatus = [];
        foreach (CommunicationChannel::cases() as $channel) {
            if ($channel === CommunicationChannel::InApp
                || ($channel === CommunicationChannel::WhatsApp && ! app(WhatsAppFeatureAvailability::class)->moduleEnabled())) {
                continue;
            }
            $availability = $this->registry->channelAvailability($channel);
            $usageRow = $creditUsageByChannel->get($channel->value);
            $channelStatus[] = [
                'channel' => $channel->value,
                'available' => $availability['available'],
                'provider_key' => $availability['provider_key'],
                'is_sandbox' => $availability['is_sandbox'],
                'reason' => $availability['reason'],
                'granted_micros' => $usageRow !== null ? (int) $usageRow->granted_micros : 0,
                'consumed_micros' => $usageRow !== null ? (int) $usageRow->consumed_micros : 0,
            ];
        }

        return Inertia::render('admin/communication-deliveries/index', [
            'canManage' => $canManage,
            'filters' => [
                'status' => $statusFilter,
                'channel' => $channelFilter,
            ],
            'summary' => [
                'queued' => (int) ($summaryCounts->get('queued', 0)),
                'processing' => (int) ($summaryCounts->get('processing', 0)),
                'accepted' => (int) ($summaryCounts->get('accepted', 0)),
                'sent' => (int) ($summaryCounts->get('sent', 0)),
                'delivered' => (int) ($summaryCounts->get('delivered', 0)),
                'failed' => (int) ($summaryCounts->get('failed', 0)),
                'reconciliation_required' => (int) ($summaryCounts->get('reconciliation_required', 0)),
            ],
            'channelSummary' => $channelStatus,
            'deliveries' => $deliveries->map(function (CommunicationDeliveryRequest $row) use ($canManage): array {
                $snapshot = is_array($row->recipient_snapshot) ? $row->recipient_snapshot : [];
                $recipientLabel = (string) ($snapshot['recipient_name'] ?? $snapshot['recipient_contact'] ?? $snapshot['email'] ?? $snapshot['mobile'] ?? 'Recipient');
                $canReconcile = $canManage && in_array($row->status, [
                    CommunicationDeliveryStatus::ReconciliationRequired->value,
                    CommunicationDeliveryStatus::Failed->value,
                    CommunicationDeliveryStatus::Accepted->value,
                ], true);

                $latestAttempt = $row->attempts->first();

                return [
                    'id' => $row->id,
                    'company_name' => $row->company !== null ? $row->company->name : 'Unknown Company',
                    'event_code' => $row->event_code,
                    'channel' => $row->channel,
                    'provider_key' => $row->provider_key,
                    'status' => $row->status,
                    'recipient' => $recipientLabel,
                    'subject_type' => $row->subject_type,
                    'subject_id' => $row->subject_id,
                    'attempt_count' => (int) $row->attempt_count,
                    'credit_micros' => (int) $row->credit_micros,
                    'credit_state' => $row->credit_state,
                    'provider_message_id' => $latestAttempt !== null ? $latestAttempt->provider_reference : null,
                    'last_error_message' => $row->last_error_message,
                    'created_at' => $row->created_at?->toIso8601String(),
                    'can_reconcile' => $canReconcile,
                    'reconcile_url' => $canReconcile ? route('admin.communication-deliveries.reconcile', $row) : null,
                ];
            })->values(),
        ]);
    }

    public function reconcile(Request $request, CommunicationDeliveryRequest $deliveryRequest): RedirectResponse
    {
        $actor = $this->internalAuth->authorizeOrAbort($request, PermissionCodes::INTERNAL_SETTINGS_MANAGE);

        $validated = $request->validate([
            'resolution' => ['required', Rule::in(['queued', 'sent', 'delivered', 'failed', 'cancelled'])],
            'remark' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        try {
            $this->recovery->manualReconcile(
                $deliveryRequest,
                CommunicationDeliveryStatus::from($validated['resolution']),
                $actor,
                trim($validated['remark']),
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'resolution' => $exception->getMessage(),
            ]);
        }

        return redirect()
            ->route('admin.communication-deliveries.index')
            ->with('success', 'Delivery record updated cleanly.');
    }
}
