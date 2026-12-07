<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Support;

use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\Exceptions\SupportDomainException;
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

        try {
            $this->access->assertInternalCanViewReports($actor);
        } catch (SupportDomainException $e) {
            abort(403, $e->getMessage());
        }

        $byStatus = [];
        foreach (SupportTicketStatus::cases() as $status) {
            $byStatus[$status->value] = SupportTicket::query()->where('status', $status->value)->count();
        }

        return Inertia::render('admin/support/reports', [
            'summary' => [
                'total' => SupportTicket::query()->count(),
                'open' => $byStatus[SupportTicketStatus::Open->value],
                'in_progress' => $byStatus[SupportTicketStatus::InProgress->value],
                'waiting_for_customer' => $byStatus[SupportTicketStatus::WaitingForCustomer->value],
                'resolved' => $byStatus[SupportTicketStatus::Resolved->value],
                'closed' => $byStatus[SupportTicketStatus::Closed->value],
                'reopened' => $byStatus[SupportTicketStatus::Reopened->value],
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
