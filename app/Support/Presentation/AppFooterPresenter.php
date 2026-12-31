<?php

declare(strict_types=1);

namespace App\Support\Presentation;

use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\Request;

final class AppFooterPresenter
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @return array{
     *     product_name: string,
     *     company_name: string,
     *     company_url: string,
     *     privacy_url: string,
     *     terms_url: string,
     *     copyright_year: int,
     *     version: string,
     *     version_label: string,
     *     help: array{
     *         tickets_url: string|null
     *     },
     *     contact: array{
     *         subtitle: string,
     *         intro: string,
     *         email: string,
     *         email_subject: string,
     *         phones: list<array{display: string, tel: string}>,
     *         working_hours: string
     *     }
     * }
     */
    public function share(Request $request): array
    {
        $version = ltrim((string) config('app.version', '1.0.0'), 'vV');

        return [
            'product_name' => (string) config('app-footer.product_name', 'TruckBill'),
            'company_name' => (string) config('app-footer.company_name', 'Fleetezee Private Limited'),
            'company_url' => $this->httpsUrl((string) config('app-footer.company_url'), 'https://fleetezee.com/'),
            'privacy_url' => $this->httpsUrl((string) config('app-footer.privacy_url'), 'https://www.truckbill.in/policies/privacy-policy.html'),
            'terms_url' => $this->httpsUrl((string) config('app-footer.terms_url'), 'https://www.truckbill.in/policies/terms-and-conditions.html'),
            'copyright_year' => (int) now()->timezone((string) config('app.timezone'))->year,
            'version' => $version,
            'version_label' => 'v'.$version,
            'help' => [
                'tickets_url' => $this->helpTicketsUrl($request),
            ],
            'contact' => [
                'subtitle' => (string) config('app-footer.contact.subtitle'),
                'intro' => (string) config('app-footer.contact.intro'),
                'email' => (string) config('app-footer.contact.email'),
                'email_subject' => (string) config('app-footer.contact.email_subject'),
                'phones' => $this->phones(),
                'working_hours' => (string) config('app-footer.contact.working_hours'),
            ],
        ];
    }

    /**
     * Help opens the ticket list the current panel can actually show.
     * Null hides the link when that page would return 403.
     */
    private function helpTicketsUrl(Request $request): ?string
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->isActive()) {
            return null;
        }

        if ($user->isInternal()) {
            return $this->authorizer->allowsInternal($user, PermissionCodes::INTERNAL_SUPPORT_VIEW)
                ? route('admin.support.tickets.index', absolute: false)
                : null;
        }

        if (! $user->isCustomer()) {
            return null;
        }

        if (WorkspaceSession::branchId($request) !== null) {
            return route('branch.support.tickets.index', absolute: false);
        }

        $ownsCompany = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->exists();

        return $ownsCompany
            ? route('owner.support.tickets.index', absolute: false)
            : null;
    }

    private function httpsUrl(string $url, string $fallback): string
    {
        $url = trim($url);

        return str_starts_with(strtolower($url), 'https://') ? $url : $fallback;
    }

    /**
     * @return list<array{display: string, tel: string}>
     */
    private function phones(): array
    {
        $normalized = [];

        foreach ([
            config('app-footer.contact.primary_phone'),
            config('app-footer.contact.secondary_phone'),
        ] as $phone) {
            $display = trim((string) $phone);
            $tel = (string) preg_replace('/[^\d+]/', '', $display);

            if ($display === '' || $tel === '') {
                continue;
            }

            $normalized[] = [
                'display' => $display,
                'tel' => $tel,
            ];
        }

        return $normalized;
    }
}
