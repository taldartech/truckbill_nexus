<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportAttachmentService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Support\SupportTicketAttachment;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportTicketAttachmentController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly SupportAttachmentService $attachments,
    ) {}

    public function download(Request $request, SupportTicketAttachment $attachment): StreamedResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $attachment->loadMissing('ticket.company');
        $ticket = $attachment->ticket;
        $company = $ticket?->company;
        if ($company === null || (int) $company->owner_user_id !== (int) $user->id) {
            abort(404);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access);

        try {
            return $this->attachments->downloadForCustomer(
                $user,
                $company,
                null,
                $attachment,
                $request->boolean('inline'),
            );
        } catch (SupportDomainException $e) {
            abort(403, $e->getMessage());
        }
    }
}
