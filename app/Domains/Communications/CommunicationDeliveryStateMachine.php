<?php

declare(strict_types=1);

namespace App\Domains\Communications;

use App\Domains\Communications\Enums\CommunicationDeliveryStatus;

/**
 * Authoritative communication delivery lifecycle transitions.
 * Prevents terminal-state mutation and out-of-order status regression.
 */
final class CommunicationDeliveryStateMachine
{
    /**
     * Ordered progression ranks for positive delivery milestones.
     *
     * @var array<string, int>
     */
    private const PROGRESSION_RANK = [
        CommunicationDeliveryStatus::Pending->value => 0,
        CommunicationDeliveryStatus::Queued->value => 10,
        CommunicationDeliveryStatus::Processing->value => 20,
        CommunicationDeliveryStatus::Accepted->value => 30,
        CommunicationDeliveryStatus::Sent->value => 40,
        CommunicationDeliveryStatus::Delivered->value => 50,
        CommunicationDeliveryStatus::Read->value => 60,
    ];

    /**
     * Evaluate whether a provider callback status transition is valid, redundant/out-of-order, or disallowed.
     *
     * @return 'apply'|'idempotent_ignore'|'invalid'
     */
    public function classifyCallbackTransition(
        CommunicationDeliveryStatus $current,
        CommunicationDeliveryStatus $incoming,
    ): string {
        if (! in_array($incoming, [
            CommunicationDeliveryStatus::Accepted,
            CommunicationDeliveryStatus::Sent,
            CommunicationDeliveryStatus::Delivered,
            CommunicationDeliveryStatus::Read,
            CommunicationDeliveryStatus::Failed,
            CommunicationDeliveryStatus::Cancelled,
            CommunicationDeliveryStatus::ReconciliationRequired,
        ], true)) {
            return 'invalid';
        }

        if ($current === $incoming) {
            return 'idempotent_ignore';
        }

        // Terminal states (Delivered/Read/Failed/Cancelled) never regress.
        if ($current === CommunicationDeliveryStatus::Read) {
            return in_array($incoming, [
                CommunicationDeliveryStatus::Accepted,
                CommunicationDeliveryStatus::Sent,
                CommunicationDeliveryStatus::Delivered,
            ], true) ? 'idempotent_ignore' : 'invalid';
        }

        if ($current === CommunicationDeliveryStatus::Delivered) {
            if ($incoming === CommunicationDeliveryStatus::Read) {
                return 'apply';
            }

            if (in_array($incoming, [
                CommunicationDeliveryStatus::Accepted,
                CommunicationDeliveryStatus::Sent,
            ], true)) {
                return 'idempotent_ignore';
            }

            return 'invalid';
        }

        if ($current === CommunicationDeliveryStatus::Failed || $current === CommunicationDeliveryStatus::Cancelled) {
            return 'invalid';
        }

        // Non-terminal states: Queued, Processing, Accepted, Sent, ReconciliationRequired.
        if ($incoming === CommunicationDeliveryStatus::ReconciliationRequired) {
            return 'apply';
        }

        if ($incoming === CommunicationDeliveryStatus::Failed || $incoming === CommunicationDeliveryStatus::Cancelled) {
            // Do not mark queued/processing failed via stray callback without prior dispatch unless Processing/Accepted/Sent/Reconciliation.
            if (in_array($current, [
                CommunicationDeliveryStatus::Processing,
                CommunicationDeliveryStatus::Accepted,
                CommunicationDeliveryStatus::Sent,
                CommunicationDeliveryStatus::ReconciliationRequired,
            ], true)) {
                return 'apply';
            }

            return 'invalid';
        }

        if ($current === CommunicationDeliveryStatus::ReconciliationRequired) {
            return 'apply';
        }

        // Positive progression check.
        $currentRank = self::PROGRESSION_RANK[$current->value];
        $incomingRank = self::PROGRESSION_RANK[$incoming->value];

        if ($incomingRank > $currentRank) {
            return 'apply';
        }

        return 'idempotent_ignore';
    }

    public function canClaimForProcessing(CommunicationDeliveryStatus $current): bool
    {
        return in_array($current, [
            CommunicationDeliveryStatus::Pending,
            CommunicationDeliveryStatus::Queued,
        ], true);
    }
}
