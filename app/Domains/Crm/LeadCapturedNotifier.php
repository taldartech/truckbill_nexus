<?php

namespace App\Domains\Crm;

use App\Domains\Rbac\InternalSystemRoles;
use App\Mail\LeadCapturedMail;
use App\Models\Crm\Lead;
use App\Models\InternalRoleAssignment;
use App\Models\User;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Queues the internal new-lead alert for active Super Admins and Internal Admins
 * (legacy recipients: Super Admin + Admin). When a captured lead is automatically
 * assigned, the assignee is included unless they already receive the same alert.
 * Legacy sends no customer acknowledgement.
 */
final class LeadCapturedNotifier
{
    public function notify(Lead $lead, ?User $createdBy = null): void
    {
        $recipients = $this->adminRecipients($createdBy);
        $assignee = $this->assignedRecipient($lead);

        if ($assignee instanceof User && $recipients->doesntContain(
            fn (User $recipient): bool => (int) $recipient->id === (int) $assignee->id
        )) {
            $recipients->push($assignee);
        }

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient->email)->send(new LeadCapturedMail(
                    lead: $lead,
                    recipientEmail: (string) $recipient->email,
                    createdByName: $createdBy?->name,
                ));
            } catch (Exception $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function adminRecipients(?User $createdBy): Collection
    {
        return User::query()
            ->internal()
            ->whereNull('deactivated_at')
            ->whereNotNull('email')
            ->whereIn('id', InternalRoleAssignment::query()
                ->select('user_id')
                ->whereNull('deactivated_at')
                ->whereHas('role', fn (Builder $role) => $role->whereIn('slug', [
                    InternalSystemRoles::SUPER_ADMIN,
                    InternalSystemRoles::ADMIN,
                ])))
            ->when($createdBy !== null, fn (Builder $query) => $query->whereKeyNot($createdBy?->id))
            ->get(['id', 'email']);
    }

    private function assignedRecipient(Lead $lead): ?User
    {
        if ($lead->assigned_to_user_id === null) {
            return null;
        }

        $assignee = User::query()
            ->internal()
            ->whereKey($lead->assigned_to_user_id)
            ->whereNull('deactivated_at')
            ->whereNotNull('email')
            ->first(['id', 'email']);

        return $assignee instanceof User ? $assignee : null;
    }
}
