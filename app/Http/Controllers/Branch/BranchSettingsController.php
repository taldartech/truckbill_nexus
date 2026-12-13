<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Branch-scoped preferences only (PO-DEC-P2-REVIEW-004).
 */
class BranchSettingsController extends Controller
{
    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PrivateFileService $files = new PrivateFileService,
    ) {}

    public function __invoke(Request $request, Company $company, Branch $branch): Response
    {
        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch Panel access denied.');
        }

        WorkspaceSession::sync($request, $company->id, $branch->id);

        return Inertia::render('branch/settings', [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'status' => $company->isActive() ? 'Active' : 'Deactivated',
            ],
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'status' => $branch->isActive() ? 'Active' : 'Deactivated',
            ],
            'isOwner' => $this->access->isCompanyOwner($user, $company),
            'preferences' => [
                'note' => 'Branch-scoped preferences only. Company ownership, billing, and subscription administration remain in the Owner Panel.',
            ],
            'links' => [
                'dashboard' => route('branch.dashboard', absolute: false),
                'owner_panel' => null,
            ],
        ]);
    }

    public function signature(Request $request, Company $company, Branch $branch): StreamedResponse
    {
        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch Panel access denied.');
        }

        if ($company->signature_file_id === null) {
            abort(404, 'Company digital signature is not configured.');
        }

        $file = StoredFile::query()->find($company->signature_file_id);
        if ($file === null || $file->company_id !== $company->id) {
            abort(404, 'Company digital signature file not found.');
        }

        try {
            return $this->files->streamCompanyFile($file, $company->id);
        } catch (FileNotAvailableException) {
            abort(404, 'Company digital signature file unavailable.');
        }
    }

    public function logo(Request $request, Company $company, Branch $branch): StreamedResponse
    {
        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch Panel access denied.');
        }

        $fileId = (! $branch->use_company_logo && $branch->logo_file_id !== null)
            ? $branch->logo_file_id
            : $company->logo_file_id;

        if ($fileId === null) {
            abort(404, 'Company logo is not configured.');
        }

        $file = StoredFile::query()->find($fileId);
        if ($file === null || $file->company_id !== $company->id || ! $this->isPrintImageMime($file->mime_type)) {
            abort(404, 'Company logo file not found.');
        }

        try {
            return $this->files->streamCompanyFile($file, $company->id);
        } catch (FileNotAvailableException) {
            abort(404, 'Company logo file unavailable.');
        }
    }

    private function isPrintImageMime(mixed $mime): bool
    {
        return in_array((string) $mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true);
    }
}
