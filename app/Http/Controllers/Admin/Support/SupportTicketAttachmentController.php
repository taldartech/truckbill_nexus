<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Support;

use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportAttachmentService;
use App\Http\Controllers\Controller;
use App\Models\Support\SupportTicketAttachment;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportTicketAttachmentController extends Controller
{
    public function __construct(
        private readonly SupportAttachmentService $attachments,
    ) {}

    public function download(Request $request, SupportTicketAttachment $attachment): StreamedResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $actor->isInternal() || ! $actor->isActive()) {
            abort(403, 'Internal support access required.');
        }

        try {
            return $this->attachments->downloadForInternal(
                $actor,
                $attachment,
                $request->boolean('inline'),
            );
        } catch (SupportDomainException $e) {
            abort(403, $e->getMessage());
        }
    }
}
