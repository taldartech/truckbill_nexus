<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Tax\GstRateService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Company;
use App\Models\User;
use App\Rules\IndianMobileNumber;
use App\Support\Files\Exceptions\FileNotAvailableException;
use App\Support\Files\Exceptions\FileValidationException;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner company profile / settings hub — PRD §7 fields (D1 / PO-P1-P5-FULLSTACK-AUTH).
 */
class OwnerSettingsController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly CompanyWorkspaceService $workspace,
        private readonly GstRateService $gstRates,
        private readonly PrivateFileService $files,
    ) {}

    public function show(Request $request, Company $company): Response
    {
        ['user' => $user, 'scope' => $scope] = $this->authorizeOwnerPanel($request, $company, $this->access);

        $owner = User::query()->find($company->owner_user_id);

        return Inertia::render('owner/settings', [
            'company' => array_merge($this->companyPayload($company), [
                'pan' => $company->pan,
                'registered_address' => $company->registered_address,
                'state' => $company->state,
                'state_id' => $company->state_id,
                'city' => $company->city,
                'city_id' => $company->city_id,
                'pin' => $company->pin,
                'contact_person' => $company->contact_person,
                'mobile' => $company->mobile,
                'email' => $company->email,
                'gst_registration_type' => $company->gst_registration_type?->value,
                'tax_liability' => $company->tax_liability?->value,
                'gstin' => $company->gstin,
                'gst_rate_id' => $company->gst_rate_id,
                'gst_exemption_limit' => (string) ($company->gst_exemption_limit ?? '0.00'),
                'data_visibility' => $company->data_visibility?->value,
                'timezone' => $company->timezone ?? 'Asia/Kolkata',
                'logo_url' => $company->logo_file_id !== null
                    ? route('owner.companies.settings.logo', ['company' => $company], absolute: false)
                    : null,
                'has_logo' => $company->logo_file_id !== null,
                'signature_url' => $company->signature_file_id !== null
                    ? route('owner.companies.settings.signature', ['company' => $company], absolute: false)
                    : null,
                'has_signature' => $company->signature_file_id !== null,
                'owner' => $owner === null ? null : [
                    'id' => $owner->id,
                    'name' => $owner->name,
                    'email' => $owner->email,
                ],
                'updated_at' => $company->updated_at?->toIso8601String(),
            ]),
            'gstSchemeLocked' => $this->workspace->gstSchemeLocked($company),
            'gstSchemeLockReason' => 'Cannot change GST scheme. Invoices have been created for the current financial year.',
            'gstRegistrationUpgradeAllowed' => $this->workspace->allowsUnregisteredGstUpgrade($company),
            'gstRegistrationUpgradeReason' => 'This company is GST Unregistered. You may register for GST now. The update applies to future invoices only.',
            'gstRates' => $this->gstRates->listActive()->map(fn ($rate): array => [
                'id' => $rate->id,
                'label' => $rate->displayLabel(),
                'rate_percent' => (string) $rate->rate_percent,
            ])->values(),
            'options' => [
                'gst_registration_types' => array_map(
                    fn (GstRegistrationType $case): array => ['value' => $case->value, 'label' => $case->name],
                    GstRegistrationType::cases(),
                ),
                'tax_liabilities' => array_map(
                    fn (TaxLiability $case): array => ['value' => $case->value, 'label' => strtoupper($case->value)],
                    TaxLiability::cases(),
                ),
                'data_visibilities' => [
                    ['value' => DataVisibility::SharedData->value, 'label' => 'Shared Data'],
                    ['value' => DataVisibility::BranchWiseRestricted->value, 'label' => 'Branch-wise Restricted'],
                ],
            ],
            'ownerPanelScope' => $scope,
            'canEditProfile' => $scope === CompanyAccessService::OWNER_PANEL_FULL,
            'deferredSections' => [
                [
                    'key' => 'numbering',
                    'title' => 'Numbering',
                    'message' => 'Document numbering is managed with each branch. A dedicated company numbering screen will be added later.',
                ],
            ],
            'links' => [
                'dashboard' => route('owner.home'),
                'update' => route('owner.companies.settings.update', ['company' => $company]),
                'signature' => route('owner.companies.settings.signature', ['company' => $company]),
                'logo' => route('owner.companies.settings.logo', ['company' => $company]),
            ],
        ]);
    }

    public function logo(Request $request, Company $company): StreamedResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);

        if ($company->logo_file_id === null) {
            abort(404, 'Company logo is not configured.');
        }

        $file = StoredFile::query()->find($company->logo_file_id);
        if ($file === null || $file->company_id !== $company->id || ! $this->isPrintImageMime($file->mime_type)) {
            abort(404, 'Company logo file not found.');
        }

        try {
            return $this->files->streamCompanyFile($file, $company->id, ownerScope: true);
        } catch (FileNotAvailableException) {
            abort(404, 'Company logo file unavailable.');
        }
    }

    public function signature(Request $request, Company $company): StreamedResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);

        if ($company->signature_file_id === null) {
            abort(404, 'Company digital signature is not configured.');
        }

        $file = StoredFile::query()->find($company->signature_file_id);
        if ($file === null || $file->company_id !== $company->id) {
            abort(404, 'Company digital signature file not found.');
        }

        try {
            return $this->files->streamCompanyFile($file, $company->id, ownerScope: true);
        } catch (FileNotAvailableException) {
            abort(404, 'Company digital signature file unavailable.');
        }
    }

    public function update(Request $request, Company $company): RedirectResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        $profileSubmitted = $request->filled('pan')
            || $request->filled('registered_address')
            || $request->filled('gst_registration_type');

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'remark' => ['required', 'string', 'max:1000'],
            'logo_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_logo' => ['sometimes', 'boolean'],
            'signature_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'remove_signature' => ['sometimes', 'boolean'],
            'gst_exemption_limit' => ['nullable', 'numeric', 'min:0'],
        ];

        if ($profileSubmitted || filled($company->pan)) {
            $rules = array_merge($rules, [
                'pan' => ['required', 'string', 'max:10'],
                'registered_address' => ['required', 'string', 'max:2000'],
                'state_id' => ['required', 'uuid', Rule::exists('states', 'id')->where(fn ($query) => $query->where('is_active', true))],
                'city_id' => ['required', 'uuid', Rule::exists('cities', 'id')->where(fn ($query) => $query->where('is_active', true))],
                'pin' => ['required', 'string', 'max:10'],
                'contact_person' => ['nullable', 'string', 'max:255'],
                'mobile' => ['required', 'string', new IndianMobileNumber],
                'email' => ['nullable', 'email', 'max:255'],
                'gst_registration_type' => ['required', Rule::enum(GstRegistrationType::class)],
                'tax_liability' => ['required', Rule::enum(TaxLiability::class)],
                'gstin' => ['nullable', 'string', 'max:15'],
                'gst_rate_id' => ['nullable', 'uuid', 'exists:gst_rates,id'],
                'data_visibility' => ['required', Rule::enum(DataVisibility::class)],
                'timezone' => ['nullable', 'string', 'max:64'],
            ]);
        }

        $validated = $request->validate($rules);

        $profilePayload = ($profileSubmitted || filled($company->pan)) ? $validated : [];
        if (array_key_exists('gst_exemption_limit', $validated) && $validated['gst_exemption_limit'] !== null) {
            $profilePayload['gst_exemption_limit'] = $validated['gst_exemption_limit'];
        }

        if ($request->hasFile('logo_file')) {
            try {
                $existingLogo = $company->logo_file_id !== null
                    ? StoredFile::query()->find($company->logo_file_id)
                    : null;
                $storedLogo = $this->files->storeCompanyImage(
                    $request->file('logo_file'),
                    $company->id,
                    $existingLogo,
                );
                $profilePayload['logo_file_id'] = $storedLogo->id;
            } catch (FileValidationException|FileNotAvailableException $e) {
                throw ValidationException::withMessages(['logo_file' => $e->getMessage()]);
            }
        } elseif ((bool) ($validated['remove_logo'] ?? false)) {
            $profilePayload['logo_file_id'] = null;
        }

        if ($request->hasFile('signature_file')) {
            try {
                $existing = $company->signature_file_id !== null
                    ? StoredFile::query()->find($company->signature_file_id)
                    : null;
                $stored = $this->files->storeCompanyImage(
                    $request->file('signature_file'),
                    $company->id,
                    $existing,
                );
                $profilePayload['signature_file_id'] = $stored->id;
            } catch (FileValidationException|FileNotAvailableException $e) {
                throw ValidationException::withMessages(['signature_file' => $e->getMessage()]);
            }
        } elseif ((bool) ($validated['remove_signature'] ?? false)) {
            $profilePayload['signature_file_id'] = null;
        }

        try {
            $this->workspace->updateCompany(
                $company,
                $validated['name'],
                $validated['remark'],
                $profilePayload,
                requireCompleteProfile: $profileSubmitted || filled($company->pan),
            );
        } catch (CompanyDomainException|InvalidArgumentException $e) {
            $field = match (true) {
                str_contains($e->getMessage(), 'GST scheme') => 'gst_registration_type',
                str_contains($e->getMessage(), 'IFSC') => 'ifsc',
                default => 'name',
            };

            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.companies.settings', ['company' => $company])
            ->with('success', 'Company profile updated.');
    }

    private function isPrintImageMime(mixed $mime): bool
    {
        return in_array((string) $mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'], true);
    }
}
