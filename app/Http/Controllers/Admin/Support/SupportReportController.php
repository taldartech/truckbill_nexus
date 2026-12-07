<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Support;

use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\Support\SupportTicket;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SupportReportController extends Controller
{
    public function __construct(
        private readonly SupportTicketAccess $access,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->assertInternal($request);
        $this->access->assertInternalCanView($actor);

        $byStatus = [];
        foreach (SupportTicketStatus::cases() as $status) {
            $byStatus[$status->value] = SupportTicket::query()->where('status', $status->value)->count();
        }

        return Inertia::render('admin/support/reports', [
            'summary' => [
                'total' => SupportTicket::query()->count(),
                'open' => $byStatus[SupportTicketStatus::Open->value] ?? 0,
                'in_progress' => $byStatus[SupportTicketStatus::InProgress->value] ?? 0,
                'waiting_for_customer' => $byStatus[SupportTicketStatus::WaitingForCustomer->value] ?? 0,
                'resolved' => $byStatus[SupportTicketStatus::Resolved->value] ?? 0,
                'closed' => $byStatus[SupportTicketStatus::Closed->value] ?? 0,
                'reopened' => $byStatus[SupportTicketStatus::Reopened->value] ?? 0,
            ],
        ]);
    }

    private function assertInternal(Request $request): User
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal support access required.');
        }

        return $actor;
    }
}
