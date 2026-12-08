<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportAttachmentService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Support\SupportTicketAttachment;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SupportTicketAttachmentController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly SupportAttachmentService $attachments,
    ) {}

    public function download(
        Request $request,
        Company $company,
        Branch $branch,
        SupportTicketAttachment $attachment,
    ): StreamedResponse {
        $user = $this->activateBranchPanel($request, $company, $branch, $this->access);

        try {
            return $this->attachments->downloadForCustomer(
                $user,
                $company,
                $branch,
                $attachment,
                $request->boolean('inline'),
            );
        } catch (SupportDomainException $e) {
            abort(403, $e->getMessage());
        }
    }
}
